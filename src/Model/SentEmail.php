<?php

declare(strict_types=1);

namespace TimologiseOnline\Model;

/**
 * What was sent to the customer (`POST /invoices/{id}/send`).
 */
final readonly class SentEmail
{
    public const FIELDS = ['sent_at', 'language', 'subject', 'recipients'];

    /**
     * @param list<mixed> $recipients
     */
    public function __construct(
        public string $sentAt,
        public string $language,
        public string $subject,
        public array $recipients,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $recipients = $data['recipients'] ?? [];

        return new self(
            Fields::string($data, 'sent_at', 'send receipt'),
            Fields::string($data, 'language', 'send receipt'),
            Fields::string($data, 'subject', 'send receipt'),
            is_array($recipients) ? array_values($recipients) : [],
        );
    }
}
