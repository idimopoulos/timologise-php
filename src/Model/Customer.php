<?php

declare(strict_types=1);

namespace TimologiseOnline\Model;

/**
 * A counterparty (`CustomerResource`).
 */
final readonly class Customer
{
    public const FIELDS = ['id', 'name', 'vat_number', 'country', 'locked'];

    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $vatNumber,
        public ?string $country,
        public bool $locked,
        public array $raw,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            Fields::int($data, 'id', 'customer'),
            Fields::string($data, 'name', 'customer'),
            Fields::nullableString($data, 'vat_number'),
            Fields::nullableString($data, 'country'),
            Fields::bool($data, 'locked'),
            $data,
        );
    }
}
