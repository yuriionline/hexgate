<?php

declare(strict_types=1);

namespace Hexgate\Support;

/**
 * POSIX-style path arithmetic. Every channel speaks this dialect on the wire,
 * regardless of what the underlying OS uses.
 */
final class Path
{
    /** Collapse `.`, `..`, duplicate and trailing slashes. Always absolute. */
    public static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $out = [];

        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $seg;
        }

        return '/' . implode('/', $out);
    }

    /** Join segments beneath a base, normalising the result. */
    public static function join(string $base, string ...$parts): string
    {
        $path = $base;
        foreach ($parts as $part) {
            $path = rtrim($path, '/') . '/' . ltrim($part, '/');
        }

        return self::normalize($path);
    }

    public static function parent(string $path): string
    {
        $path = self::normalize($path);
        if ($path === '/') {
            return '/';
        }
        $cut = strrpos($path, '/');

        return $cut === 0 ? '/' : substr($path, 0, $cut);
    }

    public static function basename(string $path): string
    {
        $path = self::normalize($path);
        if ($path === '/') {
            return '/';
        }

        return substr($path, strrpos($path, '/') + 1);
    }

    public static function extension(string $path): string
    {
        $name = self::basename($path);
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === 0) {
            return '';
        }

        return strtolower(substr($name, $dot + 1));
    }

    /** True when `$child` is `$root` or lives beneath it. */
    public static function contains(string $root, string $child): bool
    {
        $root = rtrim(self::normalize($root), '/');
        $child = self::normalize($child);
        if ($root === '') {
            return true;
        }

        return $child === $root || str_starts_with($child, $root . '/');
    }

    /** Reject names that would escape a directory or break a protocol. */
    public static function isSafeName(string $name): bool
    {
        if ($name === '' || $name === '.' || $name === '..') {
            return false;
        }
        if (strpbrk($name, "/\\\r\n\0") !== false) {
            return false;
        }

        return mb_strlen($name) <= 255;
    }

    /** `report.tar.gz` -> `report (2).tar.gz` */
    public static function dedupeName(string $name, int $n): string
    {
        foreach (['.tar.gz', '.tar.bz2', '.tar.xz'] as $double) {
            if (str_ends_with(strtolower($name), $double)) {
                return substr($name, 0, -strlen($double)) . " ($n)" . substr($name, -strlen($double));
            }
        }
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === 0) {
            return "$name ($n)";
        }

        return substr($name, 0, $dot) . " ($n)" . substr($name, $dot);
    }
}
