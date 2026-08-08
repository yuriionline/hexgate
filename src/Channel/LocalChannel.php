<?php

declare(strict_types=1);

namespace Hexgate\Channel;

use Hexgate\Support\Path;

/**
 * The host machine's own filesystem, optionally jailed beneath a root.
 *
 * Every public path is virtual and rooted at `/`; `real()` maps it onto disk and
 * refuses anything that would climb out of the jail.
 */
final class LocalChannel implements Channel
{
    private string $root;

    public function __construct(string $root = '/', private readonly ?string $startPath = null)
    {
        $resolved = $root === '/' ? null : realpath($root);
        if ($root !== '/' && $resolved === false) {
            throw new ChannelException(
                'The configured host root does not exist.',
                "Checked: $root",
                500,
            );
        }
        $this->root = $root === '/' ? '' : rtrim(str_replace('\\', '/', (string) $resolved), '/');
    }

    public function connect(): void
    {
    }

    public function disconnect(): void
    {
    }

    public function protocol(): string
    {
        return 'local';
    }

    public function label(): string
    {
        return 'This server';
    }

    public function capabilities(): array
    {
        $caps = [self::CAP_MOVE, self::CAP_COPY, self::CAP_TOUCH, self::CAP_SPACE, self::CAP_RAW];
        if (!$this->isWindows()) {
            $caps[] = self::CAP_CHMOD;
            $caps[] = self::CAP_OWNER;
            $caps[] = self::CAP_SYMLINK;
        }

        return $caps;
    }

    public function home(): string
    {
        if ($this->startPath !== null && $this->startPath !== '') {
            return Path::normalize($this->startPath);
        }

        return '/';
    }

    /** Map a virtual path onto a real OS path, refusing jail escapes. */
    private function real(string $path): string
    {
        $virtual = Path::normalize($path);

        if ($this->root === '') {
            // Unjailed. On Windows a leading `/C:/...` is the drive form.
            if ($this->isWindows()) {
                return $virtual === '/' ? '/' : ltrim($virtual, '/');
            }

            return $virtual;
        }

        return $this->root . ($virtual === '/' ? '' : $virtual);
    }

    /** Turn a real OS path back into a virtual one. */
    private function virtual(string $real): string
    {
        $real = str_replace('\\', '/', $real);
        if ($this->root === '') {
            return $this->isWindows() ? '/' . ltrim($real, '/') : Path::normalize($real);
        }
        if (str_starts_with($real, $this->root)) {
            $rest = substr($real, strlen($this->root));

            return $rest === '' ? '/' : Path::normalize($rest);
        }

        return '/';
    }

    private function isWindows(): bool
    {
        return DIRECTORY_SEPARATOR === '\\';
    }

    /** Windows drive roots have no parent, so list them as the virtual root. */
    private function driveList(): array
    {
        $out = [];
        foreach (range('A', 'Z') as $letter) {
            $drive = "$letter:/";
            if (@is_dir($drive)) {
                $out[] = new Entry(
                    name: "$letter:",
                    path: "/$letter:",
                    isDir: true,
                    mtime: null,
                );
            }
        }

        return $out;
    }

    public function list(string $path): array
    {
        $path = Path::normalize($path);

        if ($this->root === '' && $this->isWindows() && $path === '/') {
            return $this->driveList();
        }

        $real = $this->real($path);
        if (!@is_dir($real)) {
            throw new ChannelException(
                'That folder is not there any more.',
                $path,
                404,
            );
        }

        $handle = @opendir($real);
        if ($handle === false) {
            throw new ChannelException(
                'The host account cannot read that folder.',
                "Check the permissions on $path.",
                403,
            );
        }

        $out = [];
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = rtrim($real, '/') . '/' . $name;
            $out[] = $this->entryFor($child, $name, Path::join($path, $name));
        }
        closedir($handle);

        return $out;
    }

    private function entryFor(string $real, string $name, string $virtual): Entry
    {
        $isLink = @is_link($real);
        $stat = @stat($real);
        $isDir = @is_dir($real);

        return new Entry(
            name: $name,
            path: $virtual,
            isDir: $isDir,
            size: $isDir ? 0 : (int) ($stat['size'] ?? 0),
            mtime: isset($stat['mtime']) ? (int) $stat['mtime'] : null,
            mode: isset($stat['mode']) && !$this->isWindows() ? ((int) $stat['mode'] & 0o7777) : null,
            owner: $this->ownerName($stat['uid'] ?? null),
            group: $this->groupName($stat['gid'] ?? null),
            isLink: $isLink,
            target: $isLink ? (@readlink($real) ?: null) : null,
        );
    }

    private function ownerName(?int $uid): ?string
    {
        if ($uid === null || !function_exists('posix_getpwuid')) {
            return $uid !== null ? (string) $uid : null;
        }
        $info = @posix_getpwuid($uid);

        return $info['name'] ?? (string) $uid;
    }

    private function groupName(?int $gid): ?string
    {
        if ($gid === null || !function_exists('posix_getgrgid')) {
            return $gid !== null ? (string) $gid : null;
        }
        $info = @posix_getgrgid($gid);

        return $info['name'] ?? (string) $gid;
    }

    public function stat(string $path): ?Entry
    {
        $path = Path::normalize($path);
        if ($path === '/') {
            return new Entry('/', '/', true);
        }
        $real = $this->real($path);
        if (!@file_exists($real) && !@is_link($real)) {
            return null;
        }

        return $this->entryFor($real, Path::basename($path), $path);
    }

    public function exists(string $path): bool
    {
        return @file_exists($this->real($path));
    }

    public function makeDirectory(string $path): void
    {
        $real = $this->real($path);
        if (@is_dir($real)) {
            throw new ChannelException('A folder with that name is already here.', Path::basename($path), 409);
        }
        if (!@mkdir($real, 0o755, true) && !@is_dir($real)) {
            throw new ChannelException(
                'Could not create that folder.',
                'The host account may not have write access to ' . Path::parent($path) . '.',
                403,
            );
        }
    }

    public function touch(string $path): void
    {
        $real = $this->real($path);
        if (@touch($real) === false) {
            throw new ChannelException('Could not create that file.', Path::parent($path) . ' is not writable.', 403);
        }
    }

    public function delete(string $path, bool $isDir): void
    {
        $real = $this->real($path);

        if (@is_link($real)) {
            if ($this->isWindows() && @is_dir($real)) {
                @rmdir($real);
            } else {
                @unlink($real);
            }

            return;
        }

        if ($isDir || @is_dir($real)) {
            $this->deleteTree($real);

            return;
        }

        if (@unlink($real) === false) {
            throw new ChannelException('Could not delete ' . Path::basename($path) . '.', 'Permission denied.', 403);
        }
    }

    private function deleteTree(string $real): void
    {
        $items = @scandir($real);
        if ($items === false) {
            throw new ChannelException('Could not read a folder while deleting.', $this->virtual($real), 403);
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = rtrim($real, '/') . '/' . $item;
            if (@is_link($child)) {
                @unlink($child) || @rmdir($child);
            } elseif (@is_dir($child)) {
                $this->deleteTree($child);
            } else {
                @unlink($child);
            }
        }
        if (@rmdir($real) === false) {
            throw new ChannelException(
                'Could not delete ' . Path::basename($this->virtual($real)) . '.',
                'The folder is not empty or is in use.',
                403,
            );
        }
    }

    public function rename(string $from, string $to): void
    {
        $target = $this->real($to);
        if (@file_exists($target)) {
            throw new ChannelException('Something with that name is already here.', Path::basename($to), 409);
        }
        if (@rename($this->real($from), $target) === false) {
            throw new ChannelException(
                'Could not rename ' . Path::basename($from) . '.',
                'Permission denied, or the destination is on another filesystem.',
                403,
            );
        }
    }

    public function chmod(string $path, int $mode, bool $recursive = false): void
    {
        if ($this->isWindows()) {
            throw new ChannelException(
                'Permissions cannot be set on a Windows host.',
                'Use the remote pane, or run Hexgate on a POSIX host.',
                400,
            );
        }
        $real = $this->real($path);
        if (@chmod($real, $mode) === false) {
            throw new ChannelException(
                'Could not change permissions on ' . Path::basename($path) . '.',
                'Only the file owner or root may do this.',
                403,
            );
        }
        if ($recursive && @is_dir($real)) {
            foreach ((array) @scandir($real) as $item) {
                if ($item === '.' || $item === '..' || $item === null) {
                    continue;
                }
                $this->chmod(Path::join($path, (string) $item), $mode, true);
            }
        }
    }

    public function read(string $path): string
    {
        $data = @file_get_contents($this->real($path));
        if ($data === false) {
            throw new ChannelException('Could not read ' . Path::basename($path) . '.', 'Permission denied.', 403);
        }

        return $data;
    }

    public function write(string $path, string $contents): void
    {
        if (@file_put_contents($this->real($path), $contents) === false) {
            throw new ChannelException(
                'Could not save ' . Path::basename($path) . '.',
                'The file or its folder is read-only for the host account.',
                403,
            );
        }
    }

    public function readTo(string $path, $stream): void
    {
        $in = @fopen($this->real($path), 'rb');
        if ($in === false) {
            throw new ChannelException('Could not open ' . Path::basename($path) . '.', 'Permission denied.', 403);
        }
        stream_copy_to_stream($in, $stream);
        fclose($in);
    }

    public function writeFrom(string $path, $stream, ?int $size = null): void
    {
        $out = @fopen($this->real($path), 'wb');
        if ($out === false) {
            throw new ChannelException(
                'Could not write ' . Path::basename($path) . '.',
                Path::parent($path) . ' is not writable by the host account.',
                403,
            );
        }
        stream_copy_to_stream($stream, $out);
        fclose($out);
    }

    public function usage(string $path): ?array
    {
        $real = $this->real($path);
        if (!@is_dir($real)) {
            $real = $this->real(Path::parent($path));
        }
        $total = @disk_total_space($real);
        $free = @disk_free_space($real);
        if ($total === false || $free === false) {
            return null;
        }

        return ['total' => (int) $total, 'free' => (int) $free];
    }
}
