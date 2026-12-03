<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Issue;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TimologiseOnline\Issue\ExternalReference;

final class ExternalReferenceTest extends TestCase
{
    /**
     * The WordPress plugin's references, unchanged, so its drafts stay its own.
     */
    public function testTheShopsReferencesNameTheSiteAndTheObject(): void
    {
        $refs = ExternalReference::forSite('wc', 'https://shop.example/');

        self::assertSame('wc:shop.example:order-123', $refs->order(123));
        self::assertSame('wc:shop.example:refund-9', $refs->refund(9));
        self::assertSame('wc:shop.example:subscription-4', $refs->of('subscription', 4));
    }

    public function testABareHostIsAcceptedToo(): void
    {
        self::assertSame('drupal:cosmos.gnest.org:order-1', ExternalReference::forSite('drupal', 'cosmos.gnest.org')->order(1));
    }

    public function testTwoSitesNeverShareAReference(): void
    {
        self::assertNotSame(
            ExternalReference::forSite('wc', 'https://a.example')->order(123),
            ExternalReference::forSite('wc', 'https://b.example')->order(123),
        );
    }

    public function testAMovedSiteKeepsItsOldPrefix(): void
    {
        self::assertSame('wc:old.example:order-1', (new ExternalReference('wc:old.example:'))->order(1));
    }

    public function testTheInstancesLimitIsKept(): void
    {
        $refs = new ExternalReference(str_repeat('x', 200));

        self::assertSame(96, strlen($refs->prefix));
        self::assertLessThanOrEqual(ExternalReference::MAX_LENGTH, strlen($refs->refund(PHP_INT_MAX)));

        $this->expectException(InvalidArgumentException::class);
        $refs->of(str_repeat('k', 40), 1);
    }
}
