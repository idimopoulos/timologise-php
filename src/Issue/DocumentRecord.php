<?php

declare(strict_types=1);

namespace TimologiseOnline\Issue;

/**
 * What became of one document for one host object (an order, a refund).
 *
 * The draft id is the reason a record is written before anything is issued.
 * It is the API's idempotency key: a run that dies mid-issue retries against
 * the same draft and is answered with the ΜΑΡΚ already assigned, rather than
 * transmitting a second document and burning a number that Greek law does not
 * allow to be reused.
 *
 * Immutable. The host persists it through DocumentStore, as toArray() if it
 * stores arrays (fromArray() reads the WordPress plugin's records unchanged).
 */
final readonly class DocumentRecord
{
    /**
     * @param string $key  What tells this document apart from others on the same host object ("invoice", "refund-12").
     * @param string $type A myDATA document type, e.g. "1.1".
     */
    public function __construct(
        public string $key,
        public string $type,
        public RecordState $state = RecordState::Pending,
        public ?int $draftId = null,
        public ?string $mark = null,
        public ?string $number = null,
        public ?string $url = null,
        public ?string $failure = null,
        public int $attempts = 0,
        public ?int $retryAfter = null,
        public bool $shaped = false,
        public int $blockedAttempts = 0,
    ) {
    }

    /**
     * A record for a document that has not been started.
     */
    public static function fresh(string $type, string $key): self
    {
        return new self($key, $type);
    }

    /**
     * @param array<string, mixed> $data A record as toArray() wrote it.
     */
    public static function fromArray(array $data): self
    {
        $int = static fn (mixed $v): ?int => is_int($v) ? $v : (is_string($v) && ctype_digit($v) ? (int) $v : null);
        $str = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : (is_int($v) ? (string) $v : null);

        return new self(
            is_string($data['key'] ?? null) ? $data['key'] : '',
            is_string($data['type'] ?? null) ? $data['type'] : '',
            RecordState::tryFrom(is_string($data['state'] ?? null) ? $data['state'] : '') ?? RecordState::Pending,
            $int($data['draft_id'] ?? null),
            $str($data['mark'] ?? null),
            $str($data['number'] ?? null),
            $str($data['url'] ?? null),
            $str($data['failure'] ?? null),
            $int($data['attempts'] ?? null) ?? 0,
            $int($data['retry_after'] ?? null),
            ($data['shaped'] ?? false) === true,
            $int($data['blocked_attempts'] ?? null) ?? 0,
        );
    }

    /**
     * @return array{key: string, type: string, state: string, draft_id: int|null, mark: string|null,
     *     number: string|null, url: string|null, failure: string|null, attempts: int, retry_after: int|null,
     *     shaped: bool, blocked_attempts: int}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'type' => $this->type,
            'state' => $this->state->value,
            'draft_id' => $this->draftId,
            'mark' => $this->mark,
            'number' => $this->number,
            'url' => $this->url,
            'failure' => $this->failure,
            'attempts' => $this->attempts,
            'retry_after' => $this->retryAfter,
            'shaped' => $this->shaped,
            'blocked_attempts' => $this->blockedAttempts,
        ];
    }

    public function isIssued(): bool
    {
        return $this->state === RecordState::Issued;
    }

    public function isWaiting(): bool
    {
        return $this->state->isWaiting();
    }

    /**
     * The draft now exists: the one fact that must be saved before issuing.
     */
    public function withDraft(int $draftId): self
    {
        return $this->with(state: RecordState::Drafted, draftId: $draftId, failure: null, retryAfter: null);
    }

    public function withState(RecordState $state, ?string $failure = null): self
    {
        return $this->with(state: $state, failure: $failure);
    }

    public function withFailure(?string $failure, ?int $retryAfter = null): self
    {
        return $this->with(failure: $failure, retryAfter: $retryAfter);
    }

    public function withNumber(?string $number): self
    {
        return $this->with(number: $number);
    }

    public function withMark(string $mark): self
    {
        return $this->with(state: RecordState::Issued, mark: $mark, failure: null, retryAfter: null);
    }

    public function withUrl(?string $url): self
    {
        return $this->with(url: $url);
    }

    /**
     * For a host that counts its own attempts before leaving it to a person.
     */
    public function withAttempts(int $attempts): self
    {
        return $this->with(attempts: $attempts);
    }

    /**
     * How many calls in a row were refused for something only a person can
     * fix on the business's side (no licence, provider not authorised, ...).
     * Kept apart from `attempts`, which the host may use for its own count.
     */
    public function withBlockedAttempts(int $blockedAttempts): self
    {
        return $this->with(blockedAttempts: $blockedAttempts);
    }

    /**
     * A credit note draft has been edited down to what is credited.
     */
    public function asShaped(): self
    {
        return $this->with(shaped: true);
    }

    /**
     * Named-argument copy. A null for a nullable field cannot be told apart
     * from "unchanged", so the public withers above pass what they clear.
     */
    private function with(
        ?RecordState $state = null,
        ?int $draftId = null,
        ?string $mark = null,
        ?string $number = null,
        ?string $url = null,
        string|null|false $failure = false,
        ?int $attempts = null,
        int|null|false $retryAfter = false,
        ?bool $shaped = null,
        ?int $blockedAttempts = null,
    ): self {
        return new self(
            $this->key,
            $this->type,
            $state ?? $this->state,
            $draftId ?? $this->draftId,
            $mark ?? $this->mark,
            $number ?? $this->number,
            $url ?? $this->url,
            $failure === false ? $this->failure : $failure,
            $attempts ?? $this->attempts,
            $retryAfter === false ? $this->retryAfter : $retryAfter,
            $shaped ?? $this->shaped,
            $blockedAttempts ?? $this->blockedAttempts,
        );
    }
}
