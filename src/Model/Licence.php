<?php

declare(strict_types=1);

namespace TimologiseOnline\Model;

/**
 * Whether a document composed now would be transmitted (`GET /licence`).
 *
 * Consulted before composing, rather than discovered as `no_licence` after a
 * draft exists. The allowance, the month and the plans on sale are in raw().
 */
final readonly class Licence
{
    public const FIELDS = ['can_issue', 'blocked_by', 'licence'];

    /** The values `blocked_by` takes. */
    public const BLOCKED_BY_MONTHLY_CAP = 'monthly_cap';
    public const BLOCKED_BY_EXPIRED = 'expired';
    public const BLOCKED_BY_EXHAUSTED = 'exhausted';
    public const BLOCKED_BY_NO_LICENCE = 'no_licence';
    public const BLOCKED_BY_NOT_AUTHORISED = 'not_authorised';

    /**
     * @param array<string, mixed>|null $licence
     * @param array<string, mixed>      $raw
     */
    public function __construct(
        public bool $canIssue,
        public ?string $blockedBy,
        public ?array $licence,
        public array $raw,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $licence = $data['licence'] ?? null;

        /** @var array<string, mixed>|null $licence */
        $licence = is_array($licence) ? $licence : null;

        return new self(
            Fields::bool($data, 'can_issue'),
            Fields::nullableString($data, 'blocked_by'),
            $licence,
            $data,
        );
    }
}
