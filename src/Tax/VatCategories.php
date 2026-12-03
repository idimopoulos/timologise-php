<?php

declare(strict_types=1);

namespace TimologiseOnline\Tax;

/**
 * The myDATA VAT categories a line can carry, and the percentage each means.
 *
 * Only the pure mapping. Which category a host's own tax rate maps to is the
 * host's setting; the full VAT table (exemption reasons per category and
 * document type) is a separate piece of work (COSMOS-1828), and the instance
 * publishes it in GET /document-rules.
 */
final class VatCategories
{
    /**
     * A line that carries no VAT. A statement rather than an absence: an
     * intra-community supply is exempt, and saying so is what the document is
     * for. It needs an exemption reason on the line.
     */
    public const NO_VAT = 7;

    /** Entries without VAT (payroll, depreciation): not a category for a sale. */
    public const WITHOUT_VAT = 8;

    /**
     * Category => a label: the percentage is how a merchant recognises it, the
     * number is what AADE reads.
     *
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [
            1 => '24%',
            2 => '13%',
            3 => '6%',
            4 => '17%',
            5 => '9%',
            6 => '4%',
            9 => '3% (art. 31 Law 5057/2023)',
            10 => '4% (art. 31 Law 5057/2023)',
            self::NO_VAT => '0% — no VAT',
            self::WITHOUT_VAT => 'Entries without VAT (e.g. payroll, depreciation)',
        ];
    }

    /**
     * The percentage a category charges, or null for a category nobody knows.
     */
    public static function rateOf(int $category): ?float
    {
        return match ($category) {
            1 => 24.0,
            2 => 13.0,
            3 => 6.0,
            4 => 17.0,
            5 => 9.0,
            6, 10 => 4.0,
            9 => 3.0,
            self::NO_VAT, self::WITHOUT_VAT => 0.0,
            default => null,
        };
    }

    /**
     * The category a percentage most likely means, for preselecting a mapping
     * the merchant then confirms — never for deciding one silently: a wrong
     * guess is a wrong VAT return on a document that can only be credited.
     *
     * @param float $percentage 24 for 24%.
     */
    public static function forPercentage(float $percentage): ?int
    {
        // Pairs rather than a map: array keys cannot be floats, and rounding
        // to an integer key would make 3% and 4% collide with the reduced
        // categories that share their whole number.
        $known = [
            [24.0, 1],
            [13.0, 2],
            [6.0, 3],
            [17.0, 4],
            [9.0, 5],
            [4.0, 6],
            [3.0, 9],
            [0.0, self::NO_VAT],
        ];

        foreach ($known as [$rate, $category]) {
            if (abs($percentage - $rate) < 0.01) {
                return $category;
            }
        }

        return null;
    }
}
