<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Tax;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TimologiseOnline\Tax\VatCategories;
use TimologiseOnline\Tests\Contract\OpenApi;

/**
 * The suggestion is only ever a suggestion: it preselects what the merchant
 * then confirms.
 */
final class VatCategoriesTest extends TestCase
{
    /**
     * @return array<string, array{0: float, 1: int}>
     */
    public static function rates(): array
    {
        return [
            'standard 24%' => [24.0, 1],
            'reduced 13%' => [13.0, 2],
            'super-reduced 6%' => [6.0, 3],
            'island 17%' => [17.0, 4],
            'island 9%' => [9.0, 5],
            'island 4%' => [4.0, 6],
            'zero' => [0.0, VatCategories::NO_VAT],
        ];
    }

    #[DataProvider('rates')]
    public function testPercentagesSuggestTheirCategory(float $percentage, int $expected): void
    {
        self::assertSame($expected, VatCategories::forPercentage($percentage));
        self::assertSame($percentage, VatCategories::rateOf($expected));
    }

    public function testARateGreeceDoesNotLevySuggestsNothing(): void
    {
        self::assertNull(VatCategories::forPercentage(21.0));
        self::assertNull(VatCategories::forPercentage(7.5));
    }

    public function testCloseRatesAreNotConfused(): void
    {
        self::assertSame(6, VatCategories::forPercentage(4.0));
        self::assertSame(9, VatCategories::forPercentage(3.0));
        self::assertSame(24, (int) VatCategories::rateOf(1));
    }

    public function testEverySuggestionIsOffered(): void
    {
        $offered = array_keys(VatCategories::all());

        foreach (self::rates() as $case) {
            self::assertContains($case[1], $offered);
        }
    }

    public function testEveryOfferedCategoryHasARate(): void
    {
        foreach (array_keys(VatCategories::all()) as $category) {
            self::assertNotNull(VatCategories::rateOf($category));
        }

        self::assertNull(VatCategories::rateOf(99));
    }

    public function testTheCategoriesAreTheApis(): void
    {
        $spec = new OpenApi(__DIR__ . '/../../fixtures/openapi.json');
        $enum = $spec->resolve(['$ref' => '#/components/schemas/VatCategory'])['enum'] ?? null;

        self::assertIsArray($enum);
        self::assertEqualsCanonicalizing($enum, array_keys(VatCategories::all()));
    }
}
