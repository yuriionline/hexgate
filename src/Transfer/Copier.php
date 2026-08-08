<?php

declare(strict_types=1);

namespace Hexgate\Transfer;

use Hexgate\Channel\Channel;
use Hexgate\Channel\ChannelException;
use Hexgate\Channel\Entry;
use Hexgate\Support\Path;

/**
 * Moves trees between two channels, either of which may be remote.
 *
 * The bytes flow through this process, never through the browser: a
 * SFTP -> WebDAV copy is two sockets on the server, so the operator's own
 * connection is not the bottleneck.
 */
final class Copier
{
    public const ON_CONFLICT_ASK = 'ask';
    public const ON_CONFLICT_OVERWRITE = 'overwrite';
    public const ON_CONFLICT_SKIP = 'skip';
    public const ON_CONFLICT_RENAME = 'rename';

    private int $filesDone = 0;
    private int $bytesDone = 0;
    private int $filesTotal = 0;
    private int $bytesTotal = 0;

    /** @var list<array{path:string,reason:string}> */
    private array $skipped = [];

    private float $lastTick = 0.0;

    public function __construct(
        private readonly Channel $source,
        private readonly Channel $destination,
        private readonly ?Progress $progress = null,
        private readonly string $onConflict = self::ON_CONFLICT_ASK,
    ) {
    }

    /**
     * @param list<array{path:string,dir:bool}> $items
     *
     * @return array{files:int,bytes:int,skipped:list<array{path:string,reason:string}>}
     */
    public function run(array $items, string $targetDir, bool $move = false): array
    {
        $plan = $this->plan($items);
        $this->filesTotal = $plan['files'];
        $this->bytesTotal = $plan['bytes'];
        $this->tick('Starting', '');

        foreach ($items as $item) {
            if ($this->cancelled()) {
                break;
            }
            $this->copyOne($item['path'], $targetDir, (bool) $item['dir']);
        }

        if ($move && !$this->cancelled()) {
            foreach ($items as $item) {
                try {
                    $this->source->delete($item['path'], (bool) $item['dir']);
                } catch (ChannelException $e) {
                    $this->skipped[] = [
                        'path' => $item['path'],
                        'reason' => 'Copied, but the original could not be removed: ' . $e->getMessage(),
                    ];
                }
            }
        }

        $this->tick('Done', '');

        return [
            'files' => $this->filesDone,
            'bytes' => $this->bytesDone,
            'skipped' => $this->skipped,
        ];
    }

    /**
     * Walk the source once to get a total, so the progress bar is honest
     * instead of an indeterminate spinner.
     *
     * @param list<array{path:string,dir:bool}> $items
     *
     * @return array{files:int,bytes:int}
     */
    private function plan(array $items): array
    {
        $files = 0;
        $bytes = 0;

        foreach ($items as $item) {
            if (!$item['dir']) {
                $stat = $this->safeStat($item['path']);
                ++$files;
                $bytes += $stat?->size ?? 0;
                continue;
            }

            foreach ($this->walk($item['path']) as $entry) {
                if (!$entry->isDir) {
                    ++$files;
                    $bytes += $entry->size;
                }
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** @return \Generator<Entry> */
    private function walk(string $dir): \Generator
    {
        try {
            $entries = $this->source->list($dir);
        } catch (ChannelException) {
            return;
        }

        foreach ($entries as $entry) {
            yield $entry;
            if ($entry->isDir && !$entry->isLink) {
                yield from $this->walk($entry->path);
            }
        }
    }

    private function safeStat(string $path): ?Entry
    {
        try {
            return $this->source->stat($path);
        } catch (ChannelException) {
            return null;
        }
    }

    private function copyOne(string $sourcePath, string $targetDir, bool $isDir): void
    {
        $name = Path::basename($sourcePath);
        $target = Path::join($targetDir, $name);

        if ($isDir) {
            $this->copyDirectory($sourcePath, $target);

            return;
        }

        $resolved = $this->resolveConflict($target, false);
        if ($resolved === null) {
            $this->skipped[] = ['path' => $sourcePath, 'reason' => 'A file with that name was already there.'];
            $stat = $this->safeStat($sourcePath);
            ++$this->filesDone;
            $this->bytesDone += $stat?->size ?? 0;

            return;
        }

        $this->copyFile($sourcePath, $resolved);
    }

    private function copyDirectory(string $sourceDir, string $targetDir): void
    {
        if ($this->cancelled()) {
            return;
        }

        if (!$this->destination->exists($targetDir)) {
            $this->destination->makeDirectory($targetDir);
        }

        foreach ($this->source->list($sourceDir) as $entry) {
            if ($this->cancelled()) {
                return;
            }
            $target = Path::join($targetDir, $entry->name);

            if ($entry->isDir && !$entry->isLink) {
                $this->copyDirectory($entry->path, $target);
                continue;
            }

            $resolved = $this->resolveConflict($target, false);
            if ($resolved === null) {
                $this->skipped[] = ['path' => $entry->path, 'reason' => 'Already present at the destination.'];
                ++$this->filesDone;
                $this->bytesDone += $entry->size;
                continue;
            }
            $this->copyFile($entry->path, $resolved, $entry->size);
        }
    }

    private function copyFile(string $from, string $to, ?int $size = null): void
    {
        $this->tick('Copying', Path::basename($from));

        // php://temp keeps small files in RAM and spills big ones to disk, so a
        // 4 GB transfer never becomes a 4 GB allocation.
        $buffer = fopen('php://temp/maxmemory:' . (8 * 1024 * 1024), 'w+b');
        if ($buffer === false) {
            throw new ChannelException('Could not open a scratch buffer for the transfer.', null, 500);
        }

        try {
            $this->source->readTo($from, $buffer);

            // Not ftell(): cURL writes to the underlying descriptor, so PHP's
            // own stream position stays at zero and a WebDAV source would
            // report a transfer of nothing. Seeking to the end is the only
            // measurement every channel agrees on.
            fseek($buffer, 0, SEEK_END);
            $written = ftell($buffer);
            rewind($buffer);

            $this->destination->writeFrom($to, $buffer, $written === false ? null : $written);

            ++$this->filesDone;
            $this->bytesDone += $written === false ? ($size ?? 0) : $written;
        } catch (ChannelException $e) {
            $this->skipped[] = ['path' => $from, 'reason' => $e->getMessage()];
            ++$this->filesDone;
        } finally {
            fclose($buffer);
        }

        $this->tick('Copying', Path::basename($from));
    }

    /** Returns the path to write to, or null to skip this file. */
    private function resolveConflict(string $target, bool $isDir): ?string
    {
        if ($this->onConflict === self::ON_CONFLICT_OVERWRITE) {
            return $target;
        }

        if (!$this->destination->exists($target)) {
            return $target;
        }

        if ($this->onConflict === self::ON_CONFLICT_SKIP) {
            return null;
        }

        // ASK is resolved in the UI before we get here; anything still
        // colliding at this point gets a suffix rather than silent data loss.
        $name = Path::basename($target);
        $dir = Path::parent($target);

        for ($n = 2; $n < 500; ++$n) {
            $candidate = Path::join($dir, Path::dedupeName($name, $n));
            if (!$this->destination->exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function cancelled(): bool
    {
        return $this->progress?->isCancelled() ?? false;
    }

    private function tick(string $stage, string $file): void
    {
        if ($this->progress === null) {
            return;
        }

        $now = microtime(true);
        if ($stage === 'Copying' && $now - $this->lastTick < 0.15) {
            return;
        }
        $this->lastTick = $now;

        $this->progress->write([
            'stage' => $stage,
            'file' => $file,
            'filesDone' => $this->filesDone,
            'filesTotal' => $this->filesTotal,
            'bytesDone' => $this->bytesDone,
            'bytesTotal' => $this->bytesTotal,
            'skipped' => count($this->skipped),
            'done' => $stage === 'Done',
        ]);
    }
}
