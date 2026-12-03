<?php

declare(strict_types=1);

namespace TimologiseOnline\Issue;

use TimologiseOnline\Client\ErrorCode;

/**
 * What one step of the protocol decided.
 *
 * Retry scheduling is the host's (Action Scheduler, Drupal's queue, cron):
 * this says whether to come back, how soon the instance asked for, and why it
 * is not finished. It never sleeps and never loops.
 */
final readonly class Outcome
{
    /**
     * @param DocumentRecord $record     The record as it now stands; already saved when it came from DocumentIssuer.
     * @param string|null    $errorCode  The API error code behind a refusal, if there was one.
     * @param int|null       $retryAfter Seconds the instance asked to be left alone.
     */
    public function __construct(
        public DocumentRecord $record,
        public ?string $errorCode = null,
        public ?int $retryAfter = null,
    ) {
    }

    public function state(): RecordState
    {
        return $this->record->state;
    }

    /**
     * Why it is not finished, in plain English (hosts translate if they want).
     */
    public function failure(): ?string
    {
        return $this->record->failure;
    }

    public function isIssued(): bool
    {
        return $this->record->isIssued();
    }

    /**
     * Whether the host should call again later (after retryAfter, or its own
     * backoff). True for every unfinished state: a draft, a document the
     * provider holds, one to retransmit, and one never drafted because the
     * instance could not be reached.
     */
    public function shouldRetry(): bool
    {
        return $this->record->isWaiting();
    }

    /**
     * Whether a person has to act before retrying can help.
     *
     * A failed record always. A waiting one when what stands in the way is the
     * business rather than the document: no licence, the provider not
     * authorised, the issuer profile incomplete, bad credentials. Nothing was
     * consumed in those cases, so retrying stays safe and resumes by itself
     * once somebody fixes it — up to the driver's limit of refusals in a row,
     * after which the record is Failed.
     */
    public function needsAttention(): bool
    {
        if ($this->record->state === RecordState::Failed) {
            return true;
        }

        return $this->errorCode !== null && (ErrorCode::tryFrom($this->errorCode)?->isBusinessSide() ?? false);
    }
}
