<?php

declare(strict_types=1);

namespace Hexgate;

/**
 * Deployment settings. Copy config.sample.php to config.php to override.
 */
final class Config
{
    /** @var array<string,mixed> */
    private array $values;

    /** @var array<string,mixed> */
    private const DEFAULTS = [
        // Restrict the "This server" channel to this directory. '/' means the
        // whole host filesystem, which is almost never what you want in
        // production. An absolute OS path.
        'host_root' => null,

        // Directory the host pane opens in, relative to host_root.
        'host_start' => '/',

        // Hide the host filesystem channel entirely.
        'host_enabled' => true,

        // Largest file the built-in editor will open, in bytes.
        'max_edit_bytes' => 4 * 1024 * 1024,

        // Largest single upload accepted, in bytes. Also bounded by PHP's own
        // upload_max_filesize / post_max_size.
        'max_upload_bytes' => 2 * 1024 * 1024 * 1024,

        // Network timeout for remote operations, in seconds.
        'timeout' => 20,

        // Optional shared password required before the connect screen appears.
        // A plain string, or a password_hash() digest. Null disables the gate.
        'gate_password' => null,

        // Protocols offered on the connect screen.
        'protocols' => ['sftp', 'ftp', 'ftps', 'webdav'],

        // Sessions idle longer than this are dropped, in seconds.
        'session_lifetime' => 7200,
    ];

    private static ?self $instance = null;

    private function __construct()
    {
        $values = self::DEFAULTS;
        $file = dirname(__DIR__) . '/config.php';

        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                $values = array_merge($values, $loaded);
            }
        }

        $this->values = $values;
    }

    public static function get(): self
    {
        return self::$instance ??= new self();
    }

    public function value(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function int(string $key): int
    {
        return (int) $this->value($key, 0);
    }

    public function bool(string $key): bool
    {
        return (bool) $this->value($key, false);
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->value($key);

        return is_string($value) ? $value : $default;
    }

    /** @return list<string> */
    public function protocols(): array
    {
        $list = $this->value('protocols', []);

        if (!is_array($list)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $protocol): string => strtolower(trim((string) $protocol)),
            $list,
        ))));
    }

    public function hostRoot(): string
    {
        $root = $this->value('host_root');

        return is_string($root) && $root !== '' ? $root : '/';
    }

    public function gateEnabled(): bool
    {
        $password = $this->value('gate_password');

        return is_string($password) && $password !== '';
    }

    public function gateMatches(string $candidate): bool
    {
        $stored = $this->value('gate_password');
        if (!is_string($stored) || $stored === '') {
            return true;
        }

        if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$argon2')) {
            return password_verify($candidate, $stored);
        }

        return hash_equals($stored, $candidate);
    }
}
