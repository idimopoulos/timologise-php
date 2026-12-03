<?php

declare(strict_types=1);

namespace TimologiseOnline\Model;

/**
 * A document as the instance describes it (`InvoiceResource`).
 *
 * Only what the issuing protocol reads is typed; everything else is in raw().
 * The number and the ΜΑΡΚ only ever come from here: this library never sends
 * either.
 */
final readonly class Invoice
{
    public const STATE_DRAFT = 'draft';
    public const STATE_ISSUING = 'issuing';
    public const STATE_TRANSMITTED = 'transmitted';
    public const STATE_TRANSMISSION_FAILED = 'transmission_failed';
    public const STATE_AWAITING_PAYMENT = 'awaiting_payment';
    public const STATE_CANCELLED = 'cancelled';

    /** The InvoiceResource fields read here; the contract test holds them to the spec. */
    public const FIELDS = [
        'id', 'state', 'number', 'mark', 'invoice_type', 'external_reference', 'held_by_provider',
        'correctable', 'transmission_failure', 'correlated_invoice_id', 'total_value', 'share_url',
    ];

    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public int $id,
        public string $state,
        public ?string $number,
        public ?string $mark,
        public ?string $invoiceType,
        public ?string $externalReference,
        public bool $heldByProvider,
        public bool $correctable,
        public ?string $transmissionFailure,
        public ?int $correlatedInvoiceId,
        public ?string $totalValue,
        public ?string $shareUrl,
        public array $raw,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            Fields::int($data, 'id', 'document'),
            Fields::string($data, 'state', 'document'),
            Fields::nullableString($data, 'number'),
            Fields::nullableString($data, 'mark'),
            Fields::nullableString($data, 'invoice_type'),
            Fields::nullableString($data, 'external_reference'),
            Fields::bool($data, 'held_by_provider'),
            Fields::bool($data, 'correctable'),
            Fields::nullableString($data, 'transmission_failure'),
            Fields::nullableInt($data, 'correlated_invoice_id'),
            Fields::nullableString($data, 'total_value'),
            Fields::nullableString($data, 'share_url'),
            $data,
        );
    }

    /**
     * Accepted by AADE: transmitted and carrying a ΜΑΡΚ.
     */
    public function isTransmitted(): bool
    {
        return $this->state === self::STATE_TRANSMITTED && $this->mark !== null;
    }
}
