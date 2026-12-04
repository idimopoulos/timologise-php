<?php

declare(strict_types=1);

namespace TimologiseOnline\Issue;

use InvalidArgumentException;
use TimologiseOnline\Client\TimologiseClient;
use TimologiseOnline\Client\TimologiseException;
use TimologiseOnline\Model\Invoice;

/**
 * The whole protocol for one document, resumable at every step.
 *
 * Step one creates the draft under an external reference and saves its id
 * before anything else happens. Step two is DocumentDriver: one call, chosen
 * by the state. A run that dies between the steps resumes at step two; a
 * create whose answer was lost is answered with the same draft, because the
 * reference is the draft's identity.
 *
 * Every method is safe to call again with the record it returned (or the one
 * the store holds): an issued record comes back untouched.
 */
final class DocumentIssuer
{
    private readonly DocumentDriver $driver;

    /**
     * @param int $blockedLimit Business-side refusals in a row before a record is marked Failed
     *                          (see DocumentDriver); ignored when a driver is given.
     */
    public function __construct(
        private readonly TimologiseClient $client,
        private readonly DocumentStore $store,
        ?DocumentDriver $driver = null,
        int $blockedLimit = DocumentDriver::DEFAULT_BLOCKED_LIMIT,
    ) {
        $this->driver = $driver ?? new DocumentDriver($client, $blockedLimit);
    }

    /**
     * Takes a document as far as it can go in one run.
     *
     * $draft is called only when no draft exists yet. It returns the
     * StoreApiInvoiceRequest body, with `external_reference` and, for a
     * document that names its buyer, the `customer_id` from upsertCustomer().
     * It may throw TimologiseException (from its own calls) and is treated
     * like the create itself; anything else it throws propagates.
     *
     * @param callable(): array<string, mixed> $draft
     */
    public function issue(DocumentRecord $record, callable $draft): Outcome
    {
        if ($record->isIssued()) {
            return new Outcome($record);
        }

        if ($record->draftId === null) {
            try {
                $payload = $draft();
                $reference = $payload['external_reference'] ?? null;

                if (!is_string($reference) || trim($reference) === '') {
                    throw new InvalidArgumentException(
                        'A draft needs an external_reference, so a create whose answer was lost is answered '
                        . 'with the same draft instead of a second one (see ExternalReference).',
                    );
                }

                $created = $this->client->createDraft($payload);
            } catch (TimologiseException $e) {
                return $this->finish($this->notDrafted($record, $e), $e);
            }

            $record = $this->drafted($record, $created);

            if ($record->isIssued()) {
                return $this->finish($record);
            }
        }

        return $this->advance($record);
    }

    /**
     * Credits a transmitted document, whole or in part.
     *
     * The instance drafts the credit note (all of the original), $edit may cut
     * it down to what is credited (it receives the draft and returns the full
     * StoreApiInvoiceRequest body to PUT, or null to keep it whole), and the
     * draft is then issued like any other. The external reference (a refund's,
     * say) makes a repeat answer with the same credit note.
     *
     * @param int                                        $originalId The document being credited; it must carry a ΜΑΡΚ.
     * @param (callable(Invoice): ?array<string, mixed>)|null $edit
     * @param int|null                                   $seriesId   The series of the credit type
     *     (DocumentType::creditNoteFor() of the original) to number it from; null takes the
     *     business's first one. Only sent with the first call: a repeat finds the draft by its
     *     external reference.
     */
    public function credit(DocumentRecord $record, int $originalId, string $externalReference, ?callable $edit = null, ?int $seriesId = null): Outcome
    {
        if ($record->isIssued()) {
            return new Outcome($record);
        }

        if (trim($externalReference) === '') {
            throw new InvalidArgumentException('A credit note needs an external reference, so a repeat does not draft a second one.');
        }

        try {
            if ($record->draftId === null) {
                $created = $this->client->credit($originalId, $externalReference, $seriesId);
                $record = $this->drafted($record, $created);

                if ($record->isIssued()) {
                    return $this->finish($record);
                }
            } else {
                $created = null;
            }

            if (self::stillToEdit($record)) {
                if ($edit !== null) {
                    $current = $created ?? $this->client->getInvoice((int) $record->draftId);
                    $payload = $edit($current);

                    if ($payload !== null) {
                        $this->client->updateDraft((int) $record->draftId, $payload);
                    }
                }

                $record = $record->asShaped();
                $this->store->save($record);
            }
        } catch (TimologiseException $e) {
            return $this->finish($this->notDrafted($record, $e), $e);
        }

        return $this->advance($record);
    }

    /**
     * Whether a credit note's draft still has to be cut down before it is issued.
     *
     * A draft not yet edited, and also one that failed before it was ever
     * numbered (its edit was refused, or the host could not state the refund):
     * the next run must edit it again, or it would be issued as the whole
     * original. A failure after numbering (correctable) is past editing here.
     */
    private static function stillToEdit(DocumentRecord $record): bool
    {
        return !$record->shaped
            && $record->draftId !== null
            && $record->number === null
            && in_array($record->state, [RecordState::Drafted, RecordState::Failed], true);
    }

    /**
     * Step two alone, for a host that drafted by other means.
     */
    public function advance(DocumentRecord $record): Outcome
    {
        $outcome = $this->driver->advance($record);
        $this->store->save($outcome->record);

        return $outcome;
    }

    /**
     * Records the new draft and saves it at once, before anything is issued.
     * This is the whole reason a later retry cannot produce a second document.
     *
     * A repeat under a known reference answers with the document as it is now,
     * which may already be numbered or transmitted; the record follows it.
     */
    private function drafted(DocumentRecord $record, Invoice $created): DocumentRecord
    {
        $record = $record->withDraft($created->id);

        if ($created->number !== null) {
            $record = $record->withNumber($created->number);
        }

        if ($created->isTransmitted()) {
            $record = $record->withMark((string) $created->mark);
        } elseif ($created->heldByProvider) {
            $record = $record->withState(RecordState::Held);
        } elseif ($created->state === Invoice::STATE_TRANSMISSION_FAILED) {
            $record = $record->withState($created->correctable ? RecordState::Failed : RecordState::Unsent, $created->transmissionFailure);
        }

        $this->store->save($record);

        return $record;
    }

    private function notDrafted(DocumentRecord $record, TimologiseException $e): DocumentRecord
    {
        $record = $record->withFailure($e->getMessage(), $e->retryAfter());

        return $e->isRetryable() ? $record : $record->withState(RecordState::Failed, $e->getMessage());
    }

    private function finish(DocumentRecord $record, ?TimologiseException $e = null): Outcome
    {
        $this->store->save($record);

        return new Outcome($record, $e?->errorCode(), $e?->retryAfter());
    }
}
