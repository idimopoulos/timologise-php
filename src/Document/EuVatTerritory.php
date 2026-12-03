<?php

declare(strict_types=1);

namespace TimologiseOnline\Document;

/**
 * The EU VAT territory.
 *
 * Deliberately not a shop system's own EU country list, which exists for tax
 * zones and shipping and answers a different question: the Isle of Man uses
 * GB VAT and is a third country since Brexit. Getting it wrong misreports an
 * intra-community supply.
 *
 * The same list as the instance's (GET /document-rules, `eu_member_states`):
 * a client deciding differently would issue documents the instance refuses.
 */
final class EuVatTerritory
{
    /** The 27 member states by ISO 3166-1 alpha-2 code. */
    public const MEMBER_STATES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    /**
     * Whether the country is in the EU VAT territory. Greece answers to both
     * GR (ISO) and EL (its VAT prefix).
     */
    public static function contains(string $countryCode): bool
    {
        return in_array(self::normalise($countryCode), self::MEMBER_STATES, true);
    }

    /**
     * Whether the country is Greece, where a sale is domestic.
     */
    public static function isDomestic(string $countryCode): bool
    {
        return self::normalise($countryCode) === 'GR';
    }

    private static function normalise(string $countryCode): string
    {
        $code = strtoupper(trim($countryCode));

        return $code === 'EL' ? 'GR' : $code;
    }
}
