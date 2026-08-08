<?php

declare(strict_types=1);

namespace Hexgate\Transfer;

/**
 * Cross-request progress for server-side transfers.
 *
 * The browser cannot watch a pane-to-pane copy the way it watches its own
 * upload, so the worker request writes counters to a small temp file and a
 * second, cheap request polls them. Files are keyed by a random id and swept
 * once they age out.
 */
final class Progress
{
    private const TTL = 3600;

    public function __construct(private readonly string $id)
    {
    }

    public static function directory(): string
    {
        $dir = sys_get_temp_dir() . '/hexgate-progress';
        if (!is_dir($dir)) {
            @mkdir($dir, 0o700, true);
        }

        return $dir;
    }

    private function file(): string
    {
        return self::directory() . '/' . preg_replace('/[^a-f0-9]/', '', $this->id) . '.json';
    }

    /** @param array<string,mixed> $state */
    public function write(array $state): void
    {
        $state['at'] = microtime(true);
        @file_put_contents($this->file(), json_encode($state), LOCK_EX);
    }

    /** @return array<string,mixed>|null */
    public function read(): ?array
    {
        $raw = @file_get_contents($this->file());
        if ($raw === false) {
            return null;
        }
        $parsed = json_decode($raw, true);

        return is_array($parsed) ? $parsed : null;
    }

    public function clear(): void
    {
        @unlink($this->file());
    }

    /** Should the worker abort? Set by a cancel request. */
    public function isCancelled(): bool
    {
        return is_file($this->file() . '.cancel');
    }

    public function cancel(): void
    {
        @file_put_contents($this->file() . '.cancel', '1');
    }

    public static function sweep(): void
    {
        $dir = self::directory();
        $cutoff = time() - self::TTL;

        foreach ((array) @glob($dir . '/*') as $file) {
            if (is_string($file) && @filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
}
