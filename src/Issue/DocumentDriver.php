<?php

declare(strict_types=1);

namespace TimologiseOnline\Issue;

use LogicException;
use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseClient;
use TimologiseOnline\Client\TimologiseException;
use TimologiseOnline\Model\Invoice;

/**
 * Takes a drafted document one step further.
 *
 * Between the draft and the ΜΑΡΚ there is a provider, and it can answer in
 * ways AADE alone did not: take the document and transmit it later, refuse it
 * and give the number back, or fail to deliver it after the number was spent.
 * Each wants a different next call, and the wrong one is costly — issuing a
 * document that holds a number spends a second number, and resending one the
 * provider holds registers it at AADE twice.
 *
 * So the next call is decided by the state the instance reports, never by the
 * sentence that came with it, and it is decided here once for invoices and
 * credit notes alike:
 *
 * - held   → collect, never resend
 * - unsent → retransmit, never reissue
 * - anything else with a draft id → issue (a replay on a transmitted document
 *   answers with its ΜΑΡΚ; on a failed one it is how a person's correction on
 *   timologise.online is picked up)
 *
 * A refusal on the business's side (no licence, provider not authorised,
 * issuer profile incomplete; ErrorCode::isBusinessSide()) consumed nothing,
 * so the record stays waiting — but only for $blockedLimit refusals in a row.
 * The last one marks it Failed with the reason, so it is not retried for
 * ever while nobody fixes the business. Any other answer resets the count.
 */
final class DocumentDriver
{
    public const DEFAULT_BLOCKED_LIMIT = 3;

    /**
     * @param int $blockedLimit Business-side refusals in a row before the record is marked Failed (at least 1).
     */
    public function __construct(
        private readonly TimologiseClient $client,
        private readonly int $blockedLimit = self::DEFAULT_BLOCKED_LIMIT,
    ) {
        if ($blockedLimit < 1) {
            throw new \InvalidArgumentException('The business-side retry limit is at least 1.');
        }
    }

    /**
     * Makes the one call the record's state calls for, and records the answer.
     *
     * Never throws for anything the instance says. An issued record is
     * returned without a call.
     *
     * @throws LogicException When the record holds no draft id: create the draft (and save it) first.
     */
    public function advance(DocumentRecord $record): Outcome
    {
        if ($record->isIssued()) {
            return new Outcome($record);
        }

        $id = $record->draftId ?? throw new LogicException(
            'A record is advanced only once it holds a draft id: create the draft and save the record first.',
        );

        $record = $record->withFailure(null, null);

        try {
            $invoice = match ($record->state) {
                RecordState::Held => $this->client->collect($id),
                RecordState::Unsent => $this->client->retransmit($id),
                default => $this->client->issue($id),
            };

            return $this->counted(new Outcome($this->settle($record, $invoice, null)));
        } catch (TimologiseException $e) {
            return $this->counted($this->refused($record, $e));
        }
    }

    /**
     * Counts business-side refusals in a row, and stops at the limit.
     */
    private function counted(Outcome $outcome): Outcome
    {
        $record = $outcome->record;
        $blocked = $outcome->errorCode !== null && (ErrorCode::tryFrom($outcome->errorCode)?->isBusinessSide() ?? false);

        if (!$blocked) {
            return $record->blockedAttempts === 0
                ? $outcome
                : new Outcome($record->withBlockedAttempts(0), $outcome->errorCode, $outcome->retryAfter);
        }

        $record = $record->withBlockedAttempts($record->blockedAttempts + 1);

        if ($record->isWaiting() && $record->blockedAttempts >= $this->blockedLimit) {
            $record = $record->withState(RecordState::Failed, $record->failure);
        }

        return new Outcome($record, $outcome->errorCode, $outcome->retryAfter);
    }

    private function refused(DocumentRecord $record, TimologiseException $e): Outcome
    {
        if ($e->isRetryable()) {
            // Nothing was consumed, or the document is mid-transmission and
            // will settle on its own. Either way the state it had is still
            // the state it is in.
            return new Outcome(
                $record->withFailure($e->getMessage(), $e->retryAfter()),
                $e->errorCode(),
                $e->retryAfter(),
            );
        }

        $invoice = null;

        if ($e->invoice() !== null) {
            try {
                $invoice = Invoice::fromArray($e->invoice());
            } catch (TimologiseException) {
                $invoice = null;
            }
        }

        // A draft handed back is a refusal of its content, and the only
        // conflict where the document's state alone would mislead: issuing it
        // again unchanged is refused again. A person has to correct it.
        if ($invoice === null || $e->is(ErrorCode::Refused)) {
            if ($invoice !== null && $invoice->number !== null) {
                $record = $record->withNumber($invoice->number);
            }

            return new Outcome($record->withState(RecordState::Failed, $e->getMessage()), $e->errorCode());
        }

        return new Outcome($this->settle($record, $invoice, $e->getMessage()), $e->errorCode());
    }

    /**
     * Moves the record to wherever the document says it is.
     */
    private function settle(DocumentRecord $record, Invoice $invoice, ?string $reason): DocumentRecord
    {
        if ($invoice->number !== null) {
            $record = $record->withNumber($invoice->number);
        }

        if ($invoice->isTransmitted()) {
            return $record->withMark((string) $invoice->mark);
        }

        // Asked first, because a document they hold reports itself as failed
        // to transmit and is the one case where retransmitting is wrong.
        if ($invoice->heldByProvider) {
            return $record->withState(RecordState::Held);
        }

        $because = $reason ?? $invoice->transmissionFailure;

        return match ($invoice->state) {
            // Correctable: AADE never saw it because of what it says, and
            // sending the same thing again is refused the same way. Anything
            // else failed on the way, and goes again.
            Invoice::STATE_TRANSMISSION_FAILED => $record->withState(
                $invoice->correctable ? RecordState::Failed : RecordState::Unsent,
                $because,
            ),
            Invoice::STATE_ISSUING, Invoice::STATE_DRAFT => $record->withState(RecordState::Drafted, $because),
            // Signed for a card terminal, and at AADE only once the terminal
            // reports the charge, which an online shop never does.
            Invoice::STATE_AWAITING_PAYMENT => $record->withState(
                RecordState::Failed,
                'The document is waiting for a card terminal to charge it, which this integration cannot do. '
                . 'Settle it on timologise.online.',
            ),
            default => $record->withState(
                RecordState::Failed,
                $because ?? sprintf('The document came back as "%s", which cannot be issued.', $invoice->state),
            ),
        };
    }
}
