<?php

declare(strict_types=1);

namespace TimologiseOnline\Testing;

use RuntimeException;

/**
 * State in a JSON file, locked per call: for the server mode, where every
 * request is a new PHP process (php -S, ddev), and for a test that drives a
 * browser against the server while asserting on the state.
 */
final class JsonFileStateStore implements StateStore
{
    public function __construct(private readonly string $path)
    {
    }

    public function path(): string
    {
        return $this->path;
    }

    public function update(callable $change): mixed
    {
        $handle = fopen($this->path, 'c+');

        if ($handle === false) {
            throw new RuntimeException('The fake API cannot open its state file: ' . $this->path);
        }

        try {
            flock($handle, LOCK_EX);
            $raw = stream_get_contents($handle);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];

            /** @var array<string, mixed> $state */
            $state = is_array($state) ? $state : [];
            [$state, $result] = $change($state);

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            fflush($handle);

            return $result;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
