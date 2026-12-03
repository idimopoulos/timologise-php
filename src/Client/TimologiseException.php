<?php

declare(strict_types=1);

namespace TimologiseOnline\Client;

use RuntimeException;
use Throwable;

/**
 * Thrown when timologise.online refuses a call or cannot be reached.
 *
 * Carries the API's own error code, because the caller's next move depends on
 * it: a document already transmitted is not a failure, one still transmitting
 * wants a retry later, and a validation problem wants a person.
 *
 * The message is the API's `error.detail` with any `problems` folded in. It
 * never contains the request payload, which holds customer data.
 */
class TimologiseException extends RuntimeException
{
    /**
     * @param string               $errorCode  The API error code, or one the client raised (see ErrorCode).
     * @param int                  $status     The HTTP status, 0 when nothing came back.
     * @param array<string, mixed> $context    The decoded refusal body.
     * @param int|null             $retryAfter Seconds from a Retry-After header.
     */
    public function __construct(
        string $message,
        private readonly string $errorCode = 'unknown',
        private readonly int $status = 0,
        private readonly array $context = [],
        private readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The code as the API sent it, which decides the caller's next move.
     */
    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * The code as a known case, or null for one this version does not know.
     */
    public function error(): ?ErrorCode
    {
        return ErrorCode::tryFrom($this->errorCode);
    }

    public function is(ErrorCode $code): bool
    {
        return $this->errorCode === $code->value;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * The decoded refusal body.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }

    /**
     * Seconds the instance asked to be left alone, or null when it did not say.
     */
    public function retryAfter(): ?int
    {
        return $this->retryAfter !== null && $this->retryAfter > 0 ? $this->retryAfter : null;
    }

    /**
     * Whether trying the same call again could plausibly succeed.
     *
     * A document mid-transmission is the case this exists for: the number is
     * spent, AADE has not answered, and the only correct action is to wait. A
     * busy series and a rate limit are the same answer from the other side.
     */
    public function isRetryable(): bool
    {
        return ($this->error()?->isRetryable() ?? false)
            || $this->status === 429
            || $this->status >= 500;
    }

    /**
     * The document as it stands, when a conflict carried it.
     *
     * What to do next depends on the state the document is actually in rather
     * than on the sentence describing it.
     *
     * @return array<string, mixed>|null
     */
    public function invoice(): ?array
    {
        $invoice = $this->context['invoice'] ?? null;

        if (!is_array($invoice) || $invoice === []) {
            return null;
        }

        /** @var array<string, mixed> $invoice */
        return $invoice;
    }

    /**
     * What was wrong, as the API listed it.
     *
     * A validation refusal (`validation_failed`) names fields: dotted path =>
     * messages. A document that cannot be issued (`not_issuable`) lists
     * sentences; the spec calls that a string and the instance sends a list,
     * so both are accepted.
     *
     * @return array<int|string, mixed>|string|null
     */
    public function problems(): array|string|null
    {
        $problems = $this->context['problems'] ?? null;

        return is_array($problems) || is_string($problems) ? $problems : null;
    }
}
