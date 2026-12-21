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

$type   = (new DocumentTypeResolver())->resolve($vatNumber, $billingCountry, $containsGoods, $invoiceRequested ?? null);
// $invoiceRequested: null = the VAT number decides; true = an invoice for the country (outside
// Greece/EU a 1.3/2.3 needs no VAT number; in Greece/EU validate it at checkout); false = a receipt.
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

Credit notes: `$issuer->credit($record, $originalId, $refs->refund($refundId), fn (Invoice $draft) => $editedPayloadOrNull, $creditSeriesId)`.
The credit type follows the original (`DocumentType::creditNoteFor()`: 11.x → 11.4, else 5.1); pass the
series your settings map that type to, or null for the business's first series of it.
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
  draft down with `PUT` and issue it like any other. A credit note whose edit failed (the callback threw, the
  `PUT` was refused) is edited again on the next call, never issued whole.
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

## The fake API, for host tests

`TimologiseOnline\Testing\FakeApi` is a stateful, in-memory stand-in for timologise.online. It ships in
`src/` so the WordPress plugin, the Drupal module and journal9 all test against the same fake, and that fake
can't drift from the API. The library's contract test checks every answer it gives against the pinned
`openapi.json`.

It covers:

- Bearer auth: an owner key (`FakeApi::TOKEN`) and a member key (`FakeApi::MEMBER_TOKEN`), which gets 403 on
  series writes.
- Drafts, then issue. Numbers are per series and gapless (`ALP-1`, `ALP-2`), and issuing sets the ΜΑΡΚ.
- Replays, both by `external_reference` and by issuing the same id twice.
- Credit notes typed after the original (11.x → 11.4, anything else → 5.1), numbered from the `series_id`
  sent or else the first active series of that type (TIM-121), `PUT`, link and send.
- The counterparty rules: a VAT number on every type that names a buyer, except a 1.3/2.3 to a country
  outside Greece and the EU, where a name and a country are enough (TIM-122).
- Customers: upsert and registry lookup, with the Greek ΑΦΜ check digit.
- Licence and a minimal set of document rules.
- Series list, create, update, archive and restore, under the TIM-31 rules.
- 403 `forbidden` and 404 `not_found` in the error envelope (TIM-119).

### In PHPUnit

```php
use TimologiseOnline\Testing\{FakeApi, Scenario};

$fake   = new FakeApi();
$client = new TimologiseClient('https://fake.timologise.online', FakeApi::TOKEN, $fake->psr18($psr17, $psr17), $psr17, $psr17);
// Drupal: $psr17 = new \GuzzleHttp\Psr7\HttpFactory();  anything else: nyholm/psr7's Psr17Factory.

$fake->arm(Scenario::Held, collectAfter: 2);   // the next issue is held; the 2nd collect transmits it
$fake->arm(Scenario::Refused, document: $id);  // only this document
$fake->arm(Scenario::SeriesBusy, series: $seriesId, retryAfter: 5);
$fake->arm(Scenario::NoLicence, times: PHP_INT_MAX);  // until clearScenarios()
$fake->arm(Scenario::Unreachable, anyCall: true);     // the next call of any kind: a NetworkException
$fake->failNextCall('setup_incomplete', 409);         // any error code, in the API's shape
$fake->setLicence('not_authorised'); $fake->setSetupIncomplete(); $fake->release($id);
$fake->addRegistryEntry('094014201', ['name' => 'ΕΤΑΙΡΕΙΑ ΑΕ']);
$fake->reset([['id' => 1, 'code' => 'A', 'invoice_type' => '1.1']]);  // your own series

$fake->documents(); $fake->document($id); $fake->customers(); $fake->series(); $fake->seriesFor('11.1'); $fake->callLog();
```

The scenarios are: `Transmitted` (the default), `Held`, `TransmissionFailed` (retransmittable),
`Correctable`, `Refused`, `SeriesBusy`, `RateLimited`, `NoLicence`, `NotAuthorised`,
`IssuerProfileIncomplete` and `Unreachable`. State is in memory by default. `FakeApi::inFile($path)` keeps it
in a JSON file instead. A host can also keep the state in its own storage by implementing `StateStore`
(a WordPress option, Drupal state).

### As a server (ddev, Behat, a browser)

```sh
vendor/bin/fake-api 127.0.0.1:8099        # or: php -S 0.0.0.0:8099 vendor/timologise/php-client/bin/fake-api
```

Point the module's instance URL at `http://127.0.0.1:8099` and its key at `fake-owner-token`. To run it in
ddev, put this in `.ddev/config.yaml`:

```yaml
web_extra_daemons:
  - name: timologise-fake-api
    command: "php -S 0.0.0.0:8099 vendor/timologise/php-client/bin/fake-api"
    directory: /var/www/html
web_environment:
  - TIMOLOGISE_FAKE_STATE=/tmp/timologise-fake-api.json
```

The site then calls `http://localhost:8099` from inside the web container.

The environment variables are `TIMOLOGISE_FAKE_STATE` (the JSON state file), `TIMOLOGISE_FAKE_TOKEN` and
`TIMOLOGISE_FAKE_MEMBER_TOKEN`. The server also answers control endpoints that aren't part of the real API
and take no key:

| Call | Effect |
|---|---|
| `POST /_fake/reset` `{"series": [...]}` | forget everything (optionally seed series) |
| `POST /_fake/scenario` `{"scenario": "held", "document": 3, "series": 1, "times": 1, "collect_after": 2, "retry_after": 5, "any_call": false}` | arm a scenario |
| `POST /_fake/fail-next` `{"code": "setup_incomplete", "status": 409, "retry_after": null}` | the next call fails with that code |
| `POST /_fake/clear`, `POST /_fake/release/{id}` | drop armed scenarios, release a held document |
| `POST /_fake/licence` `{"blocked_by": "no_licence", "setup_incomplete": false}` | what the licence says |
| `POST /_fake/registry` `{"vat_number": "...", "name": "..."}` | a registry entry for lookups |
| `GET /_fake/state`, `GET /_fake/calls` | read the state, the calls answered |

A test that can't make a second call can also arm a scenario for a single call with a header, for example
`X-Fake-Scenario: held; collect_after=2`. `Unreachable` answers a 502 that isn't JSON, which is what a proxy
in front of a dead instance sends.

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
- Card payments, payments, reminders, tags, templates, inbound documents. The fake answers these only
  through `failNextCall()`, and as 404 otherwise.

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
`FakeApiContractTest` does the same for the fake. It takes a tour of every endpoint and state the client
uses and checks every answer against the response schemas, apart from the gaps listed in
`ResponseValidator::GAPS`, which fail once fixed. It also checks that every error code has the API's shape.

## License

GPL-2.0-or-later. See [LICENSE.txt](LICENSE.txt).
