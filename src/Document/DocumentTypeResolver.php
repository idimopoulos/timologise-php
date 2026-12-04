<?php

declare(strict_types=1);

namespace TimologiseOnline\Document;

/**
 * Decides which myDATA document a sale requires.
 *
 * Three facts decide it, and a host reads them off its own order:
 *
 * - whether the buyer wants an invoice (to a company or an institution) or a
 *   receipt: by default, whether they gave a VAT number (ΑΦΜ) decides, and a
 *   host that asks the buyer passes the answer as $invoiceRequested;
 * - where the buyer is billed (never where it ships: VAT follows who is
 *   billed), against the EU VAT territory;
 * - whether anything sold is goods rather than services.
 *
 * One document per sale. AADE lets a sales type carry service lines and only
 * the service types are restrictive, so a mixed sale takes the goods-family
 * type because that is the one that admits both.
 */
final class DocumentTypeResolver
{
    /**
     * @param string|null $vatNumber        The buyer's VAT number, or null when they gave none.
     * @param string      $countryCode      Where the buyer is billed (ISO 3166-1 alpha-2; empty means Greece).
     * @param bool        $containsGoods    Whether anything sold is goods.
     * @param bool|null   $invoiceRequested Whether the buyer asked for an invoice to a company or
     *     institution. Null: the VAT number decides (an invoice when one was given). True: the
     *     invoice type for the country, with or without a VAT number. Outside Greece and the EU
     *     (1.3/2.3) a name and a country are enough (TIM-122); in Greece or the EU the API refuses
     *     to issue one without a VAT number, so the host must require it at checkout. False: a
     *     retail receipt, even if a VAT number was given.
     *
     * @return string A myDATA document type (DocumentType constant).
     */
    public function resolve(?string $vatNumber, string $countryCode, bool $containsGoods, ?bool $invoiceRequested = null): string
    {
        $invoiceRequested ??= $vatNumber !== null && trim($vatNumber) !== '';

        // A retail sale, wherever the buyer is. Retail documents identify no
        // counterparty, which is what the type means: a placeholder number
        // would be refused, and would put a consumer's identity in AADE's
        // records for no benefit.
        if (!$invoiceRequested) {
            return $containsGoods ? DocumentType::RETAIL_RECEIPT : DocumentType::RETAIL_SERVICE_RECEIPT;
        }

        $countryCode = trim($countryCode) === '' ? 'GR' : $countryCode;

        if (EuVatTerritory::isDomestic($countryCode)) {
            return $containsGoods ? DocumentType::SALES_INVOICE : DocumentType::SERVICE_INVOICE;
        }

        if (EuVatTerritory::contains($countryCode)) {
            return $containsGoods ? DocumentType::SALES_INTRA_COMMUNITY : DocumentType::SERVICE_INTRA_COMMUNITY;
        }

        return $containsGoods ? DocumentType::SALES_THIRD_COUNTRY : DocumentType::SERVICE_THIRD_COUNTRY;
    }
}
