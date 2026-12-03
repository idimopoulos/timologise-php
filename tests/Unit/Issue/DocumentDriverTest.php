<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Issue;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TimologiseOnline\Issue\DocumentDriver;
use TimologiseOnline\Issue\DocumentRecord;
use TimologiseOnline\Issue\RecordState;
use TimologiseOnline\Tests\Support\Api;
use TimologiseOnline\Tests\Support\FakeHttpClient;

/**
 * The next call is decided by the state the instance reports.
 */
final class DocumentDriverTest extends TestCase
{
    private FakeHttpClient $http;

    private DocumentDriver $driver;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->driver = new DocumentDriver(Api::client($this->http));
    }

    private function drafted(): DocumentRecord
    {
        return DocumentRecord::fresh('11.1', 'invoice')->withDraft(41);
    }

    public function testADraftIsIssuedAndKeepsItsMarkAndNumber(): void
    {
        $this->http->answer(201, ['data' => Api::transmitted()]);

        $outcome = $this->driver->advance($this->drafted());

        self::assertSame(['POST /invoices/41/issue'], $this->http->calls());
        self::assertTrue($outcome->isIssued());
        self::assertSame('400001234567890', $outcome->record->mark);
        self::assertSame('17', $outcome->record->number);
        self::assertNull($outcome->failure());
        self::assertFalse($outcome->shouldRetry());
        self::assertFalse($outcome->needsAttention());
    }

    public function testAnIssuedRecordIsLeftAloneWithoutACall(): void
    {
        $record = $this->drafted()->withMark('400001234567890');

        $outcome = $this->driver->advance($record);

        self::assertSame([], $this->http->requests);
        self::assertSame($record, $outcome->record);
    }

    public function testARecordWithoutADraftCannotBeAdvanced(): void
    {
        $this->expectException(LogicException::class);

        $this->driver->advance(DocumentRecord::fresh('11.1', 'invoice'));
    }

    /**
     * Resending a document the provider holds would register it at AADE twice.
     */
    public function testAHeldDocumentIsCollectedNeverResent(): void
    {
        $held = Api::invoice(['state' => 'transmission_failed', 'number' => '17', 'held_by_provider' => true, 'transmission_failure' => 'Provider will transmit.']);
        $this->http
            ->answer(409, Api::conflict('transmission_failed', $held))
            ->answer(200, ['data' => $held])
            ->answer(200, ['data' => Api::transmitted()]);

        $first = $this->driver->advance($this->drafted());
        self::assertSame(RecordState::Held, $first->state());
        self::assertSame('17', $first->record->number);
        self::assertNull($first->record->mark);
        self::assertTrue($first->shouldRetry());
        self::assertFalse($first->needsAttention(), 'Held is issued, not failed.');

        $still = $this->driver->advance($first->record);
        self::assertSame(RecordState::Held, $still->state(), 'Still held is an ordinary answer.');

        $done = $this->driver->advance($still->record);
        self::assertTrue($done->isIssued());

        self::assertSame(
            ['POST /invoices/41/issue', 'POST /invoices/41/collect', 'POST /invoices/41/collect'],
            $this->http->calls(),
            'Issued once, then only collected.',
        );
    }

    /**
     * Issuing again would spend a second number.
     */
    public function testAnUnsentDocumentIsRetransmittedNeverReissued(): void
    {
        $failed = Api::invoice(['state' => 'transmission_failed', 'number' => '17', 'transmission_failure' => 'AADE did not answer.']);
        $this->http
            ->answer(409, Api::conflict('transmission_failed', $failed, 'AADE did not answer.'))
            ->answer(200, ['data' => Api::transmitted()]);

        $first = $this->driver->advance($this->drafted());
        self::assertSame(RecordState::Unsent, $first->state());
        self::assertSame('AADE did not answer.', $first->failure());
        self::assertTrue($first->shouldRetry());

        $done = $this->driver->advance($first->record);
        self::assertTrue($done->isIssued());
        self::assertSame(['POST /invoices/41/issue', 'POST /invoices/41/retransmit'], $this->http->calls());
    }

    public function testARetransmitOfAHeldDocumentTurnsToCollecting(): void
    {
        $held = Api::invoice(['state' => 'transmission_failed', 'number' => '17', 'held_by_provider' => true]);
        $this->http->answer(409, Api::conflict('held_by_provider', $held));

        $outcome = $this->driver->advance($this->drafted()->withState(RecordState::Unsent));

        self::assertSame(RecordState::Held, $outcome->state());
        self::assertSame('held_by_provider', $outcome->errorCode);
    }

    /**
     * Refused and handed back as a draft; refused after keeping its number.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function contentRefusals(): array
    {
        return [
            'refused, number given back' => ['refused', Api::invoice(['state' => 'draft', 'transmission_failure' => 'Rule 102: bad VAT.'])],
            'correctable, number kept' => ['transmission_failed', Api::invoice(['state' => 'transmission_failed', 'number' => '18', 'correctable' => true, 'transmission_failure' => 'Rule 102: bad VAT.'])],
        ];
    }

    /**
     * @param array<string, mixed> $invoice
     */
    #[DataProvider('contentRefusals')]
    public function testARefusalOfTheContentStopsForAPerson(string $code, array $invoice): void
    {
        $this->http->answer(409, Api::conflict($code, $invoice, 'Rule 102: bad VAT.'));

        $outcome = $this->driver->advance($this->drafted());

        self::assertSame(RecordState::Failed, $outcome->state());
        self::assertFalse($outcome->shouldRetry());
        self::assertTrue($outcome->needsAttention());
        self::assertSame('Rule 102: bad VAT.', $outcome->failure());
    }

    /**
     * A person corrects it on timologise.online; rerunning picks up the ΜΑΡΚ.
     */
    public function testRerunningAFailedRecordPicksUpAPersonsCorrection(): void
    {
        $this->http->answer(200, ['data' => Api::transmitted()]);

        $outcome = $this->driver->advance($this->drafted()->withState(RecordState::Failed, 'Rule 102.'));

        self::assertSame(['POST /invoices/41/issue'], $this->http->calls());
        self::assertTrue($outcome->isIssued());
        self::assertNull($outcome->failure());
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function waits(): array
    {
        return [
            'series busy' => [409, 'series_busy'],
            'still transmitting' => [409, 'issue_in_progress'],
            'rate limited' => [429, 'too_many_requests'],
            'server fault' => [503, 'http_503'],
        ];
    }

    #[DataProvider('waits')]
    public function testAWaitKeepsTheStateAndSaysHowLong(int $status, string $code): void
    {
        $this->http->answer($status, Api::conflict($code, Api::invoice(['state' => 'issuing', 'number' => '17'])), ['Retry-After' => '30']);
        $record = $this->drafted()->withState(RecordState::Unsent);

        $outcome = $this->driver->advance($record);

        self::assertSame(RecordState::Unsent, $outcome->state(), 'A wait changes nothing.');
        self::assertSame(30, $outcome->retryAfter);
        self::assertSame(30, $outcome->record->retryAfter);
        self::assertSame($code, $outcome->errorCode);
        self::assertTrue($outcome->shouldRetry());
        self::assertFalse($outcome->needsAttention());
        self::assertNotNull($outcome->failure());
    }

    public function testAnUnreachableInstanceIsAWait(): void
    {
        $this->http->fail();

        $outcome = $this->driver->advance($this->drafted());

        self::assertSame(RecordState::Drafted, $outcome->state());
        self::assertTrue($outcome->shouldRetry());
        self::assertSame('unreachable', $outcome->errorCode);
    }

    /**
     * Nothing is wrong with the document and nothing was consumed: it stays a
     * draft, resumes once somebody fixes the business, and says so meanwhile.
     *
     * @return array<string, array{0: string}>
     */
    public static function businessSide(): array
    {
        return [
            'no licence' => ['no_licence'],
            'provider not authorised' => ['not_authorised'],
            'issuer profile incomplete' => ['issuer_profile_incomplete'],
        ];
    }

    #[DataProvider('businessSide')]
    public function testABusinessSideRefusalWaitsForAPerson(string $code): void
    {
        $this->http->answer(409, Api::conflict($code, Api::invoice(), 'Buy documents first.'));

        $outcome = $this->driver->advance($this->drafted());

        self::assertSame(RecordState::Drafted, $outcome->state());
        self::assertSame('Buy documents first.', $outcome->failure());
        self::assertSame(1, $outcome->record->blockedAttempts);
        self::assertTrue($outcome->shouldRetry());
        self::assertTrue($outcome->needsAttention());
    }

    #[DataProvider('businessSide')]
    public function testABusinessSideRefusalIsNotRetriedForEver(string $code): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->http->answer(409, Api::conflict($code, Api::invoice(), 'Buy documents first.'));
        }

        $record = $this->drafted();
        $states = [];

        for ($i = 0; $i < 3; $i++) {
            $outcome = $this->driver->advance($record);
            $record = $outcome->record;
            $states[] = $outcome->state();
        }

        self::assertSame([RecordState::Drafted, RecordState::Drafted, RecordState::Failed], $states);
        self::assertSame('Buy documents first.', $outcome->failure());
        self::assertSame(3, $outcome->record->blockedAttempts);
        self::assertFalse($outcome->shouldRetry());
        self::assertTrue($outcome->needsAttention());
    }

    public function testTheLimitIsTheHosts(): void
    {
        $driver = new DocumentDriver(Api::client($this->http), 1);
        $this->http->answer(409, Api::conflict('no_licence', Api::invoice(), 'Buy documents first.'));

        self::assertSame(RecordState::Failed, $driver->advance($this->drafted())->state());
    }

    public function testTheLimitIsAtLeastOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DocumentDriver(Api::client($this->http), 0);
    }

    public function testDifferentBusinessSideRefusalsCountTogether(): void
    {
        $this->http
            ->answer(409, Api::conflict('no_licence', Api::invoice()))
            ->answer(409, Api::conflict('not_authorised', Api::invoice()))
            ->answer(409, Api::conflict('issuer_profile_incomplete', Api::invoice()));

        $record = $this->drafted();

        for ($i = 0; $i < 3; $i++) {
            $record = $this->driver->advance($record)->record;
        }

        self::assertSame(RecordState::Failed, $record->state);
    }

    public function testASuccessResetsTheCount(): void
    {
        $this->http->answer(201, ['data' => Api::transmitted()]);

        $outcome = $this->driver->advance($this->drafted()->withBlockedAttempts(2));

        self::assertTrue($outcome->isIssued());
        self::assertSame(0, $outcome->record->blockedAttempts);
    }

    public function testAnotherKindOfRefusalResetsTheCount(): void
    {
        $this->http
            ->answer(409, Api::conflict('series_busy', Api::invoice()))
            ->answer(409, Api::conflict('no_licence', Api::invoice()));

        $waited = $this->driver->advance($this->drafted()->withBlockedAttempts(2));
        self::assertSame(0, $waited->record->blockedAttempts);
        self::assertSame(RecordState::Drafted, $waited->state());

        $blocked = $this->driver->advance($waited->record);
        self::assertSame(1, $blocked->record->blockedAttempts);
        self::assertSame(RecordState::Drafted, $blocked->state(), 'Counted afresh, so not at the limit.');
    }

    public function testAFixedBusinessIsPickedUpAfterTheRecordFailed(): void
    {
        $this->http->answer(201, ['data' => Api::transmitted()]);
        $failed = $this->drafted()->withBlockedAttempts(3)->withState(RecordState::Failed, 'Buy documents first.');

        $outcome = $this->driver->advance($failed);

        self::assertTrue($outcome->isIssued());
        self::assertSame(0, $outcome->record->blockedAttempts);
    }

    public function testARefusalWithoutTheDocumentFails(): void
    {
        $this->http->answer(422, ['error' => ['code' => 'not_issuable', 'detail' => 'The document cannot be issued as it stands.'], 'problems' => ['An invoice must name its counterparty.']]);

        $outcome = $this->driver->advance($this->drafted());

        self::assertSame(RecordState::Failed, $outcome->state());
        self::assertStringContainsString('counterparty', (string) $outcome->failure());
    }

    public function testACardPaymentDocumentIsLeftToAPerson(): void
    {
        $this->http->answer(201, ['data' => Api::invoice(['state' => 'awaiting_payment', 'number' => '17'])]);

        $outcome = $this->driver->advance($this->drafted());

        self::assertSame(RecordState::Failed, $outcome->state());
        self::assertSame('17', $outcome->record->number);
        self::assertStringContainsString('card terminal', (string) $outcome->failure());
    }

    public function testACancelledDocumentFails(): void
    {
        $this->http->answer(409, Api::conflict('cancelled', Api::invoice(['state' => 'cancelled', 'number' => '17']), 'This document was cancelled.'));

        $outcome = $this->driver->advance($this->drafted());

        self::assertSame(RecordState::Failed, $outcome->state());
        self::assertSame('This document was cancelled.', $outcome->failure());
    }

    public function testAStateNobodyKnowsFailsNamingIt(): void
    {
        $this->http->answer(201, ['data' => Api::invoice(['state' => 'teleported'])]);

        $outcome = $this->driver->advance($this->drafted());

        self::assertSame(RecordState::Failed, $outcome->state());
        self::assertStringContainsString('"teleported"', (string) $outcome->failure());
    }
}
