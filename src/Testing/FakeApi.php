<?php

declare(strict_types=1);

namespace TimologiseOnline\Testing;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use TimologiseOnline\Document\DocumentType;
use TimologiseOnline\Document\EuVatTerritory;
use TimologiseOnline\Tax\VatCategories;

/**
 * A stateful, in-memory stand-in for the timologise.online API, for tests.
 *
 * It answers as the instance does, with the instance's shapes: the two-stage
 * issue flow, replays by external_reference and by issuing an id twice,
 * gapless numbering per series, credit notes, links, sending, customers,
 * licence, document rules, the series rules of TIM-31, and the provider's
 * ways of not transmitting (see Scenario). The library's contract test holds
 * every answer it gives to the pinned openapi.json, so it cannot drift from
 * the API without that test failing.
 *
 * Three faces:
 * - handle(): plain arrays in, [status, headers, body] out;
 * - psr18(): a PSR-18 client to hand TimologiseClient in unit/kernel tests;
 * - bin/fake-api: a router for `php -S`, state in a JSON file, so a browser or
 *   Behat test can point a site's instance URL at it.
 *
 * Control (never part of the real API): the PHP methods below, or in server
 * mode the `/_fake/...` endpoints and the `X-Fake-Scenario` header.
 *
 * @phpstan-type Doc array{id: int, state: string, number: int|null, series_id: int, customer_id: int|null,
 *     correlated_invoice_id: int|null, external_reference: string|null, issue_date: string|null,
 *     due_date: string|null, payment_method: int, notes: string|null, buyer_reference: string|null,
 *     lines: list<array<string, mixed>>, mark: string|null, failure: string|null, held: bool,
 *     correctable: bool, collects: int, collect_after: int, shared: bool}
 * @phpstan-type SeriesRow array{id: int, code: string, description: string|null, invoice_type: string,
 *     archived: bool, starts_at: int, next: int}
 * @phpstan-type CustomerRow array{id: int, name: string, vat_number: string|null, country: string,
 *     email: string, address: array{street: string, number: string, postal_code: string, city: string},
 *     is_public_body: bool, public_body_code: string|null, branch: int, reference: string|null}
 * @phpstan-type Armed array{scenario: string, document: int|null, series: int|null, times: int,
 *     collect_after: int, retry_after: int|null, any_call: bool}
 * @phpstan-type FailNext array{code: string, status: int, detail: string, retry_after: int|null}
 * @phpstan-type Call array{method: string, path: string, query: array<string, mixed>, body: mixed, status: int}
 * @phpstan-type Answer array{0: int, 1: array<string, string>, 2: string}
 */
final class FakeApi
{
    /** The owner's key: everything is allowed. */
    public const TOKEN = 'fake-owner-token';

    /** A member's key: everything but the series writes (403). */
    public const MEMBER_TOKEN = 'fake-member-token';

    /** The prefix of the control endpoints in server mode. */
    public const CONTROL_PREFIX = '/_fake/';

    /** The series a fresh fake has: one per type a shop issues, as type => code. */
    public const DEFAULT_SERIES = [
        '1.1' => 'A', '1.2' => 'AE', '1.3' => 'AT',
        '2.1' => 'P', '2.2' => 'PE', '2.3' => 'PT',
        '11.1' => 'ALP', '11.2' => 'APY',
        '5.1' => 'PI', '11.4' => 'PLA',
    ];

    /** myDATA document types (InvoiceType in the spec). */
    private const INVOICE_TYPES = [
        '1.1', '1.2', '1.3', '1.4', '1.5', '1.6', '2.1', '2.2', '2.3', '2.4', '3.1', '3.2', '5.1', '5.2', '6.1',
        '6.2', '7.1', '8.1', '8.2', '8.4', '8.5', '8.6', '9.1', '9.2', '9.3', '10.1', '10.2', '11.1', '11.2',
        '11.3', '11.4', '11.5', '13.1', '13.2', '13.3', '13.4', '13.30', '13.31', '14.1', '14.2', '14.3', '14.4',
        '14.5', '14.30', '14.31', '15.1', '16.1', '17.1', '17.2', '17.3', '17.4', '17.5', '17.6',
    ];

    /** Types whose counterparty outside Greece and the EU may have no VAT number (TIM-122). */
    private const VAT_OPTIONAL_OUTSIDE_EU = ['1.3', '2.3'];

    private const ORIGIN = 'https://fake.timologise.online';

    private const OUR_FAULT = 'Something went wrong at our end. It has been recorded; read the document back to see where it stands.';

    /** The fixed sentences the instance answers these codes with (constants in the spec). */
    private const DETAILS = [
        'cancellation_failed' => self::OUR_FAULT,
        'cancelled' => 'This document was cancelled.',
        'collect_failed' => self::OUR_FAULT,
        'external_reference_in_use' => 'That external_reference already names another document.',
        'held_by_provider' => 'The provider is holding this document and will transmit it. Ask about it instead: POST /collect.',
        'issue_in_progress' => 'This document is being transmitted. Read it back rather than issuing it again.',
        'locked' => 'The retail customer cannot be changed.',
        'no_credit_series' => 'There is no credit note series (5.1) to number a credit note from.',
        'not_a_draft' => 'Only a draft can be deleted. A document that has been transmitted is cancelled, not removed.',
        'not_awaiting_payment' => 'This document is not waiting for a card payment.',
        'not_creditable' => self::OUR_FAULT,
        'not_editable' => 'Only a draft, or a document the provider refused, can be edited. Anything that reached AADE is changed by issuing another document.',
        'not_held' => 'The provider is not holding this document, so there is nothing to collect.',
        'not_issuable' => 'The document cannot be issued as it stands.',
        'not_payable_by_card' => 'Only a transmitted document issued on credit, with something left to pay, can be paid by card -- and only on a business with a terminal.',
        'not_retransmittable' => 'Only a document that holds a number and failed to transmit can be sent again.',
        'not_transmitted' => 'Only a transmitted document can be sent: there is nothing yet for the customer to receive.',
        'payment_failed' => self::OUR_FAULT,
        'send_failed' => self::OUR_FAULT,
        'setup_incomplete' => 'The business has not finished setting up: connect myDATA and decide its series on the website first.',
        'signature_failed' => self::OUR_FAULT,
        'transmission_failed' => 'This document holds a number and failed to transmit. It must be retransmitted, not reissued.',
    ];

    private readonly StateStore $store;

    /** @var array<int, Doc> */
    private array $documents = [];

    /** @var array<int, SeriesRow> */
    private array $series = [];

    /** @var array<int, CustomerRow> */
    private array $customers = [];

    /** @var array<string, array<string, mixed>> */
    private array $registry = [];

    /** @var list<Armed> */
    private array $armed = [];

    /** @var FailNext|null */
    private ?array $failNext = null;

    /** @var list<Call> */
    private array $calls = [];

    /** @var array{document: int, customer: int, series: int, mark: int} */
    private array $seq = ['document' => 0, 'customer' => 0, 'series' => 0, 'mark' => 0];

    /** @var array{blocked_by: string|null, setup_incomplete?: bool} */
    private array $licence = ['blocked_by' => null];

    public function __construct(
        ?StateStore $store = null,
        private readonly string $ownerToken = self::TOKEN,
        private readonly string $memberToken = self::MEMBER_TOKEN,
    ) {
        $this->store = $store ?? new MemoryStateStore();
    }

    /**
     * A fake whose state lives in a JSON file (the server mode).
     */
    public static function inFile(string $path, string $ownerToken = self::TOKEN, string $memberToken = self::MEMBER_TOKEN): self
    {
        return new self(new JsonFileStateStore($path), $ownerToken, $memberToken);
    }

    // ================================================================ faces

    /**
     * Answers one request.
     *
     * @param string                $path    The path, with or without everything up to /api/v1.
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers Any case.
     *
     * @return Answer Status 0 means no answer (Scenario::Unreachable).
     */
    public function handle(string $method, string $path, array $query = [], array $headers = [], ?string $body = null): array
    {
        $method = strtoupper($method);
        $headers = array_change_key_case($headers, CASE_LOWER);
        $decoded = null;

        if ($body !== null && trim($body) !== '') {
            $decoded = json_decode($body, true);
        }

        return $this->mutate(function () use ($method, $path, $query, $headers, $decoded): array {
            if (str_starts_with($path, self::CONTROL_PREFIX)) {
                return $this->control($method, substr($path, strlen(self::CONTROL_PREFIX)), $decoded);
            }

            $apiPath = (string) preg_replace('#^.*?/api/v1(?=/|$)#', '', $path);
            $answer = $this->api($method, $apiPath === '' ? '/' : $apiPath, $query, $headers, $decoded);
            $this->calls[] = ['method' => $method, 'path' => $apiPath, 'query' => $query, 'body' => $decoded, 'status' => $answer[0]];

            return $answer;
        });
    }

    /**
     * The fake as a PSR-18 client, for TimologiseClient.
     */
    public function psr18(ResponseFactoryInterface $responses, StreamFactoryInterface $streams): ClientInterface
    {
        return new FakeApiClient($this, $responses, $streams);
    }

    // ============================================================= controls

    /**
     * Forgets everything: documents, customers, scenarios, calls.
     *
     * @param list<array{code: string, invoice_type: string, id?: int, description?: string|null, starts_at?: int, archived?: bool}>|null $series
     *        The series to start with; null for DEFAULT_SERIES (ids 1-10 in its order).
     */
    public function reset(?array $series = null): void
    {
        $this->mutate(function () use ($series): null {
            $this->load([]);

            if ($series !== null) {
                $this->seedSeries($series);
            }

            return null;
        });
    }

    /**
     * @param list<array{code: string, invoice_type: string, id?: int, description?: string|null, starts_at?: int, archived?: bool}> $rows
     */
    private function seedSeries(array $rows): void
    {
        $this->series = [];
        $this->seq['series'] = 0;

        foreach ($rows as $row) {
            $id = $row['id'] ?? $this->seq['series'] + 1;
            $this->seq['series'] = max($this->seq['series'], $id);
            $startsAt = $row['starts_at'] ?? 1;
            $this->series[$id] = [
                'id' => $id,
                'code' => $row['code'],
                'description' => $row['description'] ?? null,
                'invoice_type' => $row['invoice_type'],
                'archived' => $row['archived'] ?? false,
                'starts_at' => $startsAt,
                'next' => $startsAt,
            ];
        }
    }

    /**
     * Makes the next issue (or, with $anyCall, the next call of any kind) answer as $scenario.
     *
     * @param int|null $document     Only an issue of this document.
     * @param int|null $series       Only an issue in this series.
     * @param int      $times        How many matching issues it applies to (PHP_INT_MAX: until cleared).
     * @param int      $collectAfter For Held: the collect that finds it transmitted (1 = the first).
     * @param int|null $retryAfter   For SeriesBusy/RateLimited: a Retry-After header.
     * @param bool     $anyCall      For RateLimited/Unreachable: any API call, not only an issue.
     */
    public function arm(
        Scenario $scenario,
        ?int $document = null,
        ?int $series = null,
        int $times = 1,
        int $collectAfter = 1,
        ?int $retryAfter = null,
        bool $anyCall = false,
    ): void {
        $this->mutate(function () use ($scenario, $document, $series, $times, $collectAfter, $retryAfter, $anyCall): null {
            $this->armed[] = [
                'scenario' => $scenario->value,
                'document' => $document,
                'series' => $series,
                'times' => max(1, $times),
                'collect_after' => max(1, $collectAfter),
                'retry_after' => $retryAfter ?? ($scenario === Scenario::RateLimited ? 60 : null),
                'any_call' => $anyCall,
            ];

            return null;
        });
    }

    /**
     * Makes the next API call answer with any error code. A 409 on a document
     * carries the document, as the instance's conflicts do.
     *
     * @param string|null $detail Null for the instance's own sentence where it has a fixed one.
     */
    public function failNextCall(string $code, int $status, ?string $detail = null, ?int $retryAfter = null): void
    {
        $this->mutate(function () use ($code, $status, $detail, $retryAfter): null {
            $this->failNext = ['code' => $code, 'status' => $status, 'detail' => $detail ?? '', 'retry_after' => $retryAfter];

            return null;
        });
    }

    public function clearScenarios(): void
    {
        $this->mutate(function (): null {
            $this->armed = [];
            $this->failNext = null;

            return null;
        });
    }

    /**
     * The provider passes a document it was holding to AADE: the next collect finds it transmitted.
     */
    public function release(int $documentId): void
    {
        $this->mutate(function () use ($documentId): null {
            if (isset($this->documents[$documentId])) {
                $this->documents[$documentId]['collect_after'] = 0;
            }

            return null;
        });
    }

    /**
     * What GET /licence reports and what an issue meets: null (can issue), or
     * one of monthly_cap, expired, exhausted, no_licence (issue answers
     * no_licence) or not_authorised (issue answers not_authorised).
     */
    public function setLicence(?string $blockedBy): void
    {
        $this->mutate(function () use ($blockedBy): null {
            $this->licence['blocked_by'] = $blockedBy;

            return null;
        });
    }

    /**
     * A business that has not finished the setup wizard: POST /invoices answers 409 setup_incomplete.
     */
    public function setSetupIncomplete(bool $incomplete = true): void
    {
        $this->mutate(function () use ($incomplete): null {
            $this->licence['setup_incomplete'] = $incomplete;

            return null;
        });
    }

    /**
     * What the registry answers for a VAT number in GET /customers/lookup.
     *
     * @param array<string, mixed> $entity name, address_street, address_city, tax_office, trade_name, ...
     */
    public function addRegistryEntry(string $vatNumber, array $entity, string $country = 'GR'): void
    {
        $this->mutate(function () use ($vatNumber, $entity, $country): null {
            $this->registry[strtoupper($country) . ':' . $vatNumber] = $entity;

            return null;
        });
    }

    // ============================================================ inspection

    /**
     * Every document, as InvoiceResource (with lines).
     *
     * @return array<int, array<string, mixed>>
     */
    public function documents(): array
    {
        return $this->read(fn (): array => array_map(fn (array $d): array => $this->invoiceResource($d), $this->documents));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function document(int $id): ?array
    {
        return $this->documents()[$id] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function customers(): array
    {
        return $this->read(fn (): array => array_values(array_map(fn (array $c): array => $this->customerResource($c), $this->customers)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function series(): array
    {
        return $this->read(fn (): array => array_values(array_map(fn (array $s): array => $this->seriesResource($s), $this->series)));
    }

    /**
     * The id of the (first active) series that issues a type.
     */
    public function seriesFor(string $invoiceType): ?int
    {
        return $this->read(function () use ($invoiceType): ?int {
            foreach ($this->series as $series) {
                if ($series['invoice_type'] === $invoiceType && !$series['archived']) {
                    return $series['id'];
                }
            }

            return null;
        });
    }

    /**
     * Every API call answered, oldest first.
     *
     * @return list<Call>
     */
    public function calls(): array
    {
        return $this->read(fn (): array => $this->calls);
    }

    /**
     * "METHOD /path" of every API call, for asserting on the sequence.
     *
     * @return list<string>
     */
    public function callLog(): array
    {
        return array_map(static fn (array $c): string => $c['method'] . ' ' . $c['path'], $this->calls());
    }

    // ================================================================ state

    /**
     * @template T
     *
     * @param callable(): T $change
     *
     * @return T
     */
    private function mutate(callable $change): mixed
    {
        return $this->store->update(function (array $state) use ($change): array {
            $this->load($state);
            $result = $change();

            return [$this->dump(), $result];
        });
    }

    /**
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    private function read(callable $read): mixed
    {
        return $this->mutate($read);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function load(array $state): void
    {
        if (!isset($state['series'])) {
            $this->documents = [];
            $this->customers = [];
            $this->registry = [];
            $this->armed = [];
            $this->failNext = null;
            $this->calls = [];
            $this->licence = ['blocked_by' => null];
            $this->seq = ['document' => 0, 'customer' => 0, 'series' => 0, 'mark' => 0];
            $this->series = [];

            foreach (self::DEFAULT_SERIES as $type => $code) {
                $id = ++$this->seq['series'];
                $this->series[$id] = [
                    'id' => $id, 'code' => $code, 'description' => null, 'invoice_type' => (string) $type,
                    'archived' => false, 'starts_at' => 1, 'next' => 1,
                ];
            }

            return;
        }

        // Written by dump(): trusted.
        /** @var array<int, Doc> $documents */
        $documents = $state['documents'] ?? [];
        /** @var array<int, SeriesRow> $series */
        $series = $state['series'];
        /** @var array<int, CustomerRow> $customers */
        $customers = $state['customers'] ?? [];
        /** @var array<string, array<string, mixed>> $registry */
        $registry = $state['registry'] ?? [];
        /** @var list<Armed> $armed */
        $armed = $state['armed'] ?? [];
        /** @var FailNext|null $failNext */
        $failNext = $state['fail_next'] ?? null;
        /** @var list<Call> $calls */
        $calls = $state['calls'] ?? [];
        /** @var array{document: int, customer: int, series: int, mark: int} $seq */
        $seq = $state['seq'];
        /** @var array{blocked_by: string|null, setup_incomplete?: bool} $licence */
        $licence = $state['licence'];

        $this->documents = $documents;
        $this->series = $series;
        $this->customers = $customers;
        $this->registry = $registry;
        $this->armed = $armed;
        $this->failNext = $failNext;
        $this->calls = $calls;
        $this->seq = $seq;
        $this->licence = $licence;
    }

    /**
     * @return array<string, mixed>
     */
    private function dump(): array
    {
        return [
            'documents' => $this->documents,
            'series' => $this->series,
            'customers' => $this->customers,
            'registry' => $this->registry,
            'armed' => $this->armed,
            'fail_next' => $this->failNext,
            'calls' => $this->calls,
            'seq' => $this->seq,
            'licence' => $this->licence,
        ];
    }

    // =============================================================== control

    /**
     * @return Answer
     */
    private function control(string $method, string $path, mixed $body): array
    {
        $body = is_array($body) ? $body : [];
        $int = static fn (mixed $v): ?int => is_int($v) ? $v : (is_string($v) && ctype_digit($v) ? (int) $v : null);

        if ($method === 'POST' && $path === 'reset') {
            $this->load([]);

            if (isset($body['series']) && is_array($body['series'])) {
                /** @var list<array{code: string, invoice_type: string, id?: int, description?: string|null, starts_at?: int, archived?: bool}> $rows */
                $rows = array_values(array_filter($body['series'], static fn (mixed $r): bool => is_array($r)
                    && is_string($r['code'] ?? null) && is_string($r['invoice_type'] ?? null)));
                $this->seedSeries($rows);
            }

            return self::json(200, ['reset' => true]);
        }

        if ($method === 'POST' && $path === 'scenario') {
            $scenario = Scenario::tryFrom(is_string($body['scenario'] ?? null) ? $body['scenario'] : '');

            if ($scenario === null) {
                return self::json(422, ['error' => 'scenario must be one of: ' . implode(', ', array_column(Scenario::cases(), 'value'))]);
            }

            $this->armed[] = [
                'scenario' => $scenario->value,
                'document' => $int($body['document'] ?? null),
                'series' => $int($body['series'] ?? null),
                'times' => max(1, $int($body['times'] ?? null) ?? 1),
                'collect_after' => max(1, $int($body['collect_after'] ?? null) ?? 1),
                'retry_after' => $int($body['retry_after'] ?? null) ?? ($scenario === Scenario::RateLimited ? 60 : null),
                'any_call' => ($body['any_call'] ?? false) === true,
            ];

            return self::json(200, ['armed' => $this->armed]);
        }

        if ($method === 'POST' && $path === 'fail-next') {
            $code = $body['code'] ?? null;
            $status = $int($body['status'] ?? null);

            if (!is_string($code) || $status === null) {
                return self::json(422, ['error' => 'code (string) and status (int) are required']);
            }

            $this->failNext = [
                'code' => $code,
                'status' => $status,
                'detail' => is_string($body['detail'] ?? null) ? $body['detail'] : '',
                'retry_after' => $int($body['retry_after'] ?? null),
            ];

            return self::json(200, ['fail_next' => $this->failNext]);
        }

        if ($method === 'POST' && $path === 'clear') {
            $this->armed = [];
            $this->failNext = null;

            return self::json(200, ['cleared' => true]);
        }

        if ($method === 'POST' && preg_match('#^release/(\d+)$#', $path, $m) === 1) {
            if (isset($this->documents[(int) $m[1]])) {
                $this->documents[(int) $m[1]]['collect_after'] = 0;
            }

            return self::json(200, ['released' => (int) $m[1]]);
        }

        if ($method === 'POST' && $path === 'licence') {
            $blocked = $body['blocked_by'] ?? null;
            $this->licence['blocked_by'] = is_string($blocked) ? $blocked : null;
            $this->licence['setup_incomplete'] = ($body['setup_incomplete'] ?? false) === true;

            return self::json(200, ['licence' => $this->licence]);
        }

        if ($method === 'POST' && $path === 'registry') {
            $vat = $body['vat_number'] ?? null;

            if (!is_string($vat)) {
                return self::json(422, ['error' => 'vat_number is required']);
            }

            $country = is_string($body['country'] ?? null) ? strtoupper($body['country']) : 'GR';
            unset($body['vat_number'], $body['country']);
            /** @var array<string, mixed> $body */
            $this->registry[$country . ':' . $vat] = $body;

            return self::json(200, ['registered' => $vat]);
        }

        if ($method === 'GET' && $path === 'state') {
            return self::json(200, [
                'documents' => array_values(array_map(fn (array $d): array => $this->invoiceResource($d), $this->documents)),
                'customers' => array_values(array_map(fn (array $c): array => $this->customerResource($c), $this->customers)),
                'series' => array_values(array_map(fn (array $s): array => $this->seriesResource($s), $this->series)),
                'armed' => $this->armed,
                'fail_next' => $this->failNext,
                'licence' => $this->licence,
            ]);
        }

        if ($method === 'GET' && $path === 'calls') {
            return self::json(200, ['calls' => $this->calls]);
        }

        return self::json(404, ['error' => 'Unknown control endpoint. See FakeApi::control().']);
    }

    // =================================================================== api

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    private function api(string $method, string $path, array $query, array $headers, mixed $body): array
    {
        $authorization = $headers['authorization'] ?? '';

        if ($authorization === '') {
            return self::error(401, 'missing_token', 'No API key was sent: send it as a Bearer token.');
        }

        $token = str_starts_with($authorization, 'Bearer ') ? substr($authorization, 7) : '';

        if ($token !== $this->ownerToken && $token !== $this->memberToken) {
            return self::error(401, 'invalid_token', 'The API key is not recognised.');
        }

        $segments = array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));

        // A per-request scenario, for a browser test that cannot call arm().
        if (isset($headers['x-fake-scenario'])) {
            $this->armFromHeader($headers['x-fake-scenario'], $segments);
        }

        if ($this->failNext !== null) {
            return $this->armedFailure($segments);
        }

        foreach ($this->armed as $index => $armed) {
            if ($armed['any_call']) {
                $this->consume($index);

                return $this->scenarioAnswer(Scenario::from($armed['scenario']), $armed['retry_after']);
            }
        }

        $data = is_array($body) ? $body : [];
        /** @var array<string, mixed> $data */
        $owner = $token === $this->ownerToken;

        return match (true) {
            $segments === ['invoices'] => match ($method) {
                'GET' => $this->listInvoices($query),
                'POST' => $this->createDraft($data),
                default => self::methodNotAllowed(),
            },
            count($segments) >= 2 && $segments[0] === 'invoices' => $this->invoiceRoute($method, $segments, $data),
            $segments === ['customers'] => $method === 'POST' ? $this->upsertCustomer($data) : self::methodNotAllowed(),
            $segments === ['customers', 'lookup'] => $method === 'GET' ? $this->lookup($query) : self::methodNotAllowed(),
            $segments === ['licence'] => $method === 'GET' ? $this->licenceAnswer() : self::methodNotAllowed(),
            $segments === ['document-rules'] => $method === 'GET' ? $this->documentRules() : self::methodNotAllowed(),
            ($segments[0] ?? null) === 'series' => $this->seriesRoute($method, $segments, $query, $data, $owner),
            default => self::error(404, 'not_found', 'There is no such endpoint.'),
        };
    }

    /**
     * @param list<string>         $segments
     * @param array<string, mixed> $body
     *
     * @return Answer
     */
    private function invoiceRoute(string $method, array $segments, array $body): array
    {
        if (!ctype_digit($segments[1]) || !isset($this->documents[(int) $segments[1]])) {
            return self::notFound();
        }

        $id = (int) $segments[1];
        $action = $segments[2] ?? null;

        if (count($segments) > 3) {
            return self::error(404, 'not_found', 'There is no such endpoint.');
        }

        return match ([$method, $action]) {
            ['GET', null] => self::json(200, ['data' => $this->invoiceResource($this->documents[$id])]),
            ['PUT', null] => $this->updateDraft($id, $body),
            ['DELETE', null] => $this->deleteDraft($id),
            ['POST', 'issue'] => $this->issue($id),
            ['POST', 'retransmit'] => $this->retransmit($id),
            ['POST', 'collect'] => $this->collect($id),
            ['POST', 'credit'] => $this->credit($id, $body),
            ['POST', 'cancel'] => $this->conflict($id, 'not_cancellable', 'Only delivery notes can be cancelled; anything else is undone by issuing another document.'),
            ['POST', 'link'] => $this->link($id),
            ['POST', 'send'] => $this->send($id, $body),
            default => in_array($action, [null, 'issue', 'retransmit', 'collect', 'credit', 'cancel', 'link', 'send'], true)
                ? self::methodNotAllowed()
                : self::error(404, 'not_found', 'There is no such endpoint.'),
        };
    }

    // ------------------------------------------------------------- invoices

    /**
     * @param array<string, mixed> $query
     *
     * @return Answer
     */
    private function listInvoices(array $query): array
    {
        $documents = array_values($this->documents);

        if (isset($query['external_reference'])) {
            $documents = array_values(array_filter($documents, static fn (array $d): bool => $d['external_reference'] === $query['external_reference']));
        }

        if (isset($query['state'])) {
            $documents = array_values(array_filter($documents, static fn (array $d): bool => $d['state'] === $query['state']));
        }

        $perPage = isset($query['per_page']) && is_numeric($query['per_page']) ? max(1, (int) $query['per_page']) : 25;
        $page = array_slice($documents, 0, $perPage);
        $total = count($documents);
        $url = self::ORIGIN . '/api/v1/invoices';

        return self::json(200, [
            'data' => array_map(fn (array $d): array => $this->invoiceResource($d, false), $page),
            'links' => ['first' => $url . '?page=1', 'last' => $url . '?page=1', 'prev' => null, 'next' => null],
            'meta' => [
                'current_page' => 1,
                'from' => $total === 0 ? null : 1,
                'last_page' => 1,
                'links' => [],
                'path' => $url,
                'per_page' => $perPage,
                'to' => $total === 0 ? null : count($page),
                'total' => $total,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return Answer
     */
    private function createDraft(array $body): array
    {
        $reference = $body['external_reference'] ?? null;

        // The reference is the identity: a repeat is answered with what the
        // first call made, in whatever state it is now, body not compared.
        if (is_string($reference)) {
            foreach ($this->documents as $document) {
                if ($document['external_reference'] === $reference) {
                    return self::json(200, ['data' => $this->invoiceResource($document)]);
                }
            }
        }

        if ($this->licence['setup_incomplete'] ?? false) {
            return self::error(409, 'setup_incomplete', 'The business has not finished setting up: connect myDATA and decide its series on the website first.');
        }

        $problems = $this->draftProblems($body, null);

        if ($problems !== []) {
            return self::validation($problems);
        }

        $id = ++$this->seq['document'];
        $this->documents[$id] = $this->draftFrom($id, $body, is_string($reference) ? $reference : null);

        return self::json(201, ['data' => $this->invoiceResource($this->documents[$id])]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return Answer
     */
    private function updateDraft(int $id, array $body): array
    {
        $document = $this->documents[$id];

        if ($document['state'] !== 'draft' && !$document['correctable']) {
            return $this->conflict($id, 'not_editable', 'Only a draft, or a document the provider refused, can be edited. Anything that reached AADE is changed by issuing another document.');
        }

        $problems = $this->draftProblems($body, $document['correctable'] ? $document['series_id'] : null);

        if ($problems !== []) {
            return self::validation($problems);
        }

        $rebuilt = $this->draftFrom($id, $body, $document['external_reference']);

        if ($document['correctable']) {
            // The number belongs to the series, so the series stays.
            $rebuilt = ['series_id' => $document['series_id'], 'state' => $document['state'], 'number' => $document['number'],
                'failure' => $document['failure'], 'correctable' => true] + $rebuilt;
        }

        $this->documents[$id] = $rebuilt;

        return self::json(200, ['data' => $this->invoiceResource($this->documents[$id])]);
    }

    /**
     * @return Answer
     */
    private function deleteDraft(int $id): array
    {
        if ($this->documents[$id]['state'] !== 'draft') {
            return $this->conflict($id, 'not_a_draft', 'Only a draft can be deleted. A document that has been transmitted is cancelled, not removed.');
        }

        unset($this->documents[$id]);

        return [204, [], ''];
    }

    /**
     * Every state answers, and only a draft transmits.
     *
     * @return Answer
     */
    private function issue(int $id): array
    {
        $document = $this->documents[$id];

        switch ($document['state']) {
            case 'transmitted':
                return self::json(200, ['data' => $this->invoiceResource($document)]);
            case 'issuing':
                return $this->conflict($id, 'issue_in_progress', 'This document is being transmitted. Read it back rather than issuing it again.');
            case 'transmission_failed':
                return $this->conflict($id, 'transmission_failed', 'This document holds a number and failed to transmit. It must be retransmitted, not reissued.');
            case 'cancelled':
                return $this->conflict($id, 'cancelled', 'This document was cancelled.');
        }

        // Validation runs before a number is taken.
        $problems = $this->issueProblems($document);

        if ($problems !== []) {
            return self::json(422, [
                'error' => ['code' => 'not_issuable', 'detail' => 'The document cannot be issued as it stands.'],
                'problems' => $problems,
            ]);
        }

        $blocked = $this->licence['blocked_by'];

        if ($blocked === 'not_authorised') {
            return $this->conflict($id, 'not_authorised', 'The business has not authorised the provider to issue for it. Authorise it on timologise.online.');
        }

        if ($blocked !== null) {
            return $this->conflict($id, 'no_licence', 'There are no documents left to issue under the licence. Buy documents on timologise.online.');
        }

        $armed = $this->takeArmed($document);
        $scenario = $armed === null ? Scenario::Transmitted : Scenario::from($armed['scenario']);

        if ($scenario->refusesBeforeNumbering()) {
            return $this->scenarioAnswer($scenario, $armed['retry_after'] ?? null, $id);
        }

        if ($scenario === Scenario::Refused) {
            // Refused, and given back: no number kept, a draft again.
            $this->documents[$id]['failure'] = 'Rule 102: the VAT amount of a line does not match its category.';

            return $this->conflict($id, 'refused', 'Rule 102: the VAT amount of a line does not match its category.');
        }

        $this->number($id);

        if ($scenario === Scenario::Transmitted) {
            $this->transmit($id);

            return self::json(201, ['data' => $this->invoiceResource($this->documents[$id])]);
        }

        $failure = match ($scenario) {
            Scenario::Held => 'AADE did not answer the provider; the provider will transmit it.',
            Scenario::Correctable => 'Rule 102: the VAT amount of a line does not match its category.',
            default => 'The provider could not be reached.',
        };
        $this->documents[$id] = [
            'state' => 'transmission_failed',
            'held' => $scenario === Scenario::Held,
            'correctable' => $scenario === Scenario::Correctable,
            'collect_after' => $armed['collect_after'],
            'failure' => $failure,
        ] + $this->documents[$id];

        return $this->conflict($id, 'transmission_failed', $failure);
    }

    /**
     * @return Answer
     */
    private function retransmit(int $id): array
    {
        $document = $this->documents[$id];

        if ($document['state'] === 'transmitted') {
            return self::json(200, ['data' => $this->invoiceResource($document)]);
        }

        if ($document['state'] !== 'transmission_failed') {
            return $this->conflict($id, 'not_retransmittable', 'Only a document that holds a number and failed to transmit can be sent again.');
        }

        if ($document['held']) {
            return $this->conflict($id, 'held_by_provider', 'The provider is holding this document and will transmit it. Ask about it instead: POST /collect.');
        }

        if ($this->licence['blocked_by'] === 'not_authorised') {
            return $this->conflict($id, 'not_authorised', 'The business has not authorised the provider to issue for it. Authorise it on timologise.online.');
        }

        $this->transmit($id);

        return self::json(200, ['data' => $this->invoiceResource($this->documents[$id])]);
    }

    /**
     * @return Answer
     */
    private function collect(int $id): array
    {
        $document = $this->documents[$id];

        if ($document['state'] === 'transmitted') {
            return self::json(200, ['data' => $this->invoiceResource($document)]);
        }

        if (!$document['held']) {
            return $this->conflict($id, 'not_held', 'The provider is not holding this document, so there is nothing to collect.');
        }

        $this->documents[$id]['collects']++;

        if ($this->documents[$id]['collects'] >= $document['collect_after']) {
            $this->transmit($id);
        }

        // Still held is the ordinary answer, and a success.
        return self::json(200, ['data' => $this->invoiceResource($this->documents[$id])]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return Answer
     */
    private function credit(int $id, array $body): array
    {
        $reference = $body['external_reference'] ?? null;

        if ($reference !== null && (!is_string($reference) || strlen($reference) > 128)) {
            return self::validation(['external_reference' => ['The external reference field must be a string of at most 128 characters.']]);
        }

        // TIM-121: the credit type follows the original (11.x → 11.4, the rest
        // → 5.1), and a host may name the series to number it from. Validated
        // before a repeat is looked up, as the instance's request rules are.
        $original = $this->documents[$id];
        $originalType = $this->series[$original['series_id']]['invoice_type'] ?? '';
        $creditType = DocumentType::creditNoteFor($originalType);
        $requested = $body['series_id'] ?? null;

        if ($requested !== null && !is_int($requested)) {
            return self::validation(['series_id' => ['The series id field must be an integer.']]);
        }

        $row = $requested === null ? null : ($this->series[$requested] ?? null);

        if ($requested !== null && ($row === null || $row['archived'] || $row['invoice_type'] !== $creditType)) {
            return self::validation(['series_id' => [sprintf(
                'series_id must name an active %s series of this business: a %s is credited with a %s.',
                $creditType,
                $originalType,
                $creditType,
            )]]);
        }

        if (is_string($reference)) {
            foreach ($this->documents as $document) {
                if ($document['external_reference'] === $reference) {
                    return $document['correlated_invoice_id'] === $id
                        ? self::json(200, ['data' => $this->invoiceResource($document)])
                        : $this->conflict($id, 'external_reference_in_use', 'That external_reference already names another document.');
                }
            }
        }

        if ($row !== null) {
            $series = $row['id'];
        } else {
            // The first active series of the credit type, by id.
            $series = null;
            $ids = array_keys($this->series);
            sort($ids);

            foreach ($ids as $candidate) {
                if ($this->series[$candidate]['invoice_type'] === $creditType && !$this->series[$candidate]['archived']) {
                    $series = $candidate;
                    break;
                }
            }
        }

        if ($series === null) {
            return $this->conflict($id, 'no_credit_series', sprintf('There is no credit note series (%s) to number a credit note from.', $creditType));
        }

        if ($original['state'] !== 'transmitted') {
            return $this->conflict($id, 'not_creditable', self::OUR_FAULT);
        }

        $new = ++$this->seq['document'];
        $this->documents[$new] = [
            'series_id' => $series,
            'correlated_invoice_id' => $id,
        ] + $this->draftFrom($new, [
            'series_id' => $series,
            'customer_id' => $original['customer_id'],
            'buyer_reference' => $original['buyer_reference'],
            'payment_method' => $original['payment_method'],
            'lines' => $original['lines'],
        ], is_string($reference) ? $reference : null);

        return self::json(201, ['data' => $this->invoiceResource($this->documents[$new])]);
    }

    /**
     * @return Answer
     */
    private function link(int $id): array
    {
        if ($this->documents[$id]['state'] !== 'transmitted') {
            return $this->conflict($id, 'not_transmitted', 'Only a transmitted document has anything to show.');
        }

        $this->documents[$id]['shared'] = true;
        $url = self::shareUrl($id);

        return self::json(200, ['data' => ['url' => $url, 'pdf_url' => $url . '/pdf']]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return Answer
     */
    private function send(int $id, array $body): array
    {
        $recipients = $body['recipients'] ?? null;
        $problems = [];

        if (!is_array($recipients) || $recipients === [] || count($recipients) > 20) {
            $problems['recipients'] = ['The recipients field must have between 1 and 20 items.'];
        } else {
            foreach (array_values($recipients) as $i => $recipient) {
                $email = is_array($recipient) ? ($recipient['email'] ?? null) : null;

                if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    $problems["recipients.{$i}.email"] = ['The email must be a valid email address.'];
                }
            }
        }

        $language = $body['language'] ?? null;

        if ($language !== null && !in_array($language, ['el', 'en'], true)) {
            $problems['language'] = ['The selected language is invalid.'];
        }

        if ($problems !== []) {
            return self::validation($problems);
        }

        if ($this->documents[$id]['state'] !== 'transmitted') {
            return $this->conflict($id, 'not_transmitted', 'Only a transmitted document can be sent: there is nothing yet for the customer to receive.');
        }

        /** @var list<array{email: string, name?: string|null}> $recipients */
        $language = is_string($language) ? $language : 'el';
        $number = $this->numberOf($this->documents[$id]);

        return self::json(202, ['data' => [
            'sent_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'language' => $language,
            'subject' => ($language === 'en' ? 'Document ' : 'Παραστατικό ') . $number,
            'recipients' => array_map(static fn (array $r): array => ['name' => $r['name'] ?? null, 'email' => $r['email']], $recipients),
        ]]);
    }

    // ------------------------------------------------------------ customers

    /**
     * @param array<string, mixed> $body
     *
     * @return Answer
     */
    private function upsertCustomer(array $body): array
    {
        $problems = [];
        $name = $body['name'] ?? null;
        $country = $body['country'] ?? null;
        // The API fills in the head office (branch 0) when none is sent.
        $branch = $body['branch'] ?? 0;
        $vat = $body['vat_number'] ?? null;

        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255) {
            $problems['name'] = ['The name field is required.'];
        }

        if (!is_string($country) || preg_match('/^[A-Za-z]{2}$/', $country) !== 1) {
            $problems['country'] = ['The country field must be 2 letters.'];
        }

        if (!is_int($branch) || $branch < 0) {
            $problems['branch'] = ['The branch field is required.'];
        }

        if ($vat !== null && !is_string($vat)) {
            $problems['vat_number'] = ['The vat number field must be a string.'];
        } elseif (is_string($vat) && $vat !== '' && $country === 'GR' && !self::validGreekVat($vat)) {
            // Only for Greece; other member states are left to VIES.
            $problems['vat_number'] = ['The VAT number is not a valid Greek ΑΦΜ.'];
        }

        if ($problems !== [] || !is_string($name) || !is_string($country) || !is_int($branch)) {
            return self::validation($problems);
        }

        // As the instance since TIM-264: by the VAT number and the country,
        // never by a placeholder (no digit 1-9: 000000000, N/A) that unrelated
        // buyers share; without a real number, by the integration's reference.
        $reference = is_string($body['reference'] ?? null) && $body['reference'] !== '' ? $body['reference'] : null;

        if (is_string($vat) && $vat !== '' && preg_match('/[1-9]/', $vat) === 1) {
            foreach ($this->customers as $customer) {
                if ($customer['vat_number'] === $vat && $customer['country'] === strtoupper($country)) {
                    return self::json(200, ['data' => $this->customerResource($customer)]);
                }
            }
        } elseif ($reference !== null) {
            foreach ($this->customers as $customer) {
                if ($customer['reference'] === $reference && $customer['country'] === strtoupper($country)) {
                    return self::json(200, ['data' => $this->customerResource($customer)]);
                }
            }
        }

        $id = ++$this->seq['customer'];
        $text = static fn (string $key): string => is_string($body[$key] ?? null) ? $body[$key] : '';
        $this->customers[$id] = [
            'id' => $id,
            'name' => $name,
            'vat_number' => is_string($vat) && $vat !== '' ? $vat : null,
            'country' => strtoupper($country),
            'reference' => $reference,
            'email' => $text('email'),
            'address' => [
                'street' => $text('address_street'),
                'number' => $text('address_number'),
                'postal_code' => $text('address_postal_code'),
                'city' => $text('address_city'),
            ],
            'is_public_body' => ($body['is_public_body'] ?? false) === true,
            'public_body_code' => is_string($body['public_body_code'] ?? null) ? $body['public_body_code'] : null,
            'branch' => $branch,
        ];

        return self::json(201, ['data' => $this->customerResource($this->customers[$id])]);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return Answer
     */
    private function lookup(array $query): array
    {
        $vat = $query['vat_number'] ?? null;

        if (!is_string($vat) || $vat === '' || strlen($vat) > 20) {
            return self::validation(['vat_number' => ['The vat number field is required.']]);
        }

        $country = is_string($query['country'] ?? null) ? strtoupper($query['country']) : 'GR';

        // A pasted number often carries its own country: EL094014201.
        if (preg_match('/^([A-Z]{2})(.+)$/', strtoupper($vat), $m) === 1) {
            $country = $m[1] === 'EL' ? 'GR' : $m[1];
            $vat = $m[2];
        }

        if ($country === 'GR' && !self::validGreekVat($vat)) {
            return self::error(422, 'invalid_vat_number', 'This is not a valid Greek VAT number (ΑΦΜ).');
        }

        $entity = $this->registry[$country . ':' . $vat] ?? null;

        if ($entity === null) {
            return self::json(200, ['found' => false, 'reason' => 'Το μητρώο δεν επέστρεψε στοιχεία για αυτόν τον ΑΦΜ.']);
        }

        $field = static fn (string $key): ?string => is_string($entity[$key] ?? null) ? $entity[$key] : null;

        return self::json(200, ['found' => true, 'entity' => [
            'vat_number' => $vat,
            'country' => $country,
            'name' => $field('name'),
            'address' => $field('address'),
            'active' => ($entity['active'] ?? true) !== false,
            'address_street' => $field('address_street'),
            'address_number' => $field('address_number'),
            'address_postal_code' => $field('address_postal_code'),
            'address_city' => $field('address_city'),
            'tax_office' => $field('tax_office'),
            'trade_name' => $field('trade_name'),
            'activity' => $field('activity'),
        ]]);
    }

    // ------------------------------------------------------------- business

    /**
     * @return Answer
     */
    private function licenceAnswer(): array
    {
        $blocked = $this->licence['blocked_by'];
        $used = count(array_filter($this->documents, static fn (array $d): bool => $d['number'] !== null));

        return self::json(200, ['data' => [
            'can_issue' => $blocked === null,
            'blocked_by' => $blocked,
            'licence' => $blocked === 'no_licence' ? null : [
                'code' => 'FAKE-LICENCE',
                'kind' => 'paid',
                'plan' => 'fake',
                'documents_allowed' => 1000,
                'documents_used' => $used,
                'documents_remaining' => max(0, 1000 - $used),
                'starts_on' => gmdate('Y') . '-01-01',
                'valid_until' => gmdate('Y') . '-12-31',
                'days_remaining' => 30,
                'ending_soon' => false,
                'expired' => $blocked === 'expired',
                'documents_over' => 0,
                'overage' => null,
                'overage_rate' => null,
            ],
            'month' => ['issued' => $used, 'limit' => null, 'remaining' => null],
            'plans' => [],
        ]]);
    }

    /**
     * @return Answer
     */
    private function documentRules(): array
    {
        $types = [];

        foreach ($this->series as $series) {
            if (!$series['archived']) {
                $types[$series['invoice_type']] = [
                    'counterparty' => !str_starts_with($series['invoice_type'], '11.'),
                    'counterparty_vat_optional_outside_eu' => in_array($series['invoice_type'], self::VAT_OPTIONAL_OUTSIDE_EU, true),
                ];
            }
        }

        $categories = [];

        foreach (VatCategories::all() as $value => $label) {
            $categories[] = [
                'value' => $value,
                'label' => $label,
                'rate' => VatCategories::rateOf($value),
                'is_exemption' => $value === VatCategories::NO_VAT,
            ];
        }

        return self::json(200, ['data' => [
            'today' => (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Athens')))->format('Y-m-d'),
            'types' => $types,
            'vat_categories' => $categories,
            'vat_exemptions' => [],
            'vat_classifications' => [],
            'eu_member_states' => EuVatTerritory::MEMBER_STATES,
            'measurement_units' => [['value' => 1, 'label' => 'Τεμάχια']],
        ]]);
    }

    // --------------------------------------------------------------- series

    /**
     * @param list<string>         $segments
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     *
     * @return Answer
     */
    private function seriesRoute(string $method, array $segments, array $query, array $body, bool $owner): array
    {
        if ($segments === ['series'] && $method === 'GET') {
            $archived = in_array($query['include_archived'] ?? null, [1, '1', 'true', true], true);
            $type = $query['invoice_type'] ?? null;
            $rows = array_filter(
                $this->series,
                static fn (array $s): bool => ($archived || !$s['archived']) && ($type === null || $s['invoice_type'] === $type),
            );

            return self::json(200, ['data' => array_values(array_map(fn (array $s): array => $this->seriesResource($s), $rows))]);
        }

        $writes = $segments === ['series'] && $method === 'POST'
            || count($segments) === 2 && $method === 'PATCH'
            || count($segments) === 3 && $method === 'POST' && in_array($segments[2], ['archive', 'restore'], true);

        if (!$writes) {
            return count($segments) <= 3 ? self::methodNotAllowed() : self::error(404, 'not_found', 'There is no such endpoint.');
        }

        // Owners only: `forbidden` in the error envelope (TIM-119).
        if (!$owner) {
            return self::error(403, 'forbidden', 'This action is unauthorized.');
        }

        if ($segments === ['series']) {
            return $this->createSeries($body);
        }

        $key = implode('', array_slice($segments, 1, 1));

        if (!ctype_digit($key) || !isset($this->series[(int) $key])) {
            return self::notFound();
        }

        $id = (int) $key;

        if (count($segments) === 3) {
            $this->series[$id] = ['archived' => $segments[2] === 'archive'] + $this->series[$id];

            return self::json(200, ['data' => $this->seriesResource($this->series[$id])]);
        }

        return $this->updateSeries($id, $body);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return Answer
     */
    private function createSeries(array $body): array
    {
        $problems = [];
        $type = $body['invoice_type'] ?? null;
        $code = $body['code'] ?? null;
        $branch = $body['branch_id'] ?? 1;

        if ($branch !== 1) {
            $problems['branch_id'] = ['The selected branch id is invalid.'];
        }

        if (!is_string($type) || !in_array($type, self::INVOICE_TYPES, true)) {
            $problems['invoice_type'] = ['The selected invoice type is invalid.'];
        }

        $problems += $this->seriesFieldProblems($body, null, is_string($type) ? $type : '', true);

        if ($problems !== [] || !is_string($type) || !is_string($code)) {
            return self::validation($problems);
        }

        $startsAt = is_int($body['starts_at'] ?? null) ? $body['starts_at'] : 1;
        $id = ++$this->seq['series'];
        $this->series[$id] = [
            'id' => $id,
            'code' => $code,
            'description' => is_string($body['description'] ?? null) ? $body['description'] : null,
            'invoice_type' => $type,
            'archived' => false,
            'starts_at' => $startsAt,
            'next' => $startsAt,
        ];

        return self::json(201, ['data' => $this->seriesResource($this->series[$id])]);
    }

    /**
     * Only what is sent changes. The code until a document carries it,
     * starts_at until a number was issued (moving the next number with it),
     * the description always, the type never.
     *
     * @param array<string, mixed> $body
     *
     * @return Answer
     */
    private function updateSeries(int $id, array $body): array
    {
        $series = $this->series[$id];
        $problems = $this->seriesFieldProblems($body, $id, $series['invoice_type'], false);

        if ($problems !== []) {
            return self::validation($problems);
        }

        $documents = array_filter($this->documents, static fn (array $d): bool => $d['series_id'] === $id);
        $code = $body['code'] ?? null;

        if (is_string($code) && $code !== $series['code'] && $documents !== []) {
            return self::validation(['code' => ['The code of a series that documents carry cannot change.']]);
        }

        $startsAt = $body['starts_at'] ?? null;
        $moves = is_int($startsAt) && $startsAt !== $series['starts_at'];

        if ($moves && array_filter($documents, static fn (array $d): bool => $d['number'] !== null) !== []) {
            return self::validation(['starts_at' => ['Where a series starts cannot change once it has issued a number.']]);
        }

        if (is_string($code)) {
            $this->series[$id]['code'] = $code;
        }

        if (array_key_exists('description', $body)) {
            $this->series[$id]['description'] = is_string($body['description']) ? $body['description'] : null;
        }

        if ($moves) {
            $this->series[$id] = ['starts_at' => $startsAt, 'next' => $startsAt] + $this->series[$id];
        }

        return self::json(200, ['data' => $this->seriesResource($this->series[$id])]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, list<string>>
     */
    private function seriesFieldProblems(array $body, ?int $ignore, string $type, bool $creating): array
    {
        $problems = [];
        $code = $body['code'] ?? null;

        if ($creating || array_key_exists('code', $body)) {
            if (!is_string($code) || $code === '' || mb_strlen($code) > 32) {
                $problems['code'] = ['The code field is required and at most 32 characters.'];
            } else {
                foreach ($this->series as $other) {
                    if ($other['id'] !== $ignore && $other['code'] === $code && $other['invoice_type'] === $type) {
                        $problems['code'] = ['The code has already been taken.'];
                    }
                }
            }
        }

        $description = $body['description'] ?? null;

        if ($description !== null && (!is_string($description) || mb_strlen($description) > 255)) {
            $problems['description'] = ['The description field must be at most 255 characters.'];
        }

        $startsAt = $body['starts_at'] ?? null;

        if (
            ($startsAt !== null || (!$creating && array_key_exists('starts_at', $body)))
            && (!is_int($startsAt) || $startsAt < 1 || $startsAt > 99999999)
        ) {
            $problems['starts_at'] = ['The starts at field must be between 1 and 99999999.'];
        }

        return $problems;
    }

    // ============================================================ scenarios

    /**
     * @param list<string> $segments
     */
    private function armFromHeader(string $header, array $segments): void
    {
        $parts = array_map('trim', explode(';', $header));
        $scenario = Scenario::tryFrom(strtolower((string) array_shift($parts)));

        if ($scenario === null) {
            return;
        }

        $options = [];

        foreach ($parts as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $options[trim($key)] = (int) trim($value);
        }

        $this->armed[] = [
            'scenario' => $scenario->value,
            'document' => isset($segments[1]) && ctype_digit($segments[1]) ? (int) $segments[1] : null,
            'series' => null,
            'times' => 1,
            'collect_after' => max(1, $options['collect_after'] ?? 1),
            'retry_after' => $options['retry_after'] ?? ($scenario === Scenario::RateLimited ? 60 : null),
            'any_call' => in_array($scenario, [Scenario::RateLimited, Scenario::Unreachable], true)
                && ($segments[0] ?? null) !== 'invoices',
        ];
    }

    /**
     * The first armed scenario that applies to issuing this document, used up.
     *
     * @param Doc $document
     *
     * @return Armed|null
     */
    private function takeArmed(array $document): ?array
    {
        foreach ($this->armed as $index => $armed) {
            if (
                !$armed['any_call']
                && ($armed['document'] === null || $armed['document'] === $document['id'])
                && ($armed['series'] === null || $armed['series'] === $document['series_id'])
            ) {
                $this->consume($index);

                return $armed;
            }
        }

        return null;
    }

    private function consume(int $index): void
    {
        $armed = $this->armed[$index];
        $armed['times']--;

        if ($armed['times'] <= 0) {
            array_splice($this->armed, $index, 1);
        } else {
            $this->armed[$index] = $armed;
        }
    }

    /**
     * @return Answer
     */
    private function scenarioAnswer(Scenario $scenario, ?int $retryAfter, ?int $document = null): array
    {
        $headers = $retryAfter !== null ? ['Retry-After' => (string) $retryAfter] : [];

        return match ($scenario) {
            Scenario::Unreachable => [0, [], ''],
            Scenario::RateLimited => self::error(429, 'too_many_requests', 'Too many calls: 120 a minute per key.', [], $headers + ['Retry-After' => '60']),
            Scenario::SeriesBusy => $this->documentError($document, 'series_busy', 'Another document in this series is with the provider. Try again in a moment.', $headers),
            Scenario::NoLicence => $this->documentError($document, 'no_licence', 'There are no documents left to issue under the licence. Buy documents on timologise.online.'),
            Scenario::NotAuthorised => $this->documentError($document, 'not_authorised', 'The business has not authorised the provider to issue for it. Authorise it on timologise.online.'),
            Scenario::IssuerProfileIncomplete => $this->documentError($document, 'issuer_profile_incomplete', 'The business profile is missing what a document must state about its issuer. Complete it on timologise.online.'),
            default => self::error(500, 'http_500', 'Not an armed-anywhere scenario.'),
        };
    }

    /**
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    private function documentError(?int $document, string $code, string $detail, array $headers = []): array
    {
        return $document === null
            ? self::error(409, $code, $detail, [], $headers)
            : $this->conflict($document, $code, $detail, $headers);
    }

    /**
     * @param list<string> $segments
     *
     * @return Answer
     */
    private function armedFailure(array $segments): array
    {
        $fail = $this->failNext;
        $this->failNext = null;

        if ($fail === null) {
            return self::error(500, 'http_500', 'Nothing armed.');
        }

        $headers = $fail['retry_after'] !== null ? ['Retry-After' => (string) $fail['retry_after']] : [];
        $id = ($segments[0] ?? null) === 'invoices' && isset($segments[1]) && ctype_digit($segments[1]) ? (int) $segments[1] : null;

        if ($fail['detail'] === '') {
            $fail['detail'] = $fail['code'] === 'not_transmitted' && ($segments[2] ?? null) === 'link'
                ? 'Only a transmitted document has anything to show.'
                : self::DETAILS[$fail['code']] ?? 'Refused.';
        }

        if ($fail['code'] === 'unreachable') {
            return [0, [], ''];
        }

        if ($fail['status'] === 409 && $id !== null && isset($this->documents[$id])) {
            return $this->conflict($id, $fail['code'], $fail['detail'], $headers);
        }

        if ($fail['code'] === 'validation_failed' || $fail['code'] === 'not_issuable') {
            return self::json($fail['status'], [
                'error' => ['code' => $fail['code'], 'detail' => $fail['detail']],
                'problems' => $fail['code'] === 'not_issuable' ? [$fail['detail']] : ['field' => [$fail['detail']]],
            ], $headers);
        }

        if ($fail['code'] === 'not_found' && $fail['status'] === 404 && $id !== null) {
            return self::notFound();
        }

        return self::error($fail['status'], $fail['code'], $fail['detail'], [], $headers);
    }

    // ============================================================ documents

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, list<string>>
     */
    private function draftProblems(array $body, ?int $fixedSeries): array
    {
        $problems = [];
        $series = $body['series_id'] ?? null;

        if ($fixedSeries === null) {
            if (!is_int($series) || !isset($this->series[$series]) || $this->series[$series]['archived']) {
                $problems['series_id'] = ['The selected series id is invalid.'];
            }
        }

        $customer = $body['customer_id'] ?? null;

        if ($customer !== null && (!is_int($customer) || !isset($this->customers[$customer]))) {
            $problems['customer_id'] = ['The selected customer id is invalid.'];
        }

        $reference = $body['external_reference'] ?? null;

        if ($reference !== null && (!is_string($reference) || strlen($reference) > 128)) {
            $problems['external_reference'] = ['The external reference field must be a string of at most 128 characters.'];
        }

        $lines = $body['lines'] ?? null;

        if (!is_array($lines) || $lines === []) {
            $problems['lines'] = ['The lines field is required.'];

            return $problems;
        }

        foreach (array_values($lines) as $i => $line) {
            if (!is_array($line)) {
                $problems["lines.{$i}"] = ['A line must be an object.'];
                continue;
            }

            if (!is_string($line['description'] ?? null) || $line['description'] === '') {
                $problems["lines.{$i}.description"] = ['The description field is required.'];
            }

            if (!in_array($line['measurement_unit'] ?? null, [1, 2, 3, 4, 5, 6, 7], true)) {
                $problems["lines.{$i}.measurement_unit"] = ['The measurement unit field is required.'];
            }

            if (!is_numeric($line['quantity'] ?? null) || (float) $line['quantity'] <= 0) {
                $problems["lines.{$i}.quantity"] = ['The quantity must be a number greater than 0.'];
            }

            if (!is_numeric($line['unit_price'] ?? null) || (float) $line['unit_price'] < 0) {
                $problems["lines.{$i}.unit_price"] = ['The unit price must be a number of at least 0.'];
            }

            if (!is_int($line['vat_category'] ?? null) || VatCategories::rateOf($line['vat_category']) === null) {
                $problems["lines.{$i}.vat_category"] = ['The selected vat category is invalid.'];
            }
        }

        return $problems;
    }

    /**
     * Why a draft cannot be issued as it stands (`not_issuable`), as sentences.
     *
     * @param Doc $document
     *
     * @return list<string>
     */
    private function issueProblems(array $document): array
    {
        $type = $this->series[$document['series_id']]['invoice_type'];
        $customer = $document['customer_id'] === null ? null : ($this->customers[$document['customer_id']] ?? null);
        $problems = [];

        // A credit note of a retail receipt credits the instance's own retail
        // customer (Πελάτης Λιανικής), which the fake does not model.
        $original = $document['correlated_invoice_id'] === null ? null : ($this->documents[$document['correlated_invoice_id']] ?? null);
        $creditsRetail = $original !== null && str_starts_with($this->series[$original['series_id']]['invoice_type'] ?? '', '11.');

        if ($creditsRetail) {
            // Nothing to require.
        } elseif (str_starts_with($type, '11.')) {
            if ($customer !== null) {
                $problems[] = sprintf('A %s document names no counterparty.', $type);
            }
        } elseif ($customer === null) {
            $problems[] = sprintf('A %s document must name its counterparty.', $type);
        } elseif ($customer['vat_number'] === null && !$this->identifiedWithoutVat($type, $original, $customer)) {
            $problems[] = sprintf('A %s document requires a counterparty with a VAT number.', $type);
        }

        // As DocumentValidator: category 7 is the exemption, and says why;
        // no other category may claim an exemption.
        foreach ($document['lines'] as $i => $line) {
            $exempt = ($line['vat_category'] ?? null) === VatCategories::NO_VAT;
            $claimed = ($line['vat_exemption_category'] ?? null) !== null;

            if ($exempt && !$claimed) {
                $problems[] = sprintf('Line %d carries no VAT and must say why (vat_exemption_category).', $i + 1);
            } elseif (!$exempt && $claimed) {
                $problems[] = sprintf('Line %d charges VAT and cannot claim an exemption.', $i + 1);
            }
        }

        return $problems;
    }

    /**
     * Whether a counterparty without a VAT number is identified enough (TIM-122):
     * on a 1.3/2.3, or a credit note against one, to a country outside Greece
     * and the EU, a name and a country are. A blank country never is.
     *
     * @param Doc|null    $original The document a credit note credits.
     * @param CustomerRow $customer
     */
    private function identifiedWithoutVat(string $type, ?array $original, array $customer): bool
    {
        if ($original !== null) {
            $type = $this->series[$original['series_id']]['invoice_type'] ?? $type;
        }

        return in_array($type, self::VAT_OPTIONAL_OUTSIDE_EU, true)
            && trim($customer['name']) !== ''
            && trim($customer['country']) !== ''
            && !EuVatTerritory::contains($customer['country']);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return Doc
     */
    private function draftFrom(int $id, array $body, ?string $reference): array
    {
        $lines = [];

        foreach (is_array($body['lines'] ?? null) ? array_values($body['lines']) : [] as $line) {
            if (is_array($line)) {
                /** @var array<string, mixed> $line */
                $lines[] = $line;
            }
        }

        $string = static fn (string $key): ?string => is_string($body[$key] ?? null) ? $body[$key] : null;

        return [
            'id' => $id,
            'state' => 'draft',
            'number' => null,
            'series_id' => is_int($body['series_id'] ?? null) ? $body['series_id'] : 0,
            'customer_id' => is_int($body['customer_id'] ?? null) ? $body['customer_id'] : null,
            'correlated_invoice_id' => is_int($body['correlated_invoice_id'] ?? null) ? $body['correlated_invoice_id'] : null,
            'external_reference' => $reference,
            'issue_date' => null,
            'due_date' => $string('due_date'),
            'payment_method' => is_int($body['payment_method'] ?? null) ? $body['payment_method'] : 3,
            'notes' => $string('notes'),
            'buyer_reference' => $string('buyer_reference'),
            'lines' => $lines,
            'mark' => null,
            'failure' => null,
            'held' => false,
            'correctable' => false,
            'collects' => 0,
            'collect_after' => 1,
            'shared' => false,
        ];
    }

    /**
     * Takes the series' next number: gapless, because nothing gives one back
     * once it is taken (a refusal before numbering never takes one).
     */
    private function number(int $id): void
    {
        if ($this->documents[$id]['number'] !== null) {
            return;
        }

        $series = $this->documents[$id]['series_id'];
        $this->documents[$id]['number'] = $this->series[$series]['next']++;
    }

    private function transmit(int $id): void
    {
        $this->number($id);
        $this->documents[$id] = [
            'state' => 'transmitted',
            'mark' => (string) (400000000000000 + ++$this->seq['mark']),
            'issue_date' => $this->documents[$id]['issue_date'] ?? gmdate('Y-m-d'),
            'held' => false,
            'correctable' => false,
            'failure' => null,
        ] + $this->documents[$id];
    }

    /**
     * A 409 with the document travelling beside it.
     *
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    private function conflict(int $id, string $code, string $detail, array $headers = []): array
    {
        return self::error(409, $code, $detail, ['invoice' => $this->invoiceResource($this->documents[$id])], $headers);
    }

    // ============================================================ resources

    /**
     * @param Doc $d
     */
    private function numberOf(array $d): ?string
    {
        return $d['number'] === null ? null : $this->series[$d['series_id']]['code'] . '-' . $d['number'];
    }

    /**
     * InvoiceResource.
     *
     * @param Doc $d
     *
     * @return array<string, mixed>
     */
    private function invoiceResource(array $d, bool $withLines = true): array
    {
        $series = $this->series[$d['series_id']] ?? ['code' => '?', 'invoice_type' => '1.1'];
        $customer = $d['customer_id'] === null ? null : ($this->customers[$d['customer_id']] ?? null);
        [$net, $vat] = [0.0, 0.0];

        foreach ($d['lines'] as $line) {
            $amount = (is_numeric($line['quantity'] ?? null) ? (float) $line['quantity'] : 0.0)
                * (is_numeric($line['unit_price'] ?? null) ? (float) $line['unit_price'] : 0.0);
            $net += $amount;
            $vat += $amount * (VatCategories::rateOf(is_int($line['vat_category'] ?? null) ? $line['vat_category'] : 0) ?? 0.0) / 100;
        }

        $transmitted = $d['state'] === 'transmitted';
        $resource = [
            'id' => $d['id'],
            'state' => $d['state'],
            'number' => $this->numberOf($d),
            'invoice_type' => $series['invoice_type'],
            'series_code' => $series['code'],
            'external_reference' => $d['external_reference'],
            'issue_date' => $d['issue_date'],
            'due_date' => $d['due_date'],
            'currency' => 'EUR',
            'payment_method' => $d['payment_method'],
            'net_value' => number_format($net, 2, '.', ''),
            'vat_amount' => number_format($vat, 2, '.', ''),
            'total_value' => number_format($net + $vat, 2, '.', ''),
            'correlated_invoice_id' => $d['correlated_invoice_id'],
            'mark' => $d['mark'],
            'uid' => $transmitted ? strtoupper(sha1('uid' . $d['id'])) : null,
            'authentication_code' => $transmitted ? strtoupper(substr(sha1('auth' . $d['id']), 0, 32)) : null,
            'qr_url' => $transmitted ? 'https://mydataapidev.aade.gr/TimologioQR/QRInfo?q=fake' . $d['id'] : null,
            'share_url' => $d['shared'] ? self::shareUrl($d['id']) : null,
            'counterparty' => [
                'name' => $customer['name'] ?? 'Πελάτης Λιανικής',
                'vat_number' => $customer['vat_number'] ?? null,
            ],
            'transmission_failure' => $d['failure'],
            'held_by_provider' => $d['held'],
            'cancellable' => false,
            'card_payment' => null,
            'card_payments' => [],
            'correctable' => $d['correctable'],
            'series_id' => $d['series_id'],
            'customer_id' => $d['customer_id'],
            'buyer_reference' => $d['buyer_reference'],
            'notes' => $d['notes'],
        ];

        if ($withLines) {
            $resource['lines'] = $d['lines'];
        }

        return $resource;
    }

    /**
     * @param SeriesRow $s
     *
     * @return array<string, mixed>
     */
    private function seriesResource(array $s): array
    {
        return [
            'id' => $s['id'],
            'code' => $s['code'],
            'description' => $s['description'],
            'invoice_type' => $s['invoice_type'],
            'invoice_type_label' => 'Παραστατικό ' . $s['invoice_type'],
            'invoice_type_label_en' => \TimologiseOnline\Document\DocumentType::all()[$s['invoice_type']] ?? 'Document type ' . $s['invoice_type'],
            'branch' => ['id' => 1, 'aade_branch_code' => 0, 'name' => 'Head office'],
            'archived' => $s['archived'],
            'starts_at' => $s['starts_at'],
            'next_number' => $s['next'],
        ];
    }

    /**
     * @param CustomerRow $c
     *
     * @return array<string, mixed>
     */
    private function customerResource(array $c): array
    {
        return $c + ['locked' => false, 'contacts' => []];
    }

    // ============================================================== helpers

    private static function shareUrl(int $id): string
    {
        return self::ORIGIN . '/d/' . substr(sha1('share' . $id), 0, 24);
    }

    private static function validGreekVat(string $vat): bool
    {
        if (preg_match('/^\d{9}$/', $vat) !== 1) {
            return false;
        }

        $sum = 0;

        for ($i = 0; $i < 8; $i++) {
            $sum += (int) $vat[$i] * (2 ** (8 - $i));
        }

        return $sum % 11 % 10 === (int) $vat[8];
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    private static function json(int $status, array $payload, array $headers = []): array
    {
        return [
            $status,
            ['Content-Type' => 'application/json'] + $headers,
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
        ];
    }

    /**
     * @param array<string, mixed>  $extra
     * @param array<string, string> $headers
     *
     * @return Answer
     */
    private static function error(int $status, string $code, string $detail, array $extra = [], array $headers = []): array
    {
        return self::json($status, ['error' => ['code' => $code, 'detail' => $detail]] + $extra, $headers);
    }

    /**
     * @param array<string, list<string>> $problems
     *
     * @return Answer
     */
    private static function validation(array $problems): array
    {
        return self::json(422, ['error' => ['code' => 'validation_failed', 'detail' => 'The request was not valid.'], 'problems' => $problems]);
    }

    /**
     * A missing record: `not_found` in the error envelope, naming no model
     * class (TIM-119).
     *
     * @return Answer
     */
    private static function notFound(): array
    {
        return self::error(404, 'not_found', 'Nothing with that id exists for this business.');
    }

    /**
     * @return Answer
     */
    private static function methodNotAllowed(): array
    {
        return self::error(405, 'method_not_allowed', 'That method is not allowed here.');
    }
}
