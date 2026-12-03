<?php

declare(strict_types=1);

namespace TimologiseOnline\Model;

/**
 * A numbering series (`SeriesResource`).
 *
 * A host never names a document type to the API: it names a series, and the
 * series decides. So the series map in a host's settings is built from these.
 */
final readonly class Series
{
    public const FIELDS = ['id', 'code', 'description', 'invoice_type', 'invoice_type_label_en', 'archived', 'next_number'];

    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public int $id,
        public string $code,
        public ?string $description,
        public string $invoiceType,
        public ?string $label,
        public bool $archived,
        public ?string $nextNumber,
        public array $raw,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            Fields::int($data, 'id', 'series'),
            Fields::string($data, 'code', 'series'),
            Fields::nullableString($data, 'description'),
            Fields::string($data, 'invoice_type', 'series'),
            Fields::nullableString($data, 'invoice_type_label_en'),
            Fields::bool($data, 'archived'),
            Fields::nullableString($data, 'next_number'),
            $data,
        );
    }
}
