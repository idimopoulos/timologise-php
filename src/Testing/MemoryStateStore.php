<?php

declare(strict_types=1);

namespace TimologiseOnline\Testing;

/**
 * State held in the object: one test, one process.
 */
final class MemoryStateStore implements StateStore
{
    /** @var array<string, mixed> */
    private array $state = [];

    public function update(callable $change): mixed
    {
        [$this->state, $result] = $change($this->state);

        return $result;
    }
}
