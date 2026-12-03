<?php

declare(strict_types=1);

namespace TimologiseOnline\Model;

/**
 * What the registry holds for a VAT number (`GET /customers/lookup`).
 *
 * Not found is an answer, not an error: the registry was asked and said so.
 * A registry that could not answer is `registry_unavailable`, raised. Nothing
 * is saved: storing the counterparty is a separate upsertCustomer().
 */
final readonly class VatLookup
{
    public const FIELDS = ['found', 'entity', 'reason'];

    /**
     * @param array<string, mixed>|null $entity
     */
    public function __construct(
        public bool $found,
        public ?array $entity,
        public ?string $reason,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $entity = $data['entity'] ?? null;

        /** @var array<string, mixed>|null $entity */
        $entity = is_array($entity) ? $entity : null;

        return new self(Fields::bool($data, 'found') && $entity !== null, $entity, Fields::nullableString($data, 'reason'));
    }
}
