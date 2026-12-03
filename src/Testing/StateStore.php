<?php

declare(strict_types=1);

namespace TimologiseOnline\Testing;

/**
 * Where FakeApi keeps its state between calls.
 */
interface StateStore
{
    /**
     * Runs $change on the current state and keeps what it returns, atomically
     * with respect to other processes using the same store.
     *
     * @template T
     *
     * @param callable(array<string, mixed>): array{0: array<string, mixed>, 1: T} $change
     *
     * @return T
     */
    public function update(callable $change): mixed;
}
