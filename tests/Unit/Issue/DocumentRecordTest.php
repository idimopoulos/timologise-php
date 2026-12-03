<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Unit\Issue;

use PHPUnit\Framework\TestCase;
use TimologiseOnline\Issue\DocumentRecord;
use TimologiseOnline\Issue\RecordState;

final class DocumentRecordTest extends TestCase
{
    /**
     * A record the WordPress plugin stored in order meta reads back as it was.
     */
    public function testThePluginsStoredRecordsReadBack(): void
    {
        $stored = [
            'key' => 'invoice',
            'type' => '1.1',
            'state' => 'held',
            'draft_id' => 41,
            'mark' => null,
            'number' => '17',
            'url' => null,
            'failure' => null,
            'attempts' => 3,
            'retry_after' => null,
        ];

        $record = DocumentRecord::fromArray($stored);

        self::assertSame(RecordState::Held, $record->state);
        self::assertSame(41, $record->draftId);
        self::assertSame(3, $record->attempts);
        self::assertFalse($record->shaped);
        self::assertSame(0, $record->blockedAttempts, 'The plugin never stored it: none counted yet.');
        self::assertSame(array_merge($stored, ['shaped' => false, 'blocked_attempts' => 0]), $record->toArray());
    }

    public function testAFreshRecordHasNothing(): void
    {
        $record = DocumentRecord::fresh('11.1', 'invoice');

        self::assertSame(RecordState::Pending, $record->state);
        self::assertNull($record->draftId);
        self::assertTrue($record->isWaiting());
        self::assertFalse($record->isIssued());
    }

    public function testWhatIsWaitingAndWhatIsNot(): void
    {
        $waiting = array_filter(RecordState::cases(), static fn (RecordState $s): bool => $s->isWaiting());

        self::assertSame(
            [RecordState::Pending, RecordState::Drafted, RecordState::Held, RecordState::Unsent],
            array_values($waiting),
        );
    }

    public function testTheMarkClearsTheFailure(): void
    {
        $record = DocumentRecord::fresh('11.1', 'invoice')->withDraft(41)->withFailure('AADE did not answer.', 30)->withMark('4000');

        self::assertSame(RecordState::Issued, $record->state);
        self::assertNull($record->failure);
        self::assertNull($record->retryAfter);
        self::assertSame(41, $record->draftId);
    }

    public function testTheBlockedCountSurvivesStorage(): void
    {
        $record = DocumentRecord::fresh('11.1', 'invoice')->withDraft(41)->withBlockedAttempts(2);

        self::assertSame(2, DocumentRecord::fromArray($record->toArray())->blockedAttempts);
    }

    public function testAnUnknownStoredStateIsNotTakenForIssued(): void
    {
        self::assertSame(RecordState::Pending, DocumentRecord::fromArray(['state' => 'whatever'])->state);
    }
}
