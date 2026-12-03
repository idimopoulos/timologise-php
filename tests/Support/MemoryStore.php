<?php

declare(strict_types=1);

namespace TimologiseOnline\Tests\Support;

use TimologiseOnline\Issue\DocumentRecord;
use TimologiseOnline\Issue\DocumentStore;

/**
 * Remembers every save, in order, so a test can ask what was saved when.
 */
final class MemoryStore implements DocumentStore
{
    /** @var list<DocumentRecord> */
    public array $saves = [];

    /** @var list<int> How many HTTP requests had been made at each save. */
    public array $requestsAtSave = [];

    public function __construct(private readonly ?FakeHttpClient $http = null)
    {
    }

    public function save(DocumentRecord $record): void
    {
        $this->saves[] = $record;
        $this->requestsAtSave[] = $this->http === null ? 0 : count($this->http->requests);
    }

    public function last(): ?DocumentRecord
    {
        $last = end($this->saves);

        return $last === false ? null : $last;
    }
}
