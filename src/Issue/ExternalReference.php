<?php

declare(strict_types=1);

namespace TimologiseOnline\Issue;

use InvalidArgumentException;

/**
 * The name a document is known by to the instance.
 *
 * The instance treats a reference as the identity of what it creates: a
 * create repeated with the same one answers with the first document instead
 * of making a second. That closes the one gap the two-stage flow leaves open —
 * a draft whose create answer was lost, so its id never reached the host and
 * the next attempt drafted again.
 *
 * Unique per business, and a business can have more than one shop, so the
 * reference names the platform and the site as well as the object: two shops
 * both have an order 123. The WordPress plugin's references are
 * "wc:<host>:order-<id>" and "wc:<host>:refund-<id>"; forSite('wc', ...)
 * produces exactly those.
 */
final readonly class ExternalReference
{
    /** What the instance accepts. */
    public const MAX_LENGTH = 128;

    /** Room left for the suffix: the longest one in use is about 30 characters. */
    private const MAX_PREFIX = 96;

    public string $prefix;

    /**
     * @param string $prefix Everything before the object, e.g. "wc:shop.example:". Cut to 96 characters.
     */
    public function __construct(string $prefix)
    {
        $this->prefix = substr($prefix, 0, self::MAX_PREFIX);
    }

    /**
     * The references for one site.
     *
     * A site that changes its address keeps issuing under the old prefix by
     * constructing this with it, so the references it already used stay its own.
     *
     * @param string $platform A short name for the host system: "wc", "drupal".
     * @param string $site     The site's URL or bare host name.
     */
    public static function forSite(string $platform, string $site): self
    {
        $host = parse_url($site, PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : trim($site, '/');

        return new self($platform . ':' . $host . ':');
    }

    /**
     * The reference for an order's own document.
     */
    public function order(int|string $id): string
    {
        return $this->of('order', $id);
    }

    /**
     * The reference for the credit note answering one refund.
     */
    public function refund(int|string $id): string
    {
        return $this->of('refund', $id);
    }

    /**
     * The reference for any other kind of object.
     */
    public function of(string $kind, int|string $id): string
    {
        $reference = $this->prefix . $kind . '-' . $id;

        if (strlen($reference) > self::MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf('An external reference is at most %d characters.', self::MAX_LENGTH));
        }

        return $reference;
    }
}
