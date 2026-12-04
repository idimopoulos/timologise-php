<?php

declare(strict_types=1);

namespace TimologiseOnline\Client;

use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use TimologiseOnline\Model\Customer;
use TimologiseOnline\Model\DocumentLink;
use TimologiseOnline\Model\Fields;
use TimologiseOnline\Model\Invoice;
use TimologiseOnline\Model\Licence;
use TimologiseOnline\Model\SentEmail;
use TimologiseOnline\Model\Series;
use TimologiseOnline\Model\VatLookup;

/**
 * The timologise.online API client, for one business (one API key).
 *
 * Issuing is two calls and the split is the point: creating a draft costs
 * nothing, so a lost response costs at worst a spare draft, while issuing
 * names a document that already exists and can therefore be answered from
 * that document's state rather than by transmitting a second time. Numbering
 * in Greek invoicing is gapless by law, so a double transmission is a document
 * number that cannot be recovered. That is why no method here wraps the two
 * calls into one.
 *
 * HTTP goes through PSR-18/PSR-17, so the host's own client is used with its
 * proxy, certificates and timeouts. Nothing is logged: payloads carry the
 * customer's name, address and VAT number.
 */
final class TimologiseClient
{
    /** Keys a draft never carries: the instance numbers, dates and registers a document itself. */
    private const FORBIDDEN_DRAFT_KEYS = ['number', 'mark', 'issue_date', 'uid', 'authentication_code'];

    private const SERIES_CHANGES = ['code', 'description', 'starts_at'];

    private readonly string $baseUrl;

    /**
     * @param string $baseUrl The instance, e.g. https://acme.timologise.online (with or without /api/v1).
     * @param string $token   The business's API key.
     */
    public function __construct(
        string $baseUrl,
        private readonly string $token,
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
        private readonly string $userAgent = 'timologise-php',
    ) {
        $url = rtrim(trim($baseUrl), '/');

        if (str_ends_with($url, '/api/v1')) {
            $url = substr($url, 0, -strlen('/api/v1'));
        }

        $this->baseUrl = $url;
    }

    // ---------------------------------------------------------------- issuing

    /**
     * Stage one: create a draft. No number is taken and nothing reaches AADE.
     *
     * Give it an `external_reference`: a create repeated under the same one
     * answers with the first draft (in whatever state it is now) instead of
     * making a second.
     *
     * @param array<string, mixed> $invoice A StoreApiInvoiceRequest body.
     */
    public function createDraft(array $invoice): Invoice
    {
        self::assertNoFiscalFields($invoice);

        return $this->invoice('POST', 'invoices', $invoice);
    }

    /**
     * Rewrites a draft (or a correctable document) whole: send everything it
     * should hold, lines included, not only what changed.
     *
     * @param array<string, mixed> $invoice A StoreApiInvoiceRequest body.
     */
    public function updateDraft(int $id, array $invoice): Invoice
    {
        self::assertNoFiscalFields($invoice);

        return $this->invoice('PUT', 'invoices/' . self::id($id), $invoice);
    }

    /**
     * Stage two: issue a draft. Safe to repeat for the same id: a transmitted
     * document answers with the ΜΑΡΚ it was given.
     *
     * Never call this for a document that holds a number and failed to
     * transmit (retransmit()), nor for one the provider holds (collect()).
     * DocumentDriver makes that choice from the state.
     */
    public function issue(int $id): Invoice
    {
        return $this->invoice('POST', 'invoices/' . self::id($id) . '/issue');
    }

    /**
     * Sends again a numbered document whose transmission failed. Never issue()
     * for that: it would take a second number.
     */
    public function retransmit(int $id): Invoice
    {
        return $this->invoice('POST', 'invoices/' . self::id($id) . '/retransmit');
    }

    /**
     * Asks what became of a document the provider holds. Nothing is sent;
     * "still held" comes back as an ordinary answer.
     */
    public function collect(int $id): Invoice
    {
        return $this->invoice('POST', 'invoices/' . self::id($id) . '/collect');
    }

    /**
     * Drafts a credit note for the whole of a transmitted document. Crediting
     * part of it is updateDraft() on the result before issuing it.
     *
     * The credit type follows the original: a retail receipt (11.x) is credited
     * by an 11.4, anything else by a correlated 5.1.
     *
     * @param string|null $externalReference Makes a repeat answer with the first credit note.
     * @param int|null    $seriesId          The series to number it from: an active series of the
     *                                       credit type. Null takes the business's first one.
     */
    public function credit(int $id, ?string $externalReference = null, ?int $seriesId = null): Invoice
    {
        $body = [];

        if ($externalReference !== null) {
            $body['external_reference'] = $externalReference;
        }

        if ($seriesId !== null) {
            $body['series_id'] = $seriesId;
        }

        return $this->invoice('POST', 'invoices/' . self::id($id) . '/credit', $body === [] ? null : $body);
    }

    public function getInvoice(int $id): Invoice
    {
        return $this->invoice('GET', 'invoices/' . self::id($id));
    }

    /**
     * The document created under an external reference, if any.
     *
     * For a host that lost a create answer and wants to look before drafting
     * again (drafting again under the same reference is equally safe).
     */
    public function findByExternalReference(string $externalReference): ?Invoice
    {
        $response = $this->request('GET', 'invoices', null, ['external_reference' => $externalReference, 'per_page' => 1]);
        $data = $response['data'] ?? null;

        if (!is_array($data) || !isset($data[0]) || !is_array($data[0])) {
            return null;
        }

        /** @var array<string, mixed> $first */
        $first = $data[0];

        return Invoice::fromArray($first);
    }

    /**
     * Mints the document's public address. Asking twice returns the same one.
     */
    public function link(int $id): DocumentLink
    {
        return DocumentLink::fromArray($this->data('POST', 'invoices/' . self::id($id) . '/link'));
    }

    /**
     * Emails the document to its customer.
     *
     * The language is left to the API unless the caller means it: it works it
     * out from the customer.
     *
     * @param list<array{email: string, name?: string|null}> $recipients
     * @param 'el'|'en'|null                                 $language
     */
    public function send(int $id, array $recipients, ?string $language = null, ?string $body = null): SentEmail
    {
        $payload = ['recipients' => $recipients];

        if ($language !== null) {
            $payload['language'] = $language;
        }

        if ($body !== null) {
            $payload['body'] = $body;
        }

        return SentEmail::fromArray($this->data('POST', 'invoices/' . self::id($id) . '/send', $payload));
    }

    // -------------------------------------------------------------- customers

    /**
     * Finds or creates the counterparty: a known VAT number answers with the
     * existing record, so asking twice is the same as asking once.
     *
     * @param array<string, mixed> $customer A StoreApiCustomerRequest body.
     */
    public function upsertCustomer(array $customer): Customer
    {
        return Customer::fromArray($this->data('POST', 'customers', $customer));
    }

    /**
     * What AADE's (or VIES's) registry holds for a VAT number. Reads only.
     */
    public function lookupCustomer(string $vatNumber, ?string $country = null): VatLookup
    {
        $query = ['vat_number' => $vatNumber];

        if ($country !== null) {
            $query['country'] = $country;
        }

        // The one answer not wrapped in `data`.
        return VatLookup::fromArray($this->request('GET', 'customers/lookup', null, $query));
    }

    // ----------------------------------------------------------------- series

    /**
     * The series this business can issue under.
     *
     * @return list<Series>
     */
    public function listSeries(bool $includeArchived = false, ?string $invoiceType = null): array
    {
        $query = [];

        if ($includeArchived) {
            $query['include_archived'] = 1;
        }

        if ($invoiceType !== null) {
            $query['invoice_type'] = $invoiceType;
        }

        $response = $this->request('GET', 'series', null, $query);
        $data = $response['data'] ?? null;

        if (!is_array($data)) {
            return [];
        }

        $series = [];

        foreach ($data as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $series[] = Series::fromArray($row);
            }
        }

        return $series;
    }

    /**
     * Creates a series. Owner tokens only (403 `forbidden` otherwise).
     *
     * @param int|null $startsAt Where numbering begins, for a series moved from another system.
     * @param int|null $branchId Defaults to the head office (AADE branch 0).
     */
    public function createSeries(
        string $invoiceType,
        string $code,
        ?string $description = null,
        ?int $startsAt = null,
        ?int $branchId = null,
    ): Series {
        $payload = ['invoice_type' => $invoiceType, 'code' => $code];

        if ($description !== null) {
            $payload['description'] = $description;
        }

        if ($startsAt !== null) {
            $payload['starts_at'] = $startsAt;
        }

        if ($branchId !== null) {
            $payload['branch_id'] = $branchId;
        }

        return Series::fromArray($this->data('POST', 'series', $payload));
    }

    /**
     * Changes a series: only what is sent changes. The code until a document
     * carries it, `starts_at` until the series has issued a number, the
     * description always, the document type never. Owner tokens only.
     *
     * @param array{code?: string, description?: string|null, starts_at?: int} $changes
     */
    public function updateSeries(int $id, array $changes): Series
    {
        $unknown = array_diff(array_keys($changes), self::SERIES_CHANGES);

        if ($unknown !== []) {
            throw new InvalidArgumentException(
                'A series can change only its code, description and starts_at; not: ' . implode(', ', $unknown) . '.',
            );
        }

        return Series::fromArray($this->data('PATCH', 'series/' . self::id($id), $changes));
    }

    /**
     * Stops a series being offered for issuing. Its documents are untouched.
     */
    public function archiveSeries(int $id): Series
    {
        return Series::fromArray($this->data('POST', 'series/' . self::id($id) . '/archive'));
    }

    /**
     * Un-archives a series (`POST /series/{id}/restore`).
     */
    public function restoreSeries(int $id): Series
    {
        return Series::fromArray($this->data('POST', 'series/' . self::id($id) . '/restore'));
    }

    // --------------------------------------------------------------- business

    /**
     * Whether a document composed now would be transmitted, and what stops it.
     */
    public function licence(): Licence
    {
        return Licence::fromArray($this->data('GET', 'licence'));
    }

    /**
     * What each document type this business has a series for permits, the VAT
     * categories and exemptions, the EU member states, today's date in Athens.
     *
     * @return array<string, mixed>
     */
    public function documentRules(): array
    {
        return $this->data('GET', 'document-rules');
    }

    /**
     * Whether the URL and key work (GET /licence: cheap, and readable by any
     * key). Never throws.
     */
    public function ping(): bool
    {
        try {
            $this->request('GET', 'licence');

            return true;
        } catch (TimologiseException) {
            return false;
        }
    }

    // --------------------------------------------------------------- plumbing

    /**
     * @param array<string, mixed>|null $body
     */
    private function invoice(string $method, string $path, ?array $body = null): Invoice
    {
        return Invoice::fromArray($this->data($method, $path, $body));
    }

    /**
     * The `data` object of an answer.
     *
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function data(string $method, string $path, ?array $body = null): array
    {
        return Fields::object($this->request($method, $path, $body), 'data', 'response');
    }

    /**
     * Makes one call, and turns a refusal into an exception.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, scalar>     $query
     *
     * @return array<string, mixed>
     *
     * @throws TimologiseException
     */
    private function request(string $method, string $path, ?array $body = null, array $query = []): array
    {
        if ($this->baseUrl === '' || $this->token === '') {
            throw new TimologiseException(
                'timologise.online is not configured: set the instance URL and an API key.',
                ErrorCode::NotConfigured->value,
            );
        }

        $url = $this->baseUrl . '/api/v1/' . $path;

        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $request = $this->requests->createRequest($method, $url)
            ->withHeader('Authorization', 'Bearer ' . $this->token)
            ->withHeader('Accept', 'application/json')
            ->withHeader('User-Agent', $this->userAgent);

        if ($body !== null) {
            $json = json_encode(
                $body === [] ? new \stdClass() : $body,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
            );

            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream($json));
        }

        try {
            $response = $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            // The transport's message, never the payload: it carries the
            // customer's name, address and VAT number.
            throw new TimologiseException(
                'timologise.online could not be reached: ' . $e->getMessage(),
                ErrorCode::Unreachable->value,
                0,
                [],
                null,
                $e,
            );
        }

        $status = $response->getStatusCode();
        $decoded = self::decode($response);

        if ($status >= 200 && $status < 300) {
            if ($decoded === null) {
                throw new TimologiseException(
                    sprintf('timologise.online answered %d with something that is not JSON.', $status),
                    ErrorCode::InvalidResponse->value,
                    $status,
                );
            }

            return $decoded;
        }

        $decoded ??= [];

        throw new TimologiseException(
            self::detailOf($decoded, $status),
            self::codeOf($decoded, $status),
            $status,
            $decoded,
            self::retryAfterOf($response),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decode(ResponseInterface $response): ?array
    {
        $body = (string) $response->getBody();

        if (trim($body) === '') {
            return [];
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private static function codeOf(array $decoded, int $status): string
    {
        $error = $decoded['error'] ?? null;

        if (is_array($error) && isset($error['code']) && is_string($error['code']) && $error['code'] !== '') {
            return $error['code'];
        }

        // A bare 404/403: what an instance from before TIM-119 sends for a
        // missing record and an owner-only route.
        return match ($status) {
            404 => ErrorCode::NotFound->value,
            403 => ErrorCode::Forbidden->value,
            429 => ErrorCode::TooManyRequests->value,
            default => 'http_' . $status,
        };
    }

    /**
     * What a refusal said, with the offending fields folded in: a validation
     * refusal that does not say which field is unactionable.
     *
     * @param array<string, mixed> $decoded
     */
    private static function detailOf(array $decoded, int $status): string
    {
        $error = $decoded['error'] ?? null;
        $detail = match (true) {
            is_array($error) && isset($error['detail']) && is_string($error['detail']) => $error['detail'],
            isset($decoded['message']) && is_string($decoded['message']) && $decoded['message'] !== '' => $decoded['message'],
            default => sprintf('timologise.online refused the request (HTTP %d).', $status),
        };

        $problems = $decoded['problems'] ?? null;

        if (is_string($problems) && $problems !== '') {
            return $detail . ' (' . $problems . ')';
        }

        if (!is_array($problems)) {
            return $detail;
        }

        $parts = [];

        foreach ($problems as $field => $messages) {
            $text = implode(' ', array_filter(
                is_array($messages) ? $messages : [$messages],
                static fn (mixed $m): bool => is_string($m),
            ));
            $parts[] = is_int($field) ? $text : $field . ': ' . $text;
        }

        return $parts === [] ? $detail : $detail . ' (' . implode('; ', $parts) . ')';
    }

    private static function retryAfterOf(ResponseInterface $response): ?int
    {
        $header = trim($response->getHeaderLine('Retry-After'));

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header > 0 ? (int) $header : null;
        }

        $at = strtotime($header);

        return $at === false ? null : max(1, $at - time());
    }

    private static function id(int $id): string
    {
        // An empty or zero id turns `invoices/{id}/issue` into a different
        // call; refuse it here rather than at the instance.
        if ($id <= 0) {
            throw new InvalidArgumentException(sprintf('Not a document or series id: %d.', $id));
        }

        return (string) $id;
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private static function assertNoFiscalFields(array $invoice): void
    {
        $present = array_values(array_intersect(array_keys($invoice), self::FORBIDDEN_DRAFT_KEYS));

        if ($present !== []) {
            throw new InvalidArgumentException(
                'A draft never carries ' . implode(', ', $present)
                . ': the instance numbers, dates and registers a document when it is issued.',
            );
        }
    }
}
