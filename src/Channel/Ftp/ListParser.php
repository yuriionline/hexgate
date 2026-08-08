<?php

declare(strict_types=1);

namespace Hexgate\Channel\Ftp;

use Hexgate\Channel\Entry;
use Hexgate\Support\Path;

/**
 * FTP has no standard listing format. This reads the three that matter:
 * MLSD (RFC 3659, machine-readable), Unix `ls -l`, and the DOS/IIS form.
 */
final class ListParser
{
    /** @return list<Entry> */
    public static function mlsd(string $body, string $dir): array
    {
        $out = [];

        foreach (self::lines($body) as $line) {
            $split = strpos($line, '; ');
            if ($split === false) {
                continue;
            }
            $name = substr($line, $split + 2);
            if ($name === '' || $name === '.' || $name === '..') {
                continue;
            }

            $facts = [];
            foreach (explode(';', substr($line, 0, $split)) as $fact) {
                $eq = strpos($fact, '=');
                if ($eq !== false) {
                    $facts[strtolower(substr($fact, 0, $eq))] = substr($fact, $eq + 1);
                }
            }

            $type = strtolower($facts['type'] ?? 'file');
            if ($type === 'cdir' || $type === 'pdir') {
                continue;
            }

            $isLink = str_starts_with($type, 'os.unix=slink') || $type === 'link';
            $isDir = $type === 'dir' || $isLink && str_contains($type, 'dir');

            $out[] = new Entry(
                name: $name,
                path: Path::join($dir, $name),
                isDir: $isDir,
                size: $isDir ? 0 : (int) ($facts['size'] ?? $facts['sizd'] ?? 0),
                mtime: isset($facts['modify']) ? self::mlsdTime($facts['modify']) : null,
                mode: isset($facts['unix.mode']) ? intval($facts['unix.mode'], 8) : null,
                owner: $facts['unix.ownername'] ?? $facts['unix.owner'] ?? $facts['unix.uid'] ?? null,
                group: $facts['unix.groupname'] ?? $facts['unix.group'] ?? $facts['unix.gid'] ?? null,
                isLink: $isLink,
            );
        }

        return $out;
    }

    private static function mlsdTime(string $value): ?int
    {
        $value = substr($value, 0, 14);
        $parsed = \DateTimeImmutable::createFromFormat('YmdHis', $value, new \DateTimeZone('UTC'));

        return $parsed === false ? null : $parsed->getTimestamp();
    }

    /** @return list<Entry> */
    public static function list(string $body, string $dir): array
    {
        $out = [];

        foreach (self::lines($body) as $line) {
            if (preg_match('/^total\s+\d+/i', $line) === 1) {
                continue;
            }

            $entry = self::unixLine($line, $dir) ?? self::dosLine($line, $dir);
            if ($entry !== null && $entry->name !== '.' && $entry->name !== '..') {
                $out[] = $entry;
            }
        }

        return $out;
    }

    private static function unixLine(string $line, string $dir): ?Entry
    {
        // drwxr-xr-x  4 user group   4096 Jan  3 09:14 name with spaces
        $pattern = '/^([\-dbclps])([rwxSsTt\-]{9})[\.\+]?\s+(\d+)\s+(\S+)\s+(\S+)\s+(\d+)\s+'
            . '(\w{3}\s+\d{1,2}\s+(?:\d{1,2}:\d{2}|\d{4}))\s+(.+)$/';

        if (preg_match($pattern, $line, $m) !== 1) {
            return null;
        }

        $name = $m[8];
        $target = null;
        $isLink = $m[1] === 'l';

        if ($isLink && ($arrow = strpos($name, ' -> ')) !== false) {
            $target = substr($name, $arrow + 4);
            $name = substr($name, 0, $arrow);
        }

        $isDir = $m[1] === 'd';
        if ($isLink && $target !== null) {
            // A trailing slash on the target is the only hint ls gives us.
            $isDir = str_ends_with($target, '/');
        }

        return new Entry(
            name: $name,
            path: Path::join($dir, $name),
            isDir: $isDir,
            size: $isDir ? 0 : (int) $m[6],
            mtime: self::unixTime($m[7]),
            mode: self::rwxToMode($m[2]),
            owner: $m[4],
            group: $m[5],
            isLink: $isLink,
            target: $target,
        );
    }

    private static function dosLine(string $line, string $dir): ?Entry
    {
        // 01-03-24  09:14AM       <DIR>          name
        $pattern = '/^(\d{2}[-\/]\d{2}[-\/]\d{2,4})\s+(\d{2}:\d{2}(?:[AP]M)?)\s+(<DIR>|\d+)\s+(.+)$/i';

        if (preg_match($pattern, $line, $m) !== 1) {
            return null;
        }

        $isDir = strtoupper($m[3]) === '<DIR>';
        $name = trim($m[4]);

        return new Entry(
            name: $name,
            path: Path::join($dir, $name),
            isDir: $isDir,
            size: $isDir ? 0 : (int) $m[3],
            mtime: self::dosTime($m[1], $m[2]),
        );
    }

    private static function unixTime(string $stamp): ?int
    {
        $stamp = preg_replace('/\s+/', ' ', trim($stamp)) ?? $stamp;

        // "Jan 3 09:14" carries no year: it means within the last six months.
        if (preg_match('/^(\w{3}) (\d{1,2}) (\d{1,2}:\d{2})$/', $stamp, $m) === 1) {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $guess = \DateTimeImmutable::createFromFormat(
                'M j H:i Y',
                "$m[1] $m[2] $m[3] " . $now->format('Y'),
                new \DateTimeZone('UTC'),
            );
            if ($guess === false) {
                return null;
            }
            if ($guess->getTimestamp() > $now->getTimestamp() + 86400) {
                $guess = $guess->modify('-1 year');
            }

            return $guess->getTimestamp();
        }

        $parsed = \DateTimeImmutable::createFromFormat('M j Y', $stamp, new \DateTimeZone('UTC'));

        return $parsed === false ? null : $parsed->setTime(0, 0)->getTimestamp();
    }

    private static function dosTime(string $date, string $time): ?int
    {
        $date = str_replace('/', '-', $date);
        $format = strlen(explode('-', $date)[2] ?? '') === 4 ? 'm-d-Y' : 'm-d-y';
        $format .= str_contains(strtoupper($time), 'M') ? ' h:iA' : ' H:i';

        $parsed = \DateTimeImmutable::createFromFormat(
            $format,
            $date . ' ' . strtoupper($time),
            new \DateTimeZone('UTC'),
        );

        return $parsed === false ? null : $parsed->getTimestamp();
    }

    private static function rwxToMode(string $rwx): int
    {
        $mode = 0;
        $map = [
            0 => [0o400, 0o200, 0o100],
            1 => [0o040, 0o020, 0o010],
            2 => [0o004, 0o002, 0o001],
        ];

        foreach ($map as $group => $bits) {
            foreach ([0, 1, 2] as $i) {
                $char = $rwx[$group * 3 + $i] ?? '-';
                if ($char !== '-' && strtolower($char) !== 's' && strtolower($char) !== 't') {
                    $mode |= $bits[$i];
                }
                // Lower-case s/t means the execute bit is set as well as setuid/sticky.
                if ($i === 2 && in_array($char, ['s', 't'], true)) {
                    $mode |= $bits[2];
                }
            }
        }

        $rwxLower = strtolower($rwx);
        if ($rwxLower[2] === 's') {
            $mode |= 0o4000;
        }
        if ($rwxLower[5] === 's') {
            $mode |= 0o2000;
        }
        if ($rwxLower[8] === 't') {
            $mode |= 0o1000;
        }

        return $mode;
    }

    /** @return list<string> */
    private static function lines(string $body): array
    {
        $body = str_replace("\r\n", "\n", $body);
        $out = [];
        foreach (explode("\n", $body) as $line) {
            $line = rtrim($line, "\r\n");
            if (trim($line) !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }
}
