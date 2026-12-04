<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Document;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TimologiseOnline\Document\DocumentType;
use TimologiseOnline\Document\DocumentTypeResolver;
use TimologiseOnline\Document\EuVatTerritory;

/**
 * Which document a sale requires: the one decision that cannot be corrected
 * afterwards, so the rule is tested as a table.
 */
final class DocumentTypeResolverTest extends TestCase
{
    private DocumentTypeResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new DocumentTypeResolver();
    }

    /**
     * @return array<string, array{0: string|null, 1: string, 2: bool, 3: string}>
     */
    public static function table(): array
    {
        return [
            'Greek business, goods' => ['094123456', 'GR', true, DocumentType::SALES_INVOICE],
            'Greek business, services' => ['094123456', 'GR', false, DocumentType::SERVICE_INVOICE],
            'EU business, goods' => ['DE123456789', 'DE', true, DocumentType::SALES_INTRA_COMMUNITY],
            'EU business, services' => ['DE123456789', 'DE', false, DocumentType::SERVICE_INTRA_COMMUNITY],
            'third country business, goods' => ['CHE123', 'CH', true, DocumentType::SALES_THIRD_COUNTRY],
            'third country business, services' => ['CHE123', 'CH', false, DocumentType::SERVICE_THIRD_COUNTRY],
            'consumer at home, goods' => [null, 'GR', true, DocumentType::RETAIL_RECEIPT],
            'consumer at home, services' => [null, 'GR', false, DocumentType::RETAIL_SERVICE_RECEIPT],
            'consumer in the EU, goods' => [null, 'DE', true, DocumentType::RETAIL_RECEIPT],
            'consumer abroad, services' => [null, 'US', false, DocumentType::RETAIL_SERVICE_RECEIPT],
        ];
    }

    #[DataProvider('table')]
    public function testTheTableResolvesAsPlanned(?string $vat, string $country, bool $goods, string $expected): void
    {
        self::assertSame($expected, $this->resolver->resolve($vat, $country, $goods));
    }

    public function testAnEmptyVatNumberIsRetail(): void
    {
        foreach ([null, '', '   '] as $given) {
            self::assertSame(DocumentType::RETAIL_RECEIPT, $this->resolver->resolve($given, 'GR', true));
        }
    }

    public function testNoCountryMeansGreece(): void
    {
        self::assertSame(DocumentType::SALES_INVOICE, $this->resolver->resolve('094123456', '', true));
    }

    public function testAMixedSaleTakesTheGoodsFamilyType(): void
    {
        self::assertSame(DocumentType::SALES_INVOICE, $this->resolver->resolve('094123456', 'GR', true));
        self::assertSame(DocumentType::SALES_INTRA_COMMUNITY, $this->resolver->resolve('DE1', 'DE', true));
    }

    public function testTheCountryComparisonIsNotCaseSensitive(): void
    {
        self::assertSame(DocumentType::SALES_INVOICE, $this->resolver->resolve('094123456', 'gr', true));
        self::assertSame(DocumentType::SALES_INTRA_COMMUNITY, $this->resolver->resolve('DE1', 'de', true));
    }

    public function testGreeceAnswersToItsVatPrefixToo(): void
    {
        self::assertSame(DocumentType::SALES_INVOICE, $this->resolver->resolve('094123456', 'EL', true));
        self::assertTrue(EuVatTerritory::isDomestic('el'));
    }

    public function testTheIsleOfManIsAThirdCountry(): void
    {
        self::assertSame(DocumentType::SALES_THIRD_COUNTRY, $this->resolver->resolve('GB123', 'IM', true));
    }

    public function testMonacoIsAThirdCountryAsTheInstanceSays(): void
    {
        self::assertSame(DocumentType::SALES_THIRD_COUNTRY, $this->resolver->resolve('FR123', 'MC', true));
    }

    public function testTheMemberStatesAreTheInstances(): void
    {
        $api = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU',
            'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

        foreach ($api as $country) {
            self::assertTrue(EuVatTerritory::contains($country), $country);
        }

        foreach (['MC', 'GB', 'IM', 'CH', 'NO', 'AD', 'SM', 'VA'] as $outside) {
            self::assertFalse(EuVatTerritory::contains($outside), $outside);
        }
    }

    public function testTheMemberListIsCurrent(): void
    {
        self::assertSame(DocumentType::SALES_THIRD_COUNTRY, $this->resolver->resolve('GB123', 'GB', true), 'The United Kingdom is a third country.');
        self::assertSame(DocumentType::SALES_INTRA_COMMUNITY, $this->resolver->resolve('HR123', 'HR', true), 'Croatia is a member state.');
    }

    public function testEveryResolvableTypeIsOfferedForMapping(): void
    {
        $offered = array_keys(DocumentType::all());

        foreach (self::table() as $case) {
            self::assertContains($case[3], $offered);
        }

        self::assertContains(DocumentType::CREDIT_NOTE, $offered);
        self::assertContains(DocumentType::RETAIL_CREDIT_NOTE, $offered);
    }

    /**
     * @return array<string, array{0: string|null, 1: string, 2: bool, 3: bool|null, 4: string}>
     */
    public static function requested(): array
    {
        return [
            'null keeps the VAT number deciding: none' => [null, 'US', false, null, DocumentType::RETAIL_SERVICE_RECEIPT],
            'null keeps the VAT number deciding: given' => ['094123456', 'GR', true, null, DocumentType::SALES_INVOICE],
            'invoice outside the EU, no VAT number, services' => [null, 'US', false, true, DocumentType::SERVICE_THIRD_COUNTRY],
            'invoice outside the EU, no VAT number, goods' => [null, 'CH', true, true, DocumentType::SALES_THIRD_COUNTRY],
            'invoice outside the EU, blank VAT number' => ['  ', 'GB', false, true, DocumentType::SERVICE_THIRD_COUNTRY],
            'invoice in Greece, no VAT number: the host validates' => [null, 'GR', false, true, DocumentType::SERVICE_INVOICE],
            'invoice with no country is Greek' => [null, '', true, true, DocumentType::SALES_INVOICE],
            'invoice in the EU, no VAT number: the host validates' => [null, 'DE', true, true, DocumentType::SALES_INTRA_COMMUNITY],
            'invoice with a VAT number' => ['DE123456789', 'DE', false, true, DocumentType::SERVICE_INTRA_COMMUNITY],
            'receipt although a VAT number was given, services' => ['094123456', 'GR', false, false, DocumentType::RETAIL_SERVICE_RECEIPT],
            'receipt although a VAT number was given, goods' => ['CHE123', 'CH', true, false, DocumentType::RETAIL_RECEIPT],
        ];
    }

    #[DataProvider('requested')]
    public function testTheBuyerCanSayWhetherTheyWantAnInvoice(?string $vat, string $country, bool $goods, ?bool $invoiceRequested, string $expected): void
    {
        self::assertSame($expected, $this->resolver->resolve($vat, $country, $goods, $invoiceRequested));
    }

    public function testACreditNoteMatchesTheDocumentItAnswers(): void
    {
        self::assertSame(DocumentType::CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::SALES_THIRD_COUNTRY));
        self::assertSame(DocumentType::CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::SERVICE_THIRD_COUNTRY));
        self::assertSame(DocumentType::CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::SALES_INVOICE));
        self::assertSame(DocumentType::CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::SERVICE_INTRA_COMMUNITY));
        self::assertSame(DocumentType::RETAIL_CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::RETAIL_RECEIPT));
        self::assertSame(DocumentType::RETAIL_CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::RETAIL_SERVICE_RECEIPT));
    }

    public function testOnlyRetailDocumentsNameNobody(): void
    {
        self::assertFalse(DocumentType::hasCounterparty(DocumentType::RETAIL_RECEIPT));
        self::assertFalse(DocumentType::hasCounterparty(DocumentType::RETAIL_CREDIT_NOTE));
        self::assertTrue(DocumentType::hasCounterparty(DocumentType::SALES_INVOICE));
        self::assertTrue(DocumentType::hasCounterparty(DocumentType::CREDIT_NOTE));
    }
}
