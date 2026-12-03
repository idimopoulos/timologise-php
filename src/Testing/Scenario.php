<?php

declare(strict_types=1);

namespace TimologiseOnline\Testing;

/**
 * What the fake's provider (or the instance itself) does with an issue.
 *
 * Armed with FakeApi::arm(), or in server mode with POST /_fake/scenario or an
 * `X-Fake-Scenario` header on the issue call.
 */
enum Scenario: string
{
    /** AADE accepts it: numbered, ΜΑΡΚ, 201. The default. */
    case Transmitted = 'transmitted';

    /**
     * The provider takes it and will transmit it later: numbered, no ΜΑΡΚ,
     * 409 transmission_failed with held_by_provider. collect answers "still
     * held" until the collect_after-th collect, which transmits it.
     */
    case Held = 'held';

    /** Numbered, and the transmission did not get through: retransmit sends it. */
    case TransmissionFailed = 'transmission_failed';

    /** Refused for its content after a later number was taken: keeps its number, correctable. */
    case Correctable = 'correctable';

    /** Refused for its content: the number goes back and it is a draft again (409 refused). */
    case Refused = 'refused';

    /** Another document of the series is with the provider: 409 series_busy, nothing consumed. */
    case SeriesBusy = 'series_busy';

    /** 429 too_many_requests with Retry-After. */
    case RateLimited = 'too_many_requests';

    /** 409 no_licence: nothing consumed. */
    case NoLicence = 'no_licence';

    /** 409 not_authorised: the business has not authorised the provider. */
    case NotAuthorised = 'not_authorised';

    /** 409 issuer_profile_incomplete. */
    case IssuerProfileIncomplete = 'issuer_profile_incomplete';

    /**
     * No answer at all. Through the PSR-18 face a NetworkExceptionInterface;
     * through handle() status 0; as a server, a 502 that is not JSON.
     */
    case Unreachable = 'unreachable';

    /**
     * Whether it is decided before a number is taken (nothing consumed).
     */
    public function refusesBeforeNumbering(): bool
    {
        return match ($this) {
            self::SeriesBusy, self::RateLimited, self::NoLicence, self::NotAuthorised,
            self::IssuerProfileIncomplete, self::Unreachable => true,
            default => false,
        };
    }
}
