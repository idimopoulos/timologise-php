<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Issue;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TimologiseOnline\Client\TimologiseException;
use TimologiseOnline\Issue\DocumentIssuer;
use TimologiseOnline\Issue\DocumentRecord;
use TimologiseOnline\Issue\ExternalReference;
use TimologiseOnline\Issue\RecordState;
use TimologiseOnline\Model\Invoice;
use TimologiseOnline\Tests\Support\Api;
use TimologiseOnline\Tests\Support\FakeHttpClient;
use TimologiseOnline\Tests\Support\MemoryStore;

final class DocumentIssuerTest extends TestCase
{
    private FakeHttpClient $http;

    private MemoryStore $store;

    private DocumentIssuer $issuer;

    private int $drafts = 0;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->store = new MemoryStore($this->http);
        $this->issuer = new DocumentIssuer(Api::client($this->http), $this->store);
    }

    /**
     * @return callable(): array<string, mixed>
     */
    private function draft(string $reference = 'wc:shop.example:order-1'): callable
    {
        return function () use ($reference): array {
            $this->drafts++;

            return [
                'series_id' => 7,
                'external_reference' => $reference,
                'lines' => [['description' => 'Thing', 'quantity' => '1', 'unit_price' => '100.00', 'vat_category' => 1]],
            ];
        };
    }

    /**
     * The behaviour the whole integration rests on.
     */
    public function testTheDraftIdIsSavedBeforeAnythingIsIssued(): void
    {
        $this->http->answer(201, ['data' => Api::invoice()])->answer(201, ['data' => Api::transmitted()]);

        $outcome = $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame(['POST /invoices', 'POST /invoices/41/issue'], $this->http->calls());
        self::assertSame(41, $this->store->saves[0]->draftId);
        self::assertSame(RecordState::Drafted, $this->store->saves[0]->state);
        self::assertSame(1, $this->store->requestsAtSave[0], 'Saved after the create and before the issue.');
        self::assertTrue($outcome->isIssued());
        self::assertSame($outcome->record, $this->store->last());
    }

    public function testIssuingTwiceProducesOneDocument(): void
    {
        $this->http->answer(201, ['data' => Api::invoice()])->answer(201, ['data' => Api::transmitted()]);

        $first = $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());
        $second = $this->issuer->issue($first->record, $this->draft());

        self::assertCount(2, $this->http->requests, 'The second run made no call.');
        self::assertSame($first->record, $second->record);
        self::assertSame(1, $this->drafts);
    }

    /**
     * A run that died after the draft was saved resumes at step two.
     */
    public function testItResumesFromAnExistingDraft(): void
    {
        $this->http->answer(201, ['data' => Api::transmitted()]);

        $outcome = $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice')->withDraft(41), $this->draft());

        self::assertSame(['POST /invoices/41/issue'], $this->http->calls());
        self::assertSame(0, $this->drafts, 'The payload is not even built.');
        self::assertTrue($outcome->isIssued());
    }

    /**
     * The create went through, its answer did not reach us, the record has no
     * id. The repeat under the same reference is the same draft — already
     * issued, as it happens, by another worker.
     */
    public function testALostCreateAnswerCostsNoSecondDocument(): void
    {
        $this->http->answer(200, ['data' => Api::transmitted()]);

        $outcome = $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame(['POST /invoices'], $this->http->calls(), 'Nothing issued again.');
        self::assertTrue($outcome->isIssued());
        self::assertSame(41, $outcome->record->draftId);
    }

    public function testARepeatedCreateOfAHeldDocumentCollects(): void
    {
        $this->http
            ->answer(200, ['data' => Api::invoice(['state' => 'transmission_failed', 'number' => '17', 'held_by_provider' => true])])
            ->answer(200, ['data' => Api::transmitted()]);

        $outcome = $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame(['POST /invoices', 'POST /invoices/41/collect'], $this->http->calls());
        self::assertTrue($outcome->isIssued());
    }

    public function testADraftWithoutAReferenceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice'), static fn (): array => ['series_id' => 7, 'lines' => []]);
    }

    public function testAnUnreachableInstanceLeavesItPendingForLater(): void
    {
        $this->http->fail();

        $outcome = $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame(RecordState::Pending, $outcome->state());
        self::assertTrue($outcome->shouldRetry());
        self::assertSame('unreachable', $outcome->errorCode);
        self::assertNotNull($outcome->failure());
    }

    public function testARefusedCreateFails(): void
    {
        $this->http->answer(409, Api::error('setup_incomplete', 'Finish setting up.'));

        $outcome = $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame(RecordState::Failed, $outcome->state());
        self::assertTrue($outcome->needsAttention());
        self::assertSame('Finish setting up.', $outcome->failure());
        self::assertSame($outcome->record, $this->store->last());
    }

    public function testAWaitAfterTheDraftKeepsTheDraft(): void
    {
        $this->http->answer(201, ['data' => Api::invoice()])->answer(409, Api::conflict('series_busy', Api::invoice()), ['Retry-After' => '5']);

        $outcome = $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame(RecordState::Drafted, $outcome->state());
        self::assertSame(41, $outcome->record->draftId);
        self::assertSame(5, $outcome->retryAfter);
    }

    public function testTheIssuerPassesTheLimitToItsDriver(): void
    {
        $issuer = new DocumentIssuer(Api::client($this->http), $this->store, null, 1);
        $this->http->answer(409, Api::conflict('no_licence', Api::invoice(), 'Buy documents first.'));

        $outcome = $issuer->issue(DocumentRecord::fresh('11.1', 'invoice')->withDraft(41), $this->draft());

        self::assertSame(RecordState::Failed, $outcome->state());
        self::assertSame(1, $this->store->last()?->blockedAttempts);
    }

    public function testACreditNoteIsDraftedByTheInstanceEditedDownAndIssued(): void
    {
        $note = Api::invoice(['id' => 52, 'invoice_type' => '11.4', 'correlated_invoice_id' => 41]);
        $this->http
            ->answer(201, ['data' => $note])
            ->answer(200, ['data' => $note])
            ->answer(201, ['data' => Api::transmitted(52, '3', '400009999999999')]);

        $seen = null;
        $refs = ExternalReference::forSite('wc', 'https://shop.example');
        $outcome = $this->issuer->credit(
            DocumentRecord::fresh('11.4', 'refund-9'),
            41,
            $refs->refund(9),
            static function (Invoice $draft) use (&$seen): array {
                $seen = $draft->id;

                return ['series_id' => 9, 'lines' => [['description' => 'Refund', 'quantity' => '1', 'unit_price' => '10.00', 'vat_category' => 1]]];
            },
        );

        self::assertSame(52, $seen);
        self::assertSame(['POST /invoices/41/credit', 'PUT /invoices/52', 'POST /invoices/52/issue'], $this->http->calls());
        self::assertSame('{"external_reference":"wc:shop.example:refund-9"}', (string) $this->http->requests[0]->getBody());
        self::assertTrue($outcome->isIssued());
        self::assertTrue($outcome->record->shaped);
        self::assertSame(52, $this->store->saves[0]->draftId, 'Saved before it was edited or issued.');
        self::assertSame(1, $this->store->requestsAtSave[0]);
    }

    public function testACreditNoteIsEditedOnceEvenWhenIssuingWaits(): void
    {
        $note = Api::invoice(['id' => 52, 'invoice_type' => '5.1']);
        $this->http
            ->answer(201, ['data' => $note])
            ->answer(200, ['data' => $note])
            ->answer(409, Api::conflict('series_busy', $note))
            ->answer(201, ['data' => Api::transmitted(52)]);

        $edits = 0;
        $edit = static function () use (&$edits): array {
            $edits++;

            return ['series_id' => 9, 'lines' => []];
        };

        $first = $this->issuer->credit(DocumentRecord::fresh('5.1', 'refund-9'), 41, 'wc:shop.example:refund-9', $edit);
        self::assertSame(RecordState::Drafted, $first->state());

        $second = $this->issuer->credit($first->record, 41, 'wc:shop.example:refund-9', $edit);

        self::assertTrue($second->isIssued());
        self::assertSame(1, $edits);
        self::assertSame(['POST /invoices/41/credit', 'PUT /invoices/52', 'POST /invoices/52/issue', 'POST /invoices/52/issue'], $this->http->calls());
    }

    public function testAWholeCreditNeedsNoEdit(): void
    {
        $this->http->answer(201, ['data' => Api::invoice(['id' => 52])])->answer(201, ['data' => Api::transmitted(52)]);

        $outcome = $this->issuer->credit(DocumentRecord::fresh('5.1', 'refund-9'), 41, 'wc:shop.example:refund-9');

        self::assertSame(['POST /invoices/41/credit', 'POST /invoices/52/issue'], $this->http->calls());
        self::assertTrue($outcome->isIssued());
    }

    public function testACreditPassesItsSeriesOnTheFirstCallOnly(): void
    {
        $note = Api::invoice(['id' => 52, 'invoice_type' => '5.1']);
        $this->http
            ->answer(201, ['data' => $note])
            ->answer(409, Api::conflict('series_busy', $note))
            ->answer(201, ['data' => Api::transmitted(52)]);

        $first = $this->issuer->credit(DocumentRecord::fresh('5.1', 'refund-9'), 41, 'wc:shop.example:refund-9', null, 12);
        $second = $this->issuer->credit($first->record, 41, 'wc:shop.example:refund-9', null, 12);

        self::assertTrue($second->isIssued());
        self::assertSame(['POST /invoices/41/credit', 'POST /invoices/52/issue', 'POST /invoices/52/issue'], $this->http->calls());
        self::assertSame('{"external_reference":"wc:shop.example:refund-9","series_id":12}', (string) $this->http->requests[0]->getBody());
    }

    public function testACreditReferenceAlreadyUsedFails(): void
    {
        $this->http->answer(409, Api::conflict('external_reference_in_use', Api::transmitted(), 'That external_reference already names another document.'));

        $outcome = $this->issuer->credit(DocumentRecord::fresh('5.1', 'refund-9'), 41, 'wc:shop.example:refund-9');

        self::assertSame(RecordState::Failed, $outcome->state());
        self::assertSame('external_reference_in_use', $outcome->errorCode);
    }

    public function testACreditNoteWhoseEditFailedIsEditedAgainNotIssuedWhole(): void
    {
        $note = Api::invoice(['id' => 52, 'invoice_type' => '5.1']);
        $this->http
            ->answer(201, ['data' => $note])
            ->answer(200, ['data' => $note])
            ->answer(200, ['data' => $note])
            ->answer(200, ['data' => $note])
            ->answer(201, ['data' => Api::transmitted(52)]);

        $refuse = static function (): array {
            throw new TimologiseException('The refund cannot be stated without guessing.', 'refund_not_itemised');
        };

        $first = $this->issuer->credit(DocumentRecord::fresh('5.1', 'refund-9'), 41, 'wc:shop.example:refund-9', $refuse);
        self::assertSame(RecordState::Failed, $first->state());
        self::assertFalse($first->record->shaped);

        // Retried unchanged: edited again and refused again, never issued.
        $second = $this->issuer->credit($first->record, 41, 'wc:shop.example:refund-9', $refuse);
        self::assertSame(RecordState::Failed, $second->state());

        // Retried once the host can state it: edited, then issued.
        $third = $this->issuer->credit(
            $second->record,
            41,
            'wc:shop.example:refund-9',
            static fn (): array => ['series_id' => 9, 'lines' => []],
        );

        self::assertTrue($third->isIssued());
        self::assertTrue($third->record->shaped);
        self::assertSame(
            ['POST /invoices/41/credit', 'GET /invoices/52', 'GET /invoices/52', 'PUT /invoices/52', 'POST /invoices/52/issue'],
            $this->http->calls(),
        );
    }
}
