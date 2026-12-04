<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Testing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TimologiseOnline\Document\DocumentType;
use TimologiseOnline\Issue\DocumentIssuer;
use TimologiseOnline\Issue\DocumentRecord;
use TimologiseOnline\Issue\ExternalReference;
use TimologiseOnline\Issue\Outcome;
use TimologiseOnline\Issue\RecordState;
use TimologiseOnline\Model\Invoice;
use TimologiseOnline\Testing\Scenario;
use TimologiseOnline\Tests\Support\FakeHarness;
use TimologiseOnline\Tests\Support\MemoryStore;

/**
 * The issuing protocol end to end, against the fake, for every scenario: a
 * host runs issue() until it stops asking to be run again.
 */
final class ProtocolAgainstFakeTest extends TestCase
{
    private FakeHarness $h;

    private MemoryStore $store;

    private DocumentIssuer $issuer;

    private ExternalReference $refs;

    protected function setUp(): void
    {
        $this->h = new FakeHarness();
        $this->store = new MemoryStore();
        $this->issuer = new DocumentIssuer($this->h->client, $this->store);
        $this->refs = ExternalReference::forSite('test', 'https://shop.example');
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->h->violations, 'Every answer matches the spec.');
    }

    /**
     * @return callable(): array<string, mixed>
     */
    private function draft(string $type = DocumentType::RETAIL_RECEIPT, int $order = 1): callable
    {
        return function () use ($type, $order): array {
            $payload = FakeHarness::draft((int) $this->h->fake->seriesFor($type), null, $this->refs->order($order));

            if (DocumentType::hasCounterparty($type)) {
                $payload['customer_id'] = $this->h->client->upsertCustomer(['name' => 'Πελάτης ΑΕ', 'country' => 'GR', 'vat_number' => '090000045', 'branch' => 0])->id;
            }

            return $payload;
        };
    }

    /**
     * Runs the host's loop: issue() again while the outcome asks for it.
     *
     * @return list<Outcome>
     */
    private function loop(DocumentRecord $record, callable $draft, int $max = 10): array
    {
        $outcomes = [];

        do {
            $outcome = $this->issuer->issue($record, $draft);
            $outcomes[] = $outcome;
            $record = $outcome->record;
        } while ($outcome->shouldRetry() && count($outcomes) < $max);

        return $outcomes;
    }

    /**
     * @return list<string>
     */
    private function issueCalls(): array
    {
        return array_values(array_filter($this->h->fake->callLog(), static fn (string $c): bool => (bool) preg_match('#/(issue|retransmit|collect)$#', $c)));
    }

    public function testAnInvoiceIsIssuedNamingItsBuyer(): void
    {
        $outcomes = $this->loop(DocumentRecord::fresh(DocumentType::SALES_INVOICE, 'invoice'), $this->draft(DocumentType::SALES_INVOICE));

        self::assertCount(1, $outcomes);
        self::assertTrue($outcomes[0]->isIssued());
        self::assertSame('A-1', $outcomes[0]->record->number);
        self::assertNotNull($outcomes[0]->record->mark);
        self::assertSame($outcomes[0]->record->mark, $this->h->fake->document((int) $outcomes[0]->record->draftId)['mark'] ?? null);
    }

    public function testHeldIsCollectedUntilTheMarkComesNeverResent(): void
    {
        $this->h->fake->arm(Scenario::Held, collectAfter: 3);

        $outcomes = $this->loop(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame([RecordState::Held, RecordState::Held, RecordState::Held, RecordState::Issued], array_map(static fn (Outcome $o) => $o->state(), $outcomes));
        self::assertSame(['POST /invoices/1/issue', 'POST /invoices/1/collect', 'POST /invoices/1/collect', 'POST /invoices/1/collect'], $this->issueCalls());
        self::assertFalse($outcomes[0]->needsAttention());
    }

    public function testATransmissionFailureIsRetransmittedNeverReissued(): void
    {
        $this->h->fake->arm(Scenario::TransmissionFailed);

        $outcomes = $this->loop(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame([RecordState::Unsent, RecordState::Issued], array_map(static fn (Outcome $o) => $o->state(), $outcomes));
        self::assertSame(['POST /invoices/1/issue', 'POST /invoices/1/retransmit'], $this->issueCalls());
        self::assertSame('ALP-1', $outcomes[1]->record->number, 'The number taken first is the number it keeps.');
    }

    /**
     * @return array<string, array{0: Scenario}>
     */
    public static function forAPerson(): array
    {
        return ['refused' => [Scenario::Refused], 'correctable' => [Scenario::Correctable]];
    }

    #[DataProvider('forAPerson')]
    public function testAContentRefusalStopsForAPersonAndResumesAfterTheCorrection(Scenario $scenario): void
    {
        $this->h->fake->arm($scenario);

        $outcomes = $this->loop(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());
        $failed = end($outcomes);
        self::assertNotFalse($failed);
        self::assertCount(1, $outcomes);
        self::assertSame(RecordState::Failed, $failed->state());
        self::assertTrue($failed->needsAttention());
        self::assertStringContainsString('Rule 102', (string) $failed->failure());

        // A person corrects it on timologise.online...
        $id = (int) $failed->record->draftId;
        $this->h->client->updateDraft($id, ($this->draft())());

        if ($scenario === Scenario::Correctable) {
            $this->h->client->retransmit($id);
        }

        // ...and running the record again picks up the ΜΑΡΚ.
        self::assertTrue($this->issuer->issue($failed->record, $this->draft())->isIssued());
    }

    /**
     * @return array<string, array{0: Scenario, 1: string}>
     */
    public static function waits(): array
    {
        return ['series busy' => [Scenario::SeriesBusy, 'series_busy'], 'rate limited' => [Scenario::RateLimited, 'too_many_requests'], 'unreachable' => [Scenario::Unreachable, 'unreachable']];
    }

    #[DataProvider('waits')]
    public function testAWaitIsRetriedWithNothingConsumed(Scenario $scenario, string $code): void
    {
        $this->h->fake->arm($scenario, retryAfter: 5);

        $outcomes = $this->loop(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertCount(2, $outcomes);
        self::assertSame(RecordState::Drafted, $outcomes[0]->state());
        self::assertSame($code, $outcomes[0]->errorCode);
        self::assertTrue($outcomes[1]->isIssued());
        self::assertSame('ALP-1', $outcomes[1]->record->number, 'Nothing was consumed by the wait.');

        if ($scenario !== Scenario::Unreachable) {
            self::assertSame(5, $outcomes[0]->retryAfter);
        }
    }

    public function testAnUnreachableCreateLeavesItPendingAndTheRepeatDraftsOnce(): void
    {
        $this->h->fake->arm(Scenario::Unreachable, anyCall: true);

        $outcomes = $this->loop(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame([RecordState::Pending, RecordState::Issued], array_map(static fn (Outcome $o) => $o->state(), $outcomes));
        self::assertCount(1, $this->h->fake->documents());
    }

    /**
     * @return array<string, array{0: Scenario}>
     */
    public static function businessSide(): array
    {
        return [
            'no licence' => [Scenario::NoLicence],
            'not authorised' => [Scenario::NotAuthorised],
            'issuer profile incomplete' => [Scenario::IssuerProfileIncomplete],
        ];
    }

    #[DataProvider('businessSide')]
    public function testABusinessSideRefusalStopsAfterThreeAndResumesOnceFixed(Scenario $scenario): void
    {
        $this->h->fake->arm($scenario, times: PHP_INT_MAX);

        $outcomes = $this->loop(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertSame([RecordState::Drafted, RecordState::Drafted, RecordState::Failed], array_map(static fn (Outcome $o) => $o->state(), $outcomes));
        self::assertTrue($outcomes[2]->needsAttention());
        self::assertNull($this->h->fake->document((int) $outcomes[2]->record->draftId)['number'] ?? null, 'Nothing was consumed.');

        $this->h->fake->clearScenarios();
        $done = $this->issuer->issue($outcomes[2]->record, $this->draft());
        self::assertTrue($done->isIssued());
        self::assertSame(0, $done->record->blockedAttempts);
    }

    public function testALostCreateAnswerIsTheSameDraft(): void
    {
        // The create went through; the host never saw the id.
        $this->h->client->createDraft(($this->draft())());

        $outcome = $this->issuer->issue(DocumentRecord::fresh('11.1', 'invoice'), $this->draft());

        self::assertTrue($outcome->isIssued());
        self::assertCount(1, $this->h->fake->documents());
    }

    public function testARefundIsCreditedEditedDownAndIssued(): void
    {
        $original = $this->loop(DocumentRecord::fresh('11.1', 'invoice'), $this->draft())[0]->record;
        $edit = function (Invoice $draft): array {
            return [
                'series_id' => (int) $this->h->fake->seriesFor('11.4'),
                'correlated_invoice_id' => $draft->correlatedInvoiceId,
                'lines' => [['description' => 'Βιβλίο', 'quantity' => 1, 'measurement_unit' => 1, 'unit_price' => '10.00', 'vat_category' => 1]],
            ];
        };

        $outcome = $this->issuer->credit(DocumentRecord::fresh(DocumentType::RETAIL_CREDIT_NOTE, 'refund-1'), (int) $original->draftId, $this->refs->refund(1), $edit);
        $again = $this->issuer->credit(DocumentRecord::fresh(DocumentType::RETAIL_CREDIT_NOTE, 'refund-1'), (int) $original->draftId, $this->refs->refund(1), $edit);

        self::assertTrue($outcome->isIssued());
        self::assertSame('PLA-1', $outcome->record->number, 'A retail receipt is credited by an 11.4.');
        self::assertSame('12.40', $this->h->fake->document((int) $outcome->record->draftId)['total_value'] ?? null, 'Edited down to one of two.');
        self::assertSame($outcome->record->draftId, $again->record->draftId, 'The refund reference answers with the same credit note.');
        self::assertCount(2, $this->h->fake->documents());
    }
}
