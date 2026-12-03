<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Testing;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseException;
use TimologiseOnline\Testing\FakeApi;
use TimologiseOnline\Testing\Scenario;
use TimologiseOnline\Tests\Support\FakeHarness;

/**
 * The fake's own behaviour. Its shapes are FakeApiContractTest's business.
 */
final class FakeApiTest extends TestCase
{
    private FakeHarness $h;

    protected function setUp(): void
    {
        $this->h = new FakeHarness();
    }

    protected function tearDown(): void
    {
        self::assertSame([], $this->h->violations, 'Every answer matches the spec.');
    }

    private function retail(): int
    {
        return (int) $this->h->fake->seriesFor('11.1');
    }

    public function testWithoutAKeyNothingIsAnswered(): void
    {
        self::assertSame(401, $this->h->call('GET', '/series', null, [], [])[0]);
        self::assertSame('missing_token', FakeHarness::at($this->h->call('GET', '/series', null, [], [])[3], 'error.code'));
        self::assertSame('invalid_token', FakeHarness::at($this->h->call('GET', '/series', null, [], ['Authorization' => 'Bearer x'])[3], 'error.code'));
    }

    public function testNumbersArePerSeriesAndGapless(): void
    {
        $c = $this->h->client;
        $numbers = [];

        foreach ([Scenario::Transmitted, Scenario::Refused, Scenario::SeriesBusy, Scenario::Held, Scenario::Transmitted] as $i => $scenario) {
            $id = $c->createDraft(FakeHarness::draft($this->retail(), null, "n-{$i}"))->id;
            $this->h->fake->arm($scenario);

            try {
                $numbers[] = $c->issue($id)->number;
            } catch (TimologiseException $e) {
                $numbers[] = ($e->invoice() ?? [])['number'] ?? null;
            }
        }

        // Refused and busy took nothing; held took one.
        self::assertSame(['ALP-1', null, null, 'ALP-2', 'ALP-3'], $numbers);

        $other = $c->createDraft(FakeHarness::draft((int) $this->h->fake->seriesFor('11.2'), null, 'n-other'));
        self::assertSame('APY-1', $c->issue($other->id)->number);
    }

    public function testADraftIsRepliedByItsReferenceAndAnIssueByItsId(): void
    {
        $c = $this->h->client;
        $first = $c->createDraft(FakeHarness::draft($this->retail()));
        $issued = $c->issue($first->id);
        $again = $c->createDraft(FakeHarness::draft($this->retail()));

        self::assertSame($first->id, $again->id);
        self::assertSame($issued->mark, $again->mark, 'The repeat answers with the document as it is now.');
        self::assertSame($issued->mark, $c->issue($first->id)->mark);
        self::assertCount(1, $this->h->fake->documents());
    }

    public function testAFiscalNumberOrDateSentWithADraftIsIgnored(): void
    {
        [$status, , , $body] = $this->h->call('POST', '/invoices', FakeHarness::draft($this->retail()) + ['number' => 5, 'mark' => '1', 'issue_date' => '2020-01-01']);

        self::assertSame(201, $status);
        self::assertNull(FakeHarness::at($body, 'data.number'));
        self::assertNull(FakeHarness::at($body, 'data.issue_date'));
    }

    public function testALineNamesItsUnitAndCategory(): void
    {
        [$status, , , $body] = $this->h->call('POST', '/invoices', ['series_id' => $this->retail(), 'lines' => [['description' => 'x', 'quantity' => 1, 'unit_price' => '1']]]);

        self::assertSame(422, $status);
        self::assertSame(['lines.0.measurement_unit', 'lines.0.vat_category'], array_keys((array) FakeHarness::at($body, 'problems')));
    }

    public function testAGreekCustomerNeedsAValidAfmAndDefaultsToTheHeadOffice(): void
    {
        self::assertSame(422, $this->h->call('POST', '/customers', ['name' => 'A', 'country' => 'GR', 'vat_number' => '094123456'])[0]);
        self::assertSame(201, $this->h->call('POST', '/customers', ['name' => 'B', 'country' => 'DE', 'vat_number' => '123'])[0], 'Other countries are left to VIES.');
        self::assertSame(0, FakeHarness::at($this->h->call('POST', '/customers', ['name' => 'C', 'country' => 'GR', 'vat_number' => '094014201'])[3], 'data.branch'));
    }

    public function testAHeldDocumentIsCollectedAfterNCalls(): void
    {
        $c = $this->h->client;
        $id = $c->createDraft(FakeHarness::draft($this->retail()))->id;
        $this->h->fake->arm(Scenario::Held, document: $id, collectAfter: 3);

        try {
            $c->issue($id);
            self::fail('Held answers 409.');
        } catch (TimologiseException $e) {
            self::assertTrue(($e->invoice() ?? [])['held_by_provider'] ?? false);
        }

        self::assertTrue($c->collect($id)->heldByProvider);
        self::assertTrue($c->collect($id)->heldByProvider);
        self::assertTrue($c->collect($id)->isTransmitted());
    }

    public function testReleaseTransmitsOnTheNextCollect(): void
    {
        $c = $this->h->client;
        $id = $c->createDraft(FakeHarness::draft($this->retail()))->id;
        $this->h->fake->arm(Scenario::Held, collectAfter: 99);
        $this->h->call('POST', "/invoices/{$id}/issue");
        $this->h->fake->release($id);

        self::assertTrue($c->collect($id)->isTransmitted());
    }

    public function testScenariosAreScopedToADocumentOrASeries(): void
    {
        $c = $this->h->client;
        $a = $c->createDraft(FakeHarness::draft($this->retail(), null, 'a'))->id;
        $b = $c->createDraft(FakeHarness::draft($this->retail(), null, 'b'))->id;
        $this->h->fake->arm(Scenario::Refused, document: $b);
        $this->h->fake->arm(Scenario::SeriesBusy, series: (int) $this->h->fake->seriesFor('11.2'));

        self::assertTrue($c->issue($a)->isTransmitted());
        self::assertSame(409, $this->h->call('POST', "/invoices/{$b}/issue")[0]);

        $other = $c->createDraft(FakeHarness::draft((int) $this->h->fake->seriesFor('11.2'), null, 'c'))->id;
        self::assertSame('series_busy', FakeHarness::at($this->h->call('POST', "/invoices/{$other}/issue")[3], 'error.code'));
    }

    public function testAScenarioArmedForTimesLastsThatLong(): void
    {
        $id = $this->h->client->createDraft(FakeHarness::draft($this->retail()))->id;
        $this->h->fake->arm(Scenario::NoLicence, times: 2);

        self::assertSame(409, $this->h->call('POST', "/invoices/{$id}/issue")[0]);
        self::assertSame(409, $this->h->call('POST', "/invoices/{$id}/issue")[0]);
        self::assertSame(201, $this->h->call('POST', "/invoices/{$id}/issue")[0]);
    }

    public function testTheLicenceBlocksIssuing(): void
    {
        $id = $this->h->client->createDraft(FakeHarness::draft($this->retail()))->id;
        $this->h->fake->setLicence('not_authorised');

        self::assertFalse($this->h->client->licence()->canIssue);
        self::assertSame('not_authorised', FakeHarness::at($this->h->call('POST', "/invoices/{$id}/issue")[3], 'error.code'));

        $this->h->fake->setLicence(null);
        self::assertTrue($this->h->client->issue($id)->isTransmitted());
    }

    public function testAnInvoiceMustNameABuyerWithAVatNumber(): void
    {
        $sales = (int) $this->h->fake->seriesFor('1.1');
        $id = $this->h->client->createDraft(FakeHarness::draft($sales))->id;

        [$status, , , $body] = $this->h->call('POST', "/invoices/{$id}/issue");

        self::assertSame(422, $status);
        self::assertSame(['A 1.1 document must name its counterparty.'], $body['problems'] ?? null);
    }

    public function testAnExemptLineSaysWhyAndOnlyAnExemptLine(): void
    {
        $retail = $this->retail();
        $line = ['description' => 'Βιβλίο', 'quantity' => 1, 'measurement_unit' => 1, 'unit_price' => '10.00', 'vat_category' => 7];
        $zero = ['lines' => [$line]] + FakeHarness::draft($retail, null, 'zero');
        $id = $this->h->client->createDraft($zero)->id;

        self::assertSame(['Line 1 carries no VAT and must say why (vat_exemption_category).'], FakeHarness::at($this->h->call('POST', "/invoices/{$id}/issue")[3], 'problems'));

        $claimed = ['lines' => [['vat_category' => 1, 'vat_exemption_category' => 1] + $line]] + FakeHarness::draft($retail, null, 'claimed');
        $other = $this->h->client->createDraft($claimed)->id;

        self::assertSame(422, $this->h->call('POST', "/invoices/{$other}/issue")[0]);

        $this->h->client->updateDraft($id, ['lines' => [['vat_exemption_category' => 14] + $line]] + $zero);
        self::assertTrue($this->h->client->issue($id)->isTransmitted());
    }

    public function testACreditNoteIsA51DraftOfTheWholeDocument(): void
    {
        $c = $this->h->client;
        $original = $c->createDraft(FakeHarness::draft($this->retail()))->id;
        $c->issue($original);

        $note = $c->credit($original, 'refund-1');

        self::assertSame('5.1', $note->invoiceType, 'The instance credits a retail receipt with a 5.1 too.');
        self::assertSame($original, $note->correlatedInvoiceId);
        self::assertSame('draft', $note->state);
        self::assertSame($c->getInvoice($original)->totalValue, $note->totalValue);
        self::assertSame($note->id, $c->credit($original, 'refund-1')->id);
    }

    public function testSeriesFollowTheTim31Rules(): void
    {
        $c = $this->h->client;
        $series = $c->createSeries('1.1', 'B', null, 120);
        self::assertSame(120, $series->raw['next_number']);

        $moved = $c->updateSeries($series->id, ['starts_at' => 500]);
        self::assertSame(500, $moved->raw['next_number'], 'Before the first number, the start moves the counter.');

        $customer = $c->upsertCustomer(['name' => 'B', 'country' => 'GR', 'vat_number' => '090000045', 'branch' => 0]);
        $id = $c->createDraft(FakeHarness::draft($series->id, $customer->id))->id;
        self::assertSame('B-500', $c->issue($id)->number);

        foreach ([['code' => 'C'], ['starts_at' => 1]] as $change) {
            try {
                $c->updateSeries($series->id, $change);
                self::fail('Locked once documents carry it.');
            } catch (TimologiseException $e) {
                self::assertTrue($e->is(ErrorCode::ValidationFailed));
            }
        }

        self::assertSame('Renamed', $c->updateSeries($series->id, ['description' => 'Renamed'])->description);
        self::assertTrue($c->archiveSeries($series->id)->archived);
        self::assertNotContains($series->id, array_map(static fn ($s) => $s->id, $c->listSeries()));
        self::assertContains($series->id, array_map(static fn ($s) => $s->id, $c->listSeries(true)));
        self::assertFalse($c->restoreSeries($series->id)->archived);
    }

    public function testACodeIsUniquePerType(): void
    {
        $c = $this->h->client;
        $c->createSeries('2.1', 'A');

        $this->expectException(TimologiseException::class);
        $c->createSeries('1.1', 'A');
    }

    public function testSeriesWritesAreForOwners(): void
    {
        $member = new FakeHarness($this->h->fake, FakeApi::MEMBER_TOKEN);

        self::assertNotSame([], $member->client->listSeries());

        try {
            $member->client->createSeries('1.1', 'M');
            self::fail('A member cannot write series.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->is(ErrorCode::Forbidden));
        }

        self::assertSame([], $member->violations);
    }

    public function testCustomersAreUpsertedByVatNumberAndLookedUp(): void
    {
        $c = $this->h->client;
        $first = $c->upsertCustomer(['name' => 'A', 'country' => 'GR', 'vat_number' => '090000045', 'branch' => 0]);

        self::assertSame($first->id, $c->upsertCustomer(['name' => 'A again', 'country' => 'GR', 'vat_number' => '090000045', 'branch' => 0])->id);
        self::assertFalse($c->lookupCustomer('094014201')->found);

        $this->h->fake->addRegistryEntry('094014201', ['name' => 'ΕΤΑΙΡΕΙΑ ΑΕ', 'address_city' => 'ΑΘΗΝΑ']);
        $lookup = $c->lookupCustomer('EL094014201');
        self::assertTrue($lookup->found);
        self::assertSame('ΕΤΑΙΡΕΙΑ ΑΕ', $lookup->entity['name'] ?? null);

        try {
            $c->lookupCustomer('123456789');
            self::fail('A bad check digit is refused.');
        } catch (TimologiseException $e) {
            self::assertTrue($e->is(ErrorCode::InvalidVatNumber));
        }
    }

    public function testUnreachableIsANetworkErrorThroughPsr18(): void
    {
        $factory = new Psr17Factory();
        $fake = new FakeApi();
        $fake->arm(Scenario::Unreachable, anyCall: true);

        $this->expectException(NetworkExceptionInterface::class);
        $fake->psr18($factory, $factory)->sendRequest(new Request('GET', 'https://x/api/v1/licence', ['Authorization' => 'Bearer ' . FakeApi::TOKEN]));
    }

    public function testAHeaderArmsAScenarioForThatIssue(): void
    {
        $id = $this->h->client->createDraft(FakeHarness::draft($this->retail()))->id;

        $answer = $this->h->call('POST', "/invoices/{$id}/issue", null, [], ['Authorization' => 'Bearer ' . FakeApi::TOKEN, 'X-Fake-Scenario' => 'held; collect_after=2']);

        self::assertTrue(FakeHarness::at($answer[3], 'invoice.held_by_provider'));
        self::assertTrue($this->h->client->collect($id)->heldByProvider);
        self::assertTrue($this->h->client->collect($id)->isTransmitted());
    }

    public function testTheControlEndpointsDriveTheFake(): void
    {
        $f = $this->h->fake;
        $id = $this->h->client->createDraft(FakeHarness::draft($this->retail()))->id;

        self::assertSame(200, $f->handle('POST', '/_fake/scenario', [], [], '{"scenario":"transmission_failed"}')[0]);
        self::assertSame(422, $f->handle('POST', '/_fake/scenario', [], [], '{"scenario":"nonsense"}')[0]);
        self::assertSame('transmission_failed', FakeHarness::at($this->h->call('POST', "/invoices/{$id}/issue")[3], 'invoice.state'));

        $next = $this->h->client->createDraft(FakeHarness::draft($this->retail(), null, 'next'))->id;
        $f->handle('POST', '/_fake/fail-next', [], [], '{"code":"series_busy","status":409,"retry_after":3}');
        $answer = $this->h->call('POST', "/invoices/{$next}/issue");
        self::assertSame(['409', '3'], [(string) $answer[0], $answer[1]['Retry-After'] ?? null]);

        $state = json_decode($f->handle('GET', '/_fake/state')[2], true);
        self::assertIsArray($state);
        self::assertCount(2, (array) ($state['documents'] ?? []));

        $f->handle('POST', '/_fake/reset', [], [], '{"series":[{"id":7,"code":"X","invoice_type":"11.1"}]}');
        self::assertSame([], $f->documents());
        self::assertSame(7, $f->seriesFor('11.1'));
        self::assertSame(404, $f->handle('GET', '/_fake/nothing')[0]);
    }

    public function testTheCallsAreLogged(): void
    {
        $id = $this->h->client->createDraft(FakeHarness::draft($this->retail()))->id;
        $this->h->client->issue($id);

        self::assertSame(['POST /invoices', "POST /invoices/{$id}/issue"], $this->h->fake->callLog());
    }

    public function testAJsonFileKeepsTheStateAcrossInstances(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'fake');

        try {
            $one = new FakeHarness(FakeApi::inFile($file));
            $id = $one->client->createDraft(FakeHarness::draft((int) $one->fake->seriesFor('11.1')))->id;

            $two = new FakeHarness(FakeApi::inFile($file));
            self::assertTrue($two->client->issue($id)->isTransmitted());
            self::assertSame([], [...$one->violations, ...$two->violations]);
        } finally {
            @unlink($file);
        }
    }
}
