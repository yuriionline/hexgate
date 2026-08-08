<?php

declare(strict_types=1);

namespace Hexgate\Channel;

/**
 * One end of a transfer. Implemented by the host filesystem and by every
 * remote protocol. Paths in and out are always POSIX-style and absolute in the
 * channel's own coordinate space (see Support\Path).
 *
 * Capability flags let the UI disable what a protocol genuinely cannot do
 * rather than offering a control that fails on click.
 */
interface Channel
{
    public const CAP_CHMOD = 'chmod';
    public const CAP_SYMLINK = 'symlink';
    public const CAP_OWNER = 'owner';
    public const CAP_MOVE = 'move';
    public const CAP_COPY = 'copy';
    public const CAP_TOUCH = 'touch';
    public const CAP_SPACE = 'space';
    public const CAP_RAW = 'raw';

    /** Establish the underlying connection. Throws ChannelException on failure. */
    public function connect(): void;

    public function disconnect(): void;

    /** Machine label, e.g. `sftp`, `ftp`, `webdav`, `local`. */
    public function protocol(): string;

    /** Human label for the pane header, e.g. `deploy@edge01`. */
    public function label(): string;

    /** @return list<string> One of the CAP_* constants per supported feature. */
    public function capabilities(): array;

    /** Directory to open on connect. */
    public function home(): string;

    /** @return list<Entry> */
    public function list(string $path): array;

    public function stat(string $path): ?Entry;

    public function exists(string $path): bool;

    public function makeDirectory(string $path): void;

    /** Create an empty file, or bump mtime when it already exists. */
    public function touch(string $path): void;

    /** Recursive for directories. */
    public function delete(string $path, bool $isDir): void;

    public function rename(string $from, string $to): void;

    public function chmod(string $path, int $mode, bool $recursive = false): void;

    /** Full contents as a string. Guarded by a size ceiling at the call site. */
    public function read(string $path): string;

    public function write(string $path, string $contents): void;

    /** Copy bytes from the channel to an open stream. */
    public function readTo(string $path, $stream): void;

    /** Copy bytes from an open stream into the channel. */
    public function writeFrom(string $path, $stream, ?int $size = null): void;

    /** @return array{total:int,free:int}|null */
    public function usage(string $path): ?array;
}
