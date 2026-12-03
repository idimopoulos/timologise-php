<?php

declare(strict_types=1);

namespace TimologiseOnline\Model;

/**
 * A document's public address and its PDF's (`POST /invoices/{id}/link`).
 */
final readonly class DocumentLink
{
    public const FIELDS = ['url', 'pdf_url'];

    public function __construct(
        public ?string $url,
        public string $pdfUrl,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            Fields::nullableString($data, 'url'),
            Fields::string($data, 'pdf_url', 'document link'),
        );
    }
}
