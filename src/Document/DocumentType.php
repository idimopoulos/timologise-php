<?php

declare(strict_types=1);

namespace TimologiseOnline\Document;

/**
 * The myDATA document types a shop issues, named.
 *
 * Named rather than written as literals, because a document type is the one
 * decision that cannot be corrected afterwards: a transmitted document is
 * immutable at AADE, and issuing under the wrong type can only be credited.
 */
final class DocumentType
{
    public const SALES_INVOICE = '1.1';
    public const SALES_INTRA_COMMUNITY = '1.2';
    public const SALES_THIRD_COUNTRY = '1.3';

    public const SERVICE_INVOICE = '2.1';
    public const SERVICE_INTRA_COMMUNITY = '2.2';
    public const SERVICE_THIRD_COUNTRY = '2.3';

    public const RETAIL_RECEIPT = '11.1';
    public const RETAIL_SERVICE_RECEIPT = '11.2';

    public const CREDIT_NOTE = '5.1';
    public const RETAIL_CREDIT_NOTE = '11.4';

    /**
     * Every type DocumentTypeResolver and creditNoteFor() can produce, with a
     * plain English description for a settings screen to map to a series.
     *
     * @return array<string, string> Type => description.
     */
    public static function all(): array
    {
        return [
            self::SALES_INVOICE => 'Sales invoice, to a Greek business',
            self::SERVICE_INVOICE => 'Service invoice, to a Greek business',
            self::SALES_INTRA_COMMUNITY => 'Sales invoice, intra-community supply',
            self::SERVICE_INTRA_COMMUNITY => 'Service invoice, intra-community services',
            self::SALES_THIRD_COUNTRY => 'Sales invoice, third country',
            self::SERVICE_THIRD_COUNTRY => 'Service invoice, third country',
            self::RETAIL_RECEIPT => 'Retail receipt, goods',
            self::RETAIL_SERVICE_RECEIPT => 'Retail receipt, services',
            self::CREDIT_NOTE => 'Credit note against an invoice',
            self::RETAIL_CREDIT_NOTE => 'Credit note against a retail receipt',
        ];
    }

    /**
     * Whether a document of this type names its buyer.
     *
     * Retail documents identify nobody, and the instance refuses one that
     * does; every other type must name its buyer or it is refused instead.
     */
    public static function hasCounterparty(string $type): bool
    {
        return !str_starts_with($type, '11.');
    }

    /**
     * The credit note that answers a document: a retail receipt is credited by
     * a retail credit note, everything else by an ordinary one.
     */
    public static function creditNoteFor(string $type): string
    {
        return str_starts_with($type, '11.') ? self::RETAIL_CREDIT_NOTE : self::CREDIT_NOTE;
    }
}
