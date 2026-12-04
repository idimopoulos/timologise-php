<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Contract;

use PHPUnit\Framework\TestCase;
use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseException;
use TimologiseOnline\Testing\FakeApi;
use TimologiseOnline\Testing\Scenario;
use TimologiseOnline\Tests\Support\FakeHarness;

/**
 * Every answer the fake gives, held to the pinned openapi.json: the fake
 * cannot drift from the API without this failing.
 */
final class FakeApiContractTest extends TestCase
{
    /** Codes the client names itself (never in an answer's error.code). */
    private const CLIENT_NAMED = ['not_configured', 'unreachable', 'invalid_response', 'forbidden'];

    /**
     * Every endpoint the client uses, in every state it answers, through the
     * client (so the client reads what the fake says) and directly.
     */
    private function tour(): FakeHarness
    {
        $h = new FakeHarness();
        $c = $h->client;
        $f = $h->fake;
        $retail = (int) $f->seriesFor('11.1');
        $sales = (int) $f->seriesFor('1.1');

        // Customers.
        $customer = $c->upsertCustomer(['name' => 'Πελάτης ΑΕ', 'country' => 'GR', 'vat_number' => '090000045', 'branch' => 0, 'email' => 'a@example.gr']);
        $c->upsertCustomer(['name' => 'Πελάτης ΑΕ', 'country' => 'GR', 'vat_number' => '090000045', 'branch' => 0]);
        $h->call('POST', '/customers', ['name' => '', 'branch' => 0]);
        $c->lookupCustomer('094014201');
        $f->addRegistryEntry('090000045', ['name' => 'ΠΕΛΑΤΗΣ ΑΕ', 'address_city' => 'ΑΘΗΝΑ']);
        $c->lookupCustomer('EL090000045');
        $h->call('GET', '/customers/lookup', null, ['vat_number' => '123456789']);
        $h->call('GET', '/customers/lookup');

        // A retail receipt, start to end.
        $draft = $c->createDraft(FakeHarness::draft($retail));
        $c->createDraft(FakeHarness::draft($retail));
        $c->updateDraft($draft->id, FakeHarness::draft($retail));
        $h->call('POST', "/invoices/{$draft->id}/link");
        $h->call('POST', "/invoices/{$draft->id}/send", ['recipients' => [['email' => 'a@example.gr']]]);
        $h->call('POST', "/invoices/{$draft->id}/retransmit");
        $h->call('POST', "/invoices/{$draft->id}/collect");
        $h->call('POST', "/invoices/{$draft->id}/credit");
        $c->issue($draft->id);
        $c->issue($draft->id);
        $c->retransmit($draft->id);
        $c->collect($draft->id);
        $c->getInvoice($draft->id);
        $c->findByExternalReference('test:order-1');
        $c->link($draft->id);
        $c->send($draft->id, [['email' => 'a@example.gr', 'name' => 'A']], 'en');
        $h->call('POST', "/invoices/{$draft->id}/send", ['recipients' => []]);
        $h->call('PUT', "/invoices/{$draft->id}", FakeHarness::draft($retail));
        $h->call('DELETE', "/invoices/{$draft->id}");
        $h->call('POST', "/invoices/{$draft->id}/cancel");

        // Credit notes.
        $note = $c->credit($draft->id, 'test:refund-1');
        $c->credit($draft->id, 'test:refund-1');
        $h->call('POST', "/invoices/{$note->id}/credit", ['external_reference' => 'test:refund-1']);
        $c->updateDraft($note->id, FakeHarness::draft((int) $f->seriesFor('5.1'), $customer->id, 'ignored'));
        $h->call('POST', '/invoices/999/credit');
        $c->credit($draft->id);
        $h->call('POST', "/invoices/{$draft->id}/credit", ['series_id' => 999]);
        $c->credit($draft->id, 'test:refund-2', (int) $f->seriesFor('11.4'));
        $h->call('DELETE', "/invoices/{$note->id}");

        // An invoice and the refusals around it.
        $h->call('POST', '/invoices', ['series_id' => 999, 'lines' => []]);
        $invoice = $c->createDraft(FakeHarness::draft($sales, null, 'test:order-2'));
        $h->call('POST', "/invoices/{$invoice->id}/issue");
        $c->updateDraft($invoice->id, FakeHarness::draft($sales, $customer->id));

        foreach ([Scenario::SeriesBusy, Scenario::NoLicence, Scenario::NotAuthorised, Scenario::IssuerProfileIncomplete, Scenario::Refused, Scenario::RateLimited] as $scenario) {
            $f->arm($scenario);
            $h->call('POST', "/invoices/{$invoice->id}/issue");
        }

        $f->arm(Scenario::Correctable);
        $h->call('POST', "/invoices/{$invoice->id}/issue");
        $h->call('POST', "/invoices/{$invoice->id}/issue");
        $c->updateDraft($invoice->id, FakeHarness::draft($sales, $customer->id));
        $c->retransmit($invoice->id);

        $held = $c->createDraft(FakeHarness::draft($retail, null, 'test:order-3'));
        $f->arm(Scenario::Held, collectAfter: 2);
        $h->call('POST', "/invoices/{$held->id}/issue");
        $h->call('POST', "/invoices/{$held->id}/retransmit");
        $c->collect($held->id);
        $c->collect($held->id);

        $failed = $c->createDraft(FakeHarness::draft($retail, null, 'test:order-4'));
        $f->arm(Scenario::TransmissionFailed);
        $h->call('POST', "/invoices/{$failed->id}/issue");
        $h->call('POST', "/invoices/{$failed->id}/link");
        $c->retransmit($failed->id);

        $f->setLicence('monthly_cap');
        $c->licence();
        $f->setLicence('no_licence');
        $c->licence();
        $f->setLicence(null);
        $c->licence();
        $c->documentRules();
        $c->ping();

        // Series.
        $c->listSeries();
        $c->listSeries(true, '1.1');
        $new = $c->createSeries('1.1', 'B', 'Second', 120);
        $h->call('POST', '/series', ['invoice_type' => '1.1', 'code' => 'B']);
        $c->updateSeries($new->id, ['description' => null, 'starts_at' => 200, 'code' => 'C']);
        $c->archiveSeries($new->id);
        $c->restoreSeries($new->id);
        $h->call('PATCH', "/series/{$sales}", ['code' => 'Z']);
        $h->call('PATCH', "/series/{$sales}", ['starts_at' => 5]);
        $h->call('POST', '/series/999/archive');
        $h->call('POST', '/series', ['invoice_type' => '1.1', 'code' => 'D'], [], ['Authorization' => 'Bearer ' . FakeApi::MEMBER_TOKEN]);

        // Setup, validation and missing models on every route.
        $f->setSetupIncomplete();
        $h->call('POST', '/invoices', FakeHarness::draft($retail, null, 'test:order-9'));
        $f->setSetupIncomplete(false);
        $fresh = $c->createDraft(FakeHarness::draft($retail, null, 'test:order-10'));
        $h->call('PUT', "/invoices/{$fresh->id}", ['series_id' => $retail, 'lines' => []]);
        $h->call('PUT', '/invoices/999', FakeHarness::draft($retail));
        $h->call('POST', "/invoices/{$draft->id}/credit", ['external_reference' => str_repeat('x', 200)]);

        foreach (['issue', 'retransmit', 'collect', 'credit', 'link', 'send'] as $action) {
            $h->call('POST', "/invoices/999/{$action}", []);
        }

        $h->call('PATCH', '/series/999', ['code' => 'Q']);
        $h->call('POST', '/series/999/restore');

        // Auth, rate limits, routing, missing models.
        $f->arm(Scenario::RateLimited, anyCall: true);
        $h->call('GET', '/licence');
        $h->call('GET', '/licence', null, [], []);
        $h->call('GET', '/licence', null, [], ['Authorization' => 'Bearer nope']);
        $h->call('GET', '/invoices/999');
        $h->call('GET', '/nowhere');
        $h->call('DELETE', '/licence');

        return $h;
    }

    public function testATourOfTheFakeMatchesTheSpec(): void
    {
        $h = $this->tour();

        self::assertSame([], $h->violations);
    }

    /**
     * Every status an operation the client calls documents, the fake answers
     * somewhere in the tour (all but the ones only a failure of ours causes).
     */
    public function testTheTourReachesEveryDocumentedAnswer(): void
    {
        $answered = array_unique($this->tour()->answered);
        $missing = [];
        $spec = FakeHarness::spec();

        foreach (OpenApiContractTest::calls() as [, $method, $template]) {
            $responses = $spec->operation($method, $template)['responses'] ?? [];

            foreach (array_keys(is_array($responses) ? $responses : []) as $status) {
                // 503 (registry) and 502 (send) only come from the outside world: see the
                // error-code test. 401 and 429 are answered before routing, the same for
                // every operation, and toured once on GET /licence. 405 is the fallback's,
                // the same for every address, and toured once on DELETE /licence.
                if (in_array((int) $status, [401, 405, 429, 502, 503], true)) {
                    continue;
                }

                if (!in_array("{$method} {$template} {$status}", $answered, true)) {
                    $missing[] = "{$method} {$template} {$status}";
                }
            }
        }

        self::assertSame([], array_values(array_unique($missing)));
    }

    /**
     * Each gap listed in ResponseValidator is still a gap: the strict run
     * meets it. One that stops showing up was fixed in the spec.
     */
    public function testTheGapsListedAreStillGaps(): void
    {
        $raw = $this->tour()->raw;

        foreach (array_keys(ResponseValidator::GAPS) as $gap) {
            $met = array_filter($raw, static fn (string $v): bool => fnmatch($gap, explode(': ', $v, 2)[0]));
            self::assertNotSame([], $met, "The gap {$gap} no longer shows up; remove it from ResponseValidator::GAPS.");
        }
    }

    /**
     * Every error code the client knows, as the fake sends it, has the shape
     * the spec gives it on an operation that documents it.
     */
    public function testEveryErrorCodeHasTheApisShape(): void
    {
        $spec = FakeHarness::spec();
        $h = new FakeHarness();
        $id = $h->client->createDraft(FakeHarness::draft((int) $h->fake->seriesFor('11.1')))->id;
        $unplaced = [];

        foreach (ErrorCode::cases() as $case) {
            if (in_array($case->value, self::CLIENT_NAMED, true)) {
                continue;
            }

            $placed = false;

            foreach ($spec->paths() as $template => $operations) {
                foreach (array_keys(is_array($operations) ? $operations : []) as $method) {
                    $method = strtoupper((string) $method);
                    $status = $spec->statusFor($method, (string) $template, $case->value);

                    if ($status === null) {
                        continue;
                    }

                    $h->fake->failNextCall($case->value, $status);
                    $path = (string) preg_replace('#\{[^}]+\}#', (string) $id, (string) $template);
                    [$answered, , , $body] = $h->call($method, $path, $method === 'GET' ? null : []);

                    self::assertSame($status, $answered, "{$case->value} on {$method} {$template}");
                    self::assertSame($case->value, FakeHarness::at($body, 'error.code'));
                    $placed = true;
                    break 2;
                }
            }

            if (!$placed) {
                $unplaced[] = $case->value;
            }
        }

        // Every code is documented somewhere since TIM-119.
        self::assertSame([], $unplaced);
        $h->call('DELETE', '/licence');
        $h->call('GET', '/customers/lookup', null, ['vat_number' => '123456789']);
        $h->call('GET', '/nowhere');

        self::assertSame([], $h->violations);
    }

    public function testTheClientReadsEveryRefusalTheFakeSends(): void
    {
        $h = new FakeHarness();
        $id = $h->client->createDraft(FakeHarness::draft((int) $h->fake->seriesFor('11.1')))->id;
        $h->fake->arm(Scenario::SeriesBusy, retryAfter: 7);

        try {
            $h->client->issue($id);
            self::fail('Expected series_busy.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->is(ErrorCode::SeriesBusy));
            self::assertSame(7, $e->retryAfter());
            self::assertSame($id, $e->invoice()['id'] ?? null);
        }

        self::assertSame([], $h->violations);
    }
}
