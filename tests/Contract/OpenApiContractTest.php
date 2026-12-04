<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Contract;

use Closure;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseClient;
use TimologiseOnline\Model\Customer;
use TimologiseOnline\Model\DocumentLink;
use TimologiseOnline\Model\Invoice;
use TimologiseOnline\Model\Licence;
use TimologiseOnline\Model\SentEmail;
use TimologiseOnline\Model\Series;
use TimologiseOnline\Model\VatLookup;
use TimologiseOnline\Tests\Support\Api;
use TimologiseOnline\Tests\Support\FakeHttpClient;

/**
 * Every client method against the pinned openapi.json (tests/fixtures,
 * refreshed with bin/refresh-openapi).
 *
 * For each call: the method and path are an operation the spec has, the body
 * sends only properties the spec declares and every one it requires, the query
 * only parameters it declares; the client parses the success response the
 * spec describes (generated from its schema, every property filled in); and
 * the fields each model reads are fields the spec's schema declares.
 */
final class OpenApiContractTest extends TestCase
{
    /**
     * Query parameters the instance reads that the spec does not declare.
     * Each is a gap in the spec, checked against the controller.
     */
    private const UNDECLARED_QUERY = [
        // SeriesController::index reads both; the generated spec lists neither.
        'GET /series' => ['include_archived', 'invoice_type'],
    ];

    /** Codes the client names itself; the API never sends them in `error.code`. */
    private const CLIENT_NAMED = ['not_configured', 'unreachable', 'invalid_response'];

    /** Codes the instance sends that the spec does not document. */
    private const UNDOCUMENTED = [
        'forbidden', // TIM-119 documents it, but the series writes (TIM-31) were generated before it
    ];

    private static ?OpenApi $spec = null;

    private static function spec(): OpenApi
    {
        return self::$spec ??= new OpenApi(__DIR__ . '/../fixtures/openapi.json');
    }

    /**
     * @return array<string, mixed>
     */
    private static function draft(): array
    {
        return [
            'series_id' => 7,
            'customer_id' => 3,
            'external_reference' => 'wc:shop.example:order-1',
            'payment_method' => 3,
            'lines' => [['description' => 'Thing', 'quantity' => '1', 'unit_price' => '100.00', 'vat_category' => 1]],
        ];
    }

    /**
     * name => [call, method, template, model class whose FIELDS the response must declare, path to the model in the response].
     *
     * @return array<string, array{0: Closure(TimologiseClient): mixed, 1: string, 2: string, 3: class-string|null}>
     */
    public static function calls(): array
    {
        return [
            'create draft' => [static fn (TimologiseClient $c) => $c->createDraft(self::draft()), 'POST', '/invoices', Invoice::class],
            'update draft' => [static fn (TimologiseClient $c) => $c->updateDraft(41, self::draft()), 'PUT', '/invoices/{invoice}', Invoice::class],
            'issue' => [static fn (TimologiseClient $c) => $c->issue(41), 'POST', '/invoices/{invoice}/issue', Invoice::class],
            'retransmit' => [static fn (TimologiseClient $c) => $c->retransmit(41), 'POST', '/invoices/{invoice}/retransmit', Invoice::class],
            'collect' => [static fn (TimologiseClient $c) => $c->collect(41), 'POST', '/invoices/{invoice}/collect', Invoice::class],
            'credit' => [static fn (TimologiseClient $c) => $c->credit(41, 'wc:shop.example:refund-9'), 'POST', '/invoices/{invoice}/credit', Invoice::class],
            'credit, no reference' => [static fn (TimologiseClient $c) => $c->credit(41), 'POST', '/invoices/{invoice}/credit', Invoice::class],
            'credit, with a series' => [static fn (TimologiseClient $c) => $c->credit(41, 'wc:shop.example:refund-9', 12), 'POST', '/invoices/{invoice}/credit', Invoice::class],
            'get invoice' => [static fn (TimologiseClient $c) => $c->getInvoice(41), 'GET', '/invoices/{invoice}', Invoice::class],
            'find by reference' => [static fn (TimologiseClient $c) => $c->findByExternalReference('wc:shop.example:order-1'), 'GET', '/invoices', Invoice::class],
            'link' => [static fn (TimologiseClient $c) => $c->link(41), 'POST', '/invoices/{invoice}/link', DocumentLink::class],
            'send' => [static fn (TimologiseClient $c) => $c->send(41, [['email' => 'a@example.gr', 'name' => 'A']], 'el', 'Hello'), 'POST', '/invoices/{invoice}/send', SentEmail::class],
            'upsert customer' => [static fn (TimologiseClient $c) => $c->upsertCustomer(['name' => 'Πελάτης ΑΕ', 'country' => 'GR', 'vat_number' => '090000045', 'branch' => 0]), 'POST', '/customers', Customer::class],
            'lookup customer' => [static fn (TimologiseClient $c) => $c->lookupCustomer('090000045', 'GR'), 'GET', '/customers/lookup', VatLookup::class],
            'list series' => [static fn (TimologiseClient $c) => $c->listSeries(true, '1.1'), 'GET', '/series', Series::class],
            'create series' => [static fn (TimologiseClient $c) => $c->createSeries('1.1', 'ΤΔΑ', 'Sales', 120, 1), 'POST', '/series', Series::class],
            'update series' => [static fn (TimologiseClient $c) => $c->updateSeries(7, ['code' => 'B', 'description' => null, 'starts_at' => 5]), 'PATCH', '/series/{series}', Series::class],
            'archive series' => [static fn (TimologiseClient $c) => $c->archiveSeries(7), 'POST', '/series/{series}/archive', Series::class],
            'restore series' => [static fn (TimologiseClient $c) => $c->restoreSeries(7), 'POST', '/series/{series}/restore', Series::class],
            'licence' => [static fn (TimologiseClient $c) => $c->licence(), 'GET', '/licence', Licence::class],
            'document rules' => [static fn (TimologiseClient $c) => $c->documentRules(), 'GET', '/document-rules', null],
            'ping' => [static fn (TimologiseClient $c) => $c->ping(), 'GET', '/licence', null],
        ];
    }

    /**
     * @param Closure(TimologiseClient): mixed $call
     * @param class-string|null                $model
     */
    #[DataProvider('calls')]
    public function testTheCallIsOneTheSpecDescribes(Closure $call, string $method, string $template, ?string $model): void
    {
        $spec = self::spec();
        [$status, $schema] = $spec->success($method, $template);
        $http = (new FakeHttpClient())->answerRaw(
            new Response($status, ['Content-Type' => 'application/json'], json_encode($spec->example($schema), JSON_THROW_ON_ERROR)),
        );

        $result = $call(Api::client($http));

        self::assertNotFalse($result, 'The success the spec describes was read as a success.');
        self::assertCount(1, $http->requests);
        $request = $http->last();
        $path = substr($request->getUri()->getPath(), strlen('/api/v1'));

        // The operation.
        self::assertSame($method, $request->getMethod());
        self::assertSame($template, $spec->template($method, $path), "{$method} {$path} is the spec's {$template}");

        // The body.
        $bodySchema = $spec->requestBody($method, $template);
        $raw = (string) $request->getBody();

        if ($raw === '') {
            self::assertFalse(
                $bodySchema !== null && $spec->bodyRequired($method, $template),
                'The spec requires a body that was not sent.',
            );
        } else {
            self::assertNotNull($bodySchema, "{$method} {$template} takes no body, and one was sent.");
            $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($body);
            $shape = $spec->shape($bodySchema);
            self::assertSame([], array_values(array_diff(array_keys($body), array_keys($shape['properties']))), 'Every key sent is declared.');
            self::assertSame([], array_values(array_diff($shape['required'], array_keys($body))), 'Every required key is sent.');
        }

        // The query.
        parse_str($request->getUri()->getQuery(), $query);
        $declared = array_merge($spec->queryParameters($method, $template), self::UNDECLARED_QUERY["{$method} {$template}"] ?? []);
        self::assertSame([], array_values(array_diff(array_keys($query), $declared)), 'Every query parameter is declared.');

        // The fields the model reads.
        if ($model !== null) {
            /** @var list<string> $fields */
            $fields = constant($model . '::FIELDS');
            $properties = array_keys($this->modelShape($schema, $model === VatLookup::class));
            self::assertSame([], array_values(array_diff($fields, $properties)), "{$model} reads only fields the spec declares.");
        }
    }

    /**
     * The properties of the object a model is read from: `data`, `data[]`, or
     * the body itself for the lookup.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function modelShape(array $schema, bool $unwrapped): array
    {
        $spec = self::spec();
        $properties = $spec->shape($schema)['properties'];

        if ($unwrapped) {
            return $properties;
        }

        $data = $spec->resolve($properties['data'] ?? []);

        if (($data['type'] ?? null) === 'array') {
            $data = $data['items'] ?? [];
        }

        return $spec->shape($data)['properties'];
    }

    /**
     * Every refusal the operations this client calls can answer with is a
     * code it knows, so none falls through to "unknown".
     */
    public function testEveryDocumentedRefusalIsAKnownCode(): void
    {
        $known = array_map(static fn (ErrorCode $c): string => $c->value, ErrorCode::cases());
        $missing = [];

        foreach (self::calls() as [, $method, $template]) {
            foreach (self::spec()->errorCodes($method, $template) as $code) {
                if (!in_array($code, $known, true)) {
                    $missing[] = "{$method} {$template}: {$code}";
                }
            }
        }

        self::assertSame([], array_values(array_unique($missing)));
    }

    /**
     * And every code this client knows is one the spec has, the client names
     * itself, or the instance sends without documenting.
     */
    public function testEveryKnownCodeExists(): void
    {
        $documented = self::spec()->allErrorCodes();
        $stray = [];

        foreach (ErrorCode::cases() as $case) {
            if (!in_array($case->value, [...$documented, ...self::CLIENT_NAMED, ...self::UNDOCUMENTED], true)) {
                $stray[] = $case->value;
            }
        }

        self::assertSame([], $stray);
    }

    public function testTheGapsListedHereAreStillGaps(): void
    {
        foreach (self::UNDECLARED_QUERY as $operation => $names) {
            [$method, $template] = explode(' ', $operation, 2);
            self::assertSame([], array_values(array_intersect($names, self::spec()->queryParameters($method, $template))), "{$operation}: the spec now declares it; drop it from UNDECLARED_QUERY.");
        }

        foreach (self::UNDOCUMENTED as $code) {
            self::assertNotContains($code, self::spec()->allErrorCodes(), "The spec now documents {$code}; drop it from UNDOCUMENTED.");
        }
    }
}
