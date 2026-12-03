# timologise/php-client

A framework-free PHP client for the [timologise.online](https://timologise.online) API, which issues Greek
myDATA documents (AADE) through a licensed provider. It is shared by the WordPress/WooCommerce plugin and
the Drupal module. Each of them keeps its own screens and storage, and they share this library for the
protocol, which is the part that is costly to get wrong.

Status: 0.x, unreleased (COSMOS-1826). Nothing has been transmitted to AADE through it yet.

## Install

```sh
composer require timologise/php-client
```

PHP 8.3 or later. HTTP goes through PSR-18/PSR-17, so you bring the client. Drupal passes Guzzle (with
`guzzlehttp/psr7` as the factories). WordPress needs a small PSR-18 adapter over `wp_remote_request()`.
The library sets no timeout, proxy or TLS options of its own: those come from the HTTP client you pass.

## Usage

```php
use TimologiseOnline\Client\TimologiseClient;
use TimologiseOnline\Issue\{DocumentIssuer, DocumentRecord, DocumentStore, ExternalReference};
use TimologiseOnline\Document\{DocumentType, DocumentTypeResolver};

$client = new TimologiseClient('https://acme.timologise.online', $apiKey, $psr18, $requestFactory, $streamFactory);

// Your storage. save() must be durable when it returns.
$store = new class ($order) implements DocumentStore {
    public function __construct(private $order) {}
    public function save(DocumentRecord $record): void { /* write $record->toArray() to the order */ }
};

$type   = (new DocumentTypeResolver())->resolve($vatNumber, $billingCountry, $containsGoods);
$record = $loadedRecord ?? DocumentRecord::fresh($type, 'invoice');
$refs   = ExternalReference::forSite('wc', $siteUrl);

$outcome = (new DocumentIssuer($client, $store))->issue($record, function () use ($client, $order, $type, $refs, $seriesFor, $lines, $counterparty) {
    $payload = [
        'series_id'          => $seriesFor[$type],           // your settings: type → series (from listSeries())
        'external_reference' => $refs->order($order->id),    // required
        'lines'              => $lines,                       // VAT category per line: your mapping
    ];
    if (DocumentType::hasCounterparty($type)) {
        $payload['customer_id'] = $client->upsertCustomer($counterparty)->id;
    }
    return $payload;
});

// 1. create draft  2. save the draft id (done by DocumentIssuer, before issuing)  3. issue  4. advance
if ($outcome->isIssued()) {
    $mark = $outcome->record->mark;              // and ->number. Both always come from the API.
    $url  = $client->link($outcome->record->draftId)->url;
} elseif ($outcome->shouldRetry()) {
    $queue->later($outcome->retryAfter ?? $yourBackoff);   // call issue()/advance() again with the saved record
}
if ($outcome->needsAttention()) {
    $notifyShop($outcome->failure());            // plain English; translate if you want
}
```

Credit notes: `$issuer->credit($record, $originalId, $refs->refund($refundId), fn (Invoice $draft) => $editedPayloadOrNull)`.
Only credit a document whose record is issued, because the API credits only what AADE has.

## The protocol, in short

- **Two calls, never one.** `createDraft` takes no number and costs nothing. `issue` names a document that
  already exists, so repeating it is answered from that document's state. Save the draft id **before**
  issuing. `DocumentIssuer` does this through your `DocumentStore`.
- **Every draft carries an `external_reference`**. Use one per site and object (`wc:<host>:order-<id>`).
  When a create's answer is lost, repeating it is answered with the same draft.
- **The state decides the next call**, never the message (`DocumentDriver`):
  - `held_by_provider` → **collect**, never resend. The provider has it, and resending registers it at AADE twice.
  - `transmission_failed` (not correctable) → **retransmit**, never issue again, which would spend a second number.
  - `series_busy`, `issue_in_progress`, 429 and 5xx → **wait** (`retryAfter` when the instance gave one). Nothing was consumed.
  - `refused` (draft handed back) and `correctable` → **a person** corrects it on timologise.online. Advancing
    the record again afterwards picks up the ΜΑΡΚ.
  - `no_licence`, `not_authorised`, `issuer_profile_incomplete` → the draft stays a draft, and
    `needsAttention()` is true. Retrying is safe, but only 3 refusals in a row (`blockedLimit` on
    `DocumentDriver`/`DocumentIssuer`) before the record is Failed with the reason. The count is kept on the
    record (`blocked_attempts`) and resets on any other answer. Advancing a Failed record once the business
    is fixed picks it up.
  - `awaiting_payment` (card terminal) → a person. An online shop cannot settle it.
- **The document's link is the host's.** Nothing here calls `link()` after issuing; call it when you need
  the public address (it is the same address every time).
- **Credit notes** come from `POST /invoices/{id}/credit`, which drafts the whole document. You then edit the
  draft down with `PUT` and issue it like any other.
- **No fiscal data is sent.** `createDraft`/`updateDraft` refuse `number`, `mark` and `issue_date`. The API
  numbers and dates a document when it is issued.
- **Nothing is logged.** Payloads hold customer PII. Exceptions carry the API's `error.detail` and never the request.

## Public API

| Class | What |
|---|---|
| `Client\TimologiseClient` | `createDraft`, `updateDraft`, `issue`, `retransmit`, `collect`, `credit`, `getInvoice`, `findByExternalReference`, `link`, `send`, `upsertCustomer`, `lookupCustomer`, `listSeries`, `createSeries`, `updateSeries`, `archiveSeries`, `restoreSeries`, `licence`, `documentRules`, `ping` |
| `Client\TimologiseException` | `errorCode()`, `error(): ?ErrorCode`, `is()`, `status()`, `retryAfter()`, `invoice()`, `problems()`, `isRetryable()` |
| `Client\ErrorCode` | every documented `error.code`, `isRetryable()`, `isBusinessSide()` |
| `Model\*` | `Invoice`, `Series`, `Customer`, `DocumentLink`, `SentEmail`, `Licence`, `VatLookup` (typed fields + `raw`) |
| `Issue\DocumentIssuer` | `issue()`, `credit()`, `advance()`: the whole protocol, saving through `DocumentStore` |
| `Issue\DocumentDriver` | `advance(DocumentRecord): Outcome`: one call, chosen by state |
| `Issue\DocumentRecord`, `RecordState`, `Outcome` | the record (reads the WordPress plugin's stored arrays), its states, what a step decided |
| `Issue\ExternalReference` | `forSite('wc', $url)->order($id)` / `->refund($id)` |
| `Document\DocumentType`, `DocumentTypeResolver`, `EuVatTerritory` | which myDATA type a sale requires |
| `Tax\VatCategories` | the categories, their rates, a suggestion from a percentage |

## Deliberately not here

- Settings and settings screens: the instance URL, which series maps to which type, and which shop tax rate
  maps to which VAT category.
- Key storage. The API key is passed in, and storing it is the host's job.
- Queues, cron and retry scheduling. The library tells you whether to come back and when.
- Entities, order meta and database tables. You get `DocumentStore` and `toArray()`/`fromArray()`.
- Screens, notices, order notes and translations.
- Building a payload from an order (lines, shipping, fees, discounts) and the goods/services
  classification of products.
- The full VAT table: exemption reasons per category and per document type (COSMOS-1828). The instance
  publishes it in `documentRules()`.
- Card payments, payments, reminders, tags, templates, inbound documents.

## Development

```sh
docker run --rm -v "$PWD:/app" -w /app --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer composer:2 update
docker run --rm -v "$PWD:/app" -w /app --user "$(id -u):$(id -g)" php:8.3-cli vendor/bin/phpunit
docker run --rm -v "$PWD:/app" -w /app --user "$(id -u):$(id -g)" php:8.3-cli vendor/bin/phpstan analyse --memory-limit=1G
docker run --rm -v "$PWD:/app" -w /app --user "$(id -u):$(id -g)" php:8.3-cli vendor/bin/phpcs
```

`tests/Contract` checks every client call against a pinned copy of the API spec in
`tests/fixtures/openapi.json` (its source ref is in `openapi.source`). The check covers method and path,
body keys (no undeclared key, every required key sent), query parameters, the fields each model reads, and
whether every documented error code is known. Refresh the copy with `bin/refresh-openapi [ref]` (default
`origin/main`), then review the diff. The places where the spec and the instance disagree are listed in
that test (`UNDECLARED_QUERY`, `UNDOCUMENTED`), and it fails once a gap is fixed upstream.
