<?php

declare(strict_types=1);

namespace TimologiseOnline\Issue;

/**
 * Where one document stands, from the host's side.
 *
 * The values are the strings the WordPress plugin already stores, so its
 * records read back unchanged.
 */
enum RecordState: string
{
    /** Not started: no draft exists yet. */
    case Pending = 'pending';

    /** A draft exists and its id is saved; it has not been transmitted. */
    case Drafted = 'drafted';

    /** Accepted by AADE: it carries a ΜΑΡΚ. */
    case Issued = 'issued';

    /** Stopped for a person: refused, correctable, awaiting a card, or not recognised. */
    case Failed = 'failed';

    /**
     * Numbered and with the provider, who will pass it to AADE.
     *
     * Lawfully issued and not a failure: the ΜΑΡΚ follows. Sending it again
     * would register it at AADE twice, so it is only ever collected.
     */
    case Held = 'held';

    /**
     * Numbered, and the transmission did not get through.
     *
     * The number is spent, so it is retransmitted, never issued again, which
     * would spend a second one.
     */
    case Unsent = 'unsent';

    /**
     * Unfinished, and coming back to it may finish it.
     */
    public function isWaiting(): bool
    {
        return match ($this) {
            self::Pending, self::Drafted, self::Held, self::Unsent => true,
            self::Issued, self::Failed => false,
        };
    }
}
