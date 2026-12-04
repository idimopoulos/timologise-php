<?php

declare(strict_types=1);

namespace TimologiseOnline\Client;

/**
 * The error codes the API answers with in `error.code`, plus the few the
 * client raises itself.
 *
 * A caller's next move depends on the code, never on the sentence that came
 * with it. A code the API invents later is still carried by
 * TimologiseException as a string; it simply has no case here.
 */
enum ErrorCode: string
{
    // Raised by the client, never sent by the API.
    case NotConfigured = 'not_configured';
    case Unreachable = 'unreachable';
    case InvalidResponse = 'invalid_response';

    // Any call.
    case MissingToken = 'missing_token';
    case InvalidToken = 'invalid_token';
    case ExpiredToken = 'expired_token';
    case TooManyRequests = 'too_many_requests';
    case ValidationFailed = 'validation_failed';
    /** A 404: a missing record (`not_found` in the envelope since TIM-119; the client names a bare 404 the same). */
    case NotFound = 'not_found';
    /** A 403: an owner-only call (series writes) made with another member's token (named by the client if bare). */
    case Forbidden = 'forbidden';
    case MethodNotAllowed = 'method_not_allowed';

    // Drafts.
    case SetupIncomplete = 'setup_incomplete';
    case NotEditable = 'not_editable';
    case NotADraft = 'not_a_draft';

    // Issuing and transmission.
    case NotIssuable = 'not_issuable';
    case Refused = 'refused';
    case TransmissionFailed = 'transmission_failed';
    case NotAuthorised = 'not_authorised';
    case SeriesBusy = 'series_busy';
    case IssuerProfileIncomplete = 'issuer_profile_incomplete';
    case NoLicence = 'no_licence';
    case Cancelled = 'cancelled';
    case IssueInProgress = 'issue_in_progress';
    case HeldByProvider = 'held_by_provider';
    case NotRetransmittable = 'not_retransmittable';
    case CollectFailed = 'collect_failed';
    case NotHeld = 'not_held';

    // Credit notes, cancellation.
    case NotCreditable = 'not_creditable';
    case ExternalReferenceInUse = 'external_reference_in_use';
    case NoCreditSeries = 'no_credit_series';
    case NotCancellable = 'not_cancellable';
    case CancellationFailed = 'cancellation_failed';

    // Sending and links.
    case NotTransmitted = 'not_transmitted';
    case SendFailed = 'send_failed';

    // Customers.
    case RegistryUnavailable = 'registry_unavailable';
    case InvalidVatNumber = 'invalid_vat_number';
    case Locked = 'locked';

    /**
     * Whether the same call later could plausibly succeed.
     *
     * Nothing was consumed (a busy series, a rate limit, a registry that did
     * not answer), or the document is mid-transmission and will settle by
     * itself. Either way the remedy is the same call, later.
     */
    public function isRetryable(): bool
    {
        return match ($this) {
            self::IssueInProgress,
            self::SeriesBusy,
            self::TooManyRequests,
            self::CollectFailed,
            self::SendFailed,
            self::RegistryUnavailable,
            self::Unreachable,
            self::InvalidResponse => true,
            default => false,
        };
    }

    /**
     * Whether what stands in the way is the business or the integration
     * rather than the document.
     *
     * Nothing is wrong with the document and nothing was consumed; no retry
     * helps until somebody buys documents, authorises the provider, completes
     * the issuer profile or fixes the credentials.
     */
    public function isBusinessSide(): bool
    {
        return match ($this) {
            self::NotConfigured,
            self::MissingToken,
            self::InvalidToken,
            self::ExpiredToken,
            self::Forbidden,
            self::SetupIncomplete,
            self::NotAuthorised,
            self::IssuerProfileIncomplete,
            self::NoLicence,
            self::NoCreditSeries => true,
            default => false,
        };
    }
}
