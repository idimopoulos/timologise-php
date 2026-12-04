<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Client;

use InvalidArgumentException;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseException;
use TimologiseOnline\Tests\Support\Api;
use TimologiseOnline\Tests\Support\FakeHttpClient;

final class TimologiseClientTest extends TestCase
{
    private FakeHttpClient $http;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'series_id' => 7,
            'external_reference' => 'wc:shop.example:order-1',
            'lines' => [['description' => 'Βιβλίο', 'quantity' => '1', 'unit_price' => '100.00', 'vat_category' => 1]],
        ];
    }

    public function testTheKeyTravelsAsABearerTokenToTheVersionedPath(): void
    {
        $this->http->answer(201, ['data' => Api::invoice()]);

        Api::client($this->http, 'k-123', 'https://acme.timologise.online/')->createDraft($this->payload());

        $request = $this->http->last();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://acme.timologise.online/api/v1/invoices', (string) $request->getUri());
        self::assertSame('Bearer k-123', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
    }

    public function testABaseUrlGivenWithTheApiPathIsNotDoubled(): void
    {
        $this->http->answer(200, ['data' => []]);

        Api::client($this->http, 'k', 'https://acme.timologise.online/api/v1')->listSeries();

        self::assertSame('https://acme.timologise.online/api/v1/series', (string) $this->http->last()->getUri());
    }

    public function testTheBodyIsJsonWithGreekLeftReadable(): void
    {
        $this->http->answer(201, ['data' => Api::invoice()]);

        Api::client($this->http)->createDraft($this->payload());

        $body = (string) $this->http->last()->getBody();
        self::assertStringContainsString('Βιβλίο', $body);
        self::assertSame($this->payload(), json_decode($body, true));
    }

    public function testADraftTakesNoNumber(): void
    {
        $this->http->answer(201, ['data' => Api::invoice()]);

        $draft = Api::client($this->http)->createDraft($this->payload());

        self::assertSame(41, $draft->id);
        self::assertSame('draft', $draft->state);
        self::assertNull($draft->number);
        self::assertNull($draft->mark);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function fiscalFields(): array
    {
        return ['number' => ['number'], 'mark' => ['mark'], 'issue_date' => ['issue_date']];
    }

    #[DataProvider('fiscalFields')]
    public function testADraftNeverCarriesAFiscalNumberOrDate(string $field): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            Api::client($this->http)->createDraft($this->payload() + [$field => '17']);
        } finally {
            self::assertSame([], $this->http->requests, 'Refused before anything was sent.');
        }
    }

    public function testAnUpdateIsAWholePutOfTheDraft(): void
    {
        $this->http->answer(200, ['data' => Api::invoice()]);

        Api::client($this->http)->updateDraft(41, $this->payload());

        self::assertSame(['PUT /invoices/41'], $this->http->calls());
    }

    public function testIssuingAnsweredWithTheMark(): void
    {
        $this->http->answer(201, ['data' => Api::transmitted()]);

        $issued = Api::client($this->http)->issue(41);

        self::assertSame(['POST /invoices/41/issue'], $this->http->calls());
        self::assertTrue($issued->isTransmitted());
        self::assertSame('400001234567890', $issued->mark);
        self::assertSame('17', $issued->number);
    }

    public function testAnIdThatIsNotOneIsRefusedBeforeAnythingIsSent(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Api::client($this->http)->issue(0);
    }

    public function testACreditWithoutAReferenceSendsNoBody(): void
    {
        $this->http->answer(201, ['data' => Api::invoice(['invoice_type' => '5.1'])]);
        $this->http->answer(201, ['data' => Api::invoice(['invoice_type' => '5.1'])]);

        $client = Api::client($this->http);
        $client->credit(41);
        $client->credit(41, 'wc:shop.example:refund-9');

        self::assertSame('', (string) $this->http->requests[0]->getBody(), 'No reference, no body.');
        self::assertSame('{"external_reference":"wc:shop.example:refund-9"}', (string) $this->http->requests[1]->getBody());
    }

    public function testACreditCanNameItsSeries(): void
    {
        $this->http->answer(201, ['data' => Api::invoice(['invoice_type' => '5.1'])]);
        $this->http->answer(201, ['data' => Api::invoice(['invoice_type' => '11.4'])]);

        $client = Api::client($this->http);
        $client->credit(41, 'wc:shop.example:refund-9', 12);
        $client->credit(42, null, 13);

        self::assertSame('{"external_reference":"wc:shop.example:refund-9","series_id":12}', (string) $this->http->requests[0]->getBody());
        self::assertSame('{"series_id":13}', (string) $this->http->requests[1]->getBody());
    }

    public function testTheSeriesAreReadWithTheirType(): void
    {
        $this->http->answer(200, ['data' => [
            ['id' => 7, 'code' => 'ΑΛΠ', 'description' => null, 'invoice_type' => '11.1', 'invoice_type_label_en' => 'Retail sales receipt', 'archived' => false, 'next_number' => '18'],
            ['id' => 8, 'code' => 'ΤΠΥ', 'description' => 'Services', 'invoice_type' => '2.1', 'invoice_type_label_en' => 'Service invoice', 'archived' => true, 'next_number' => '1'],
        ]]);

        $series = Api::client($this->http)->listSeries(true, '2.1');

        self::assertSame('include_archived=1&invoice_type=2.1', $this->http->last()->getUri()->getQuery());
        self::assertCount(2, $series);
        self::assertSame('11.1', $series[0]->invoiceType);
        self::assertTrue($series[1]->archived);
    }

    public function testSeriesChangesAreLimitedToWhatTheApiAllows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Api::client($this->http)->updateSeries(7, ['invoice_type' => '1.1']);
    }

    public function testSeriesAreArchivedAndRestored(): void
    {
        $series = ['id' => 7, 'code' => 'A', 'description' => null, 'invoice_type' => '1.1', 'archived' => true, 'next_number' => '1'];
        $this->http->answer(200, ['data' => $series])->answer(200, ['data' => ['archived' => false] + $series]);

        $client = Api::client($this->http);
        self::assertTrue($client->archiveSeries(7)->archived);
        self::assertFalse($client->restoreSeries(7)->archived);
        self::assertSame(['POST /series/7/archive', 'POST /series/7/restore'], $this->http->calls());
    }

    public function testASeriesWriteWithAMembersTokenIsForbidden(): void
    {
        $this->http->answer(403, ['message' => 'This action is unauthorized.']);

        try {
            Api::client($this->http)->createSeries('1.1', 'A');
            self::fail('A member token cannot write series.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->is(ErrorCode::Forbidden));
            self::assertSame('This action is unauthorized.', $e->getMessage());
            self::assertFalse($e->isRetryable());
        }
    }

    public function testAMissingDocumentIsNotFound(): void
    {
        $this->http->answer(404, ['message' => 'No query results for model [App\\Models\\Invoice] 99']);

        try {
            Api::client($this->http)->getInvoice(99);
            self::fail('Expected a refusal.');
        } catch (TimologiseException $e) {
            self::assertSame(ErrorCode::NotFound, $e->error());
            self::assertSame(404, $e->status());
        }
    }

    public function testAValidationRefusalNamesTheField(): void
    {
        $this->http->answer(422, [
            'error' => ['code' => 'validation_failed', 'detail' => 'The request was not valid.'],
            'problems' => ['lines' => ['The lines field is required.'], 'lines.0.unit_price' => ['Must be a number.']],
        ]);

        try {
            Api::client($this->http)->createDraft(['series_id' => 1, 'lines' => []]);
            self::fail('Expected a refusal.');
        } catch (TimologiseException $e) {
            self::assertSame('validation_failed', $e->errorCode());
            self::assertFalse($e->isRetryable());
            self::assertStringContainsString('lines: The lines field is required.', $e->getMessage());
            self::assertStringContainsString('lines.0.unit_price: Must be a number.', $e->getMessage());
        }
    }

    /**
     * The spec says `problems` is a string; the instance sends a list.
     *
     * @return array<string, array{0: string|list<string>}>
     */
    public static function unissuableProblems(): array
    {
        return [
            'as the instance sends it' => [['An invoice must name its counterparty.']],
            'as the spec describes it' => ['An invoice must name its counterparty.'],
        ];
    }

    /**
     * @param string|list<string> $problems
     */
    #[DataProvider('unissuableProblems')]
    public function testAnUnissuableDocumentSaysWhy(string|array $problems): void
    {
        $this->http->answer(422, ['error' => ['code' => 'not_issuable', 'detail' => 'The document cannot be issued as it stands.'], 'problems' => $problems]);

        try {
            Api::client($this->http)->issue(41);
            self::fail('Expected a refusal.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->is(ErrorCode::NotIssuable));
            self::assertStringContainsString('counterparty', $e->getMessage());
            self::assertFalse($e->isRetryable());
            self::assertSame($problems, $e->problems());
        }
    }

    public function testAConflictCarriesTheDocument(): void
    {
        $this->http->answer(409, Api::conflict('transmission_failed', Api::invoice(['state' => 'transmission_failed', 'number' => '17', 'held_by_provider' => true])));

        try {
            Api::client($this->http)->issue(41);
            self::fail('Expected a refusal.');
        } catch (TimologiseException $e) {
            self::assertSame('transmission_failed', $e->errorCode());
            self::assertSame(409, $e->status());
            self::assertTrue(($e->invoice() ?? [])['held_by_provider'] ?? false);
        }
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: bool}>
     */
    public static function retryability(): array
    {
        return [
            'still transmitting' => [409, 'issue_in_progress', true],
            'series busy' => [409, 'series_busy', true],
            'rate limited' => [429, 'too_many_requests', true],
            'collect failed' => [409, 'collect_failed', true],
            'send failed' => [502, 'send_failed', true],
            'registry unavailable' => [503, 'registry_unavailable', true],
            'any 5xx' => [500, 'http_500', true],
            'refused' => [409, 'refused', false],
            'held, on retransmit' => [409, 'held_by_provider', false],
            'no licence' => [409, 'no_licence', false],
            'not authorised' => [409, 'not_authorised', false],
            'issuer profile incomplete' => [409, 'issuer_profile_incomplete', false],
            'bad token' => [401, 'invalid_token', false],
            'setup incomplete' => [409, 'setup_incomplete', false],
        ];
    }

    #[DataProvider('retryability')]
    public function testARefusalSaysWhetherItIsWorthRetrying(int $status, string $code, bool $retryable): void
    {
        $this->http->answer($status, Api::error($code));

        try {
            Api::client($this->http)->issue(41);
            self::fail('Expected a refusal.');
        } catch (TimologiseException $e) {
            self::assertSame($code, $e->errorCode());
            self::assertSame($retryable, $e->isRetryable());
        }
    }

    public function testARateLimitSaysWhen(): void
    {
        $this->http->answer(429, Api::error('too_many_requests', 'Slow down.'), ['Retry-After' => '42']);

        try {
            Api::client($this->http)->issue(41);
            self::fail('Expected a refusal.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->isRetryable());
            self::assertSame(42, $e->retryAfter(), 'The instance said when; that is when.');
        }
    }

    public function testAnUnreachableInstanceIsRetryableAndDoesNotEchoThePayload(): void
    {
        $this->http->fail('Connection refused');

        try {
            Api::client($this->http)->createDraft($this->payload());
            self::fail('Expected a refusal.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->is(ErrorCode::Unreachable));
            self::assertTrue($e->isRetryable());
            self::assertStringNotContainsString('Βιβλίο', $e->getMessage());
        }
    }

    public function testASuccessThatIsNotJsonIsNotTakenForAnAnswer(): void
    {
        $this->http->answerRaw(new Response(200, ['Content-Type' => 'text/html'], '<html>Maintenance</html>'));

        try {
            Api::client($this->http)->issue(41);
            self::fail('Expected a refusal.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->is(ErrorCode::InvalidResponse));
            self::assertTrue($e->isRetryable());
        }
    }

    public function testADocumentWithoutAStateIsNotReadAsUnissued(): void
    {
        $this->http->answer(201, ['data' => ['id' => 41]]);

        $this->expectException(TimologiseException::class);
        $this->expectExceptionMessage('"state"');

        Api::client($this->http)->issue(41);
    }

    public function testAnUnconfiguredClientSaysSoWithoutCalling(): void
    {
        try {
            Api::client($this->http, '')->createDraft($this->payload());
            self::fail('Expected a refusal.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->is(ErrorCode::NotConfigured));
            self::assertStringContainsString('not configured', $e->getMessage());
            self::assertSame([], $this->http->requests);
        }
    }

    public function testPingReachesTheInstanceAndNeverThrows(): void
    {
        $this->http->answer(200, ['data' => ['can_issue' => true, 'blocked_by' => null, 'licence' => null]])->answer(401, Api::error('invalid_token'));

        $client = Api::client($this->http);
        self::assertTrue($client->ping());
        self::assertFalse($client->ping());
        self::assertSame(['GET /licence', 'GET /licence'], $this->http->calls());
        self::assertSame('', $this->http->requests[0]->getUri()->getQuery());
    }

    public function testALinkIsMintedForATransmittedDocument(): void
    {
        $this->http
            ->answer(409, Api::conflict('not_transmitted', Api::invoice()))
            ->answer(200, ['data' => ['url' => 'https://acme.timologise.online/d/abc', 'pdf_url' => 'https://acme.timologise.online/d/abc/pdf']]);

        $client = Api::client($this->http);

        try {
            $client->link(41);
            self::fail('An unissued document has no address.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->is(ErrorCode::NotTransmitted));
        }

        $link = $client->link(41);
        self::assertSame($link->url . '/pdf', $link->pdfUrl);
    }

    public function testSendingLeavesTheLanguageToTheApiUnlessAsked(): void
    {
        $sent = ['data' => ['sent_at' => '2026-12-03T10:00:00+02:00', 'language' => 'el', 'subject' => 'Τιμολόγιο', 'recipients' => [['email' => 'a@example.gr']]]];
        $this->http->answer(202, $sent)->answer(202, $sent);

        $client = Api::client($this->http);
        $client->send(41, [['email' => 'a@example.gr']]);
        $client->send(41, [['email' => 'a@example.gr', 'name' => 'A']], 'en');

        self::assertSame(['recipients'], array_keys((array) json_decode((string) $this->http->requests[0]->getBody(), true)));
        self::assertSame(['recipients', 'language'], array_keys((array) json_decode((string) $this->http->requests[1]->getBody(), true)));
    }

    public function testALookupThatFindsNothingIsAnAnswer(): void
    {
        $this->http->answer(200, ['found' => false, 'reason' => 'Το μητρώο δεν επέστρεψε στοιχεία για αυτόν τον ΑΦΜ.']);

        $lookup = Api::client($this->http)->lookupCustomer('090000045');

        self::assertFalse($lookup->found);
        self::assertNull($lookup->entity);
        self::assertSame('vat_number=090000045', $this->http->last()->getUri()->getQuery());
    }

    public function testTheLicenceSaysWhatStandsInTheWay(): void
    {
        $this->http->answer(200, ['data' => ['can_issue' => false, 'blocked_by' => 'monthly_cap', 'licence' => null, 'month' => [], 'plans' => []]]);

        $licence = Api::client($this->http)->licence();

        self::assertFalse($licence->canIssue);
        self::assertSame('monthly_cap', $licence->blockedBy);
    }

    public function testADocumentIsFoundByItsReference(): void
    {
        $this->http->answer(200, ['data' => [Api::invoice()], 'links' => [], 'meta' => []])->answer(200, ['data' => [], 'links' => [], 'meta' => []]);

        $client = Api::client($this->http);
        self::assertSame(41, $client->findByExternalReference('wc:shop.example:order-1')?->id);
        self::assertNull($client->findByExternalReference('wc:shop.example:order-2'));
        self::assertStringContainsString('external_reference=wc%3Ashop.example%3Aorder-2', $this->http->last()->getUri()->getQuery());
    }
}
