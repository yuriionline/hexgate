<?php

declare(strict_types=1);

namespace Hexgate;

use Hexgate\Channel\Channel;
use Hexgate\Channel\ChannelException;
use Hexgate\Channel\Ftp\FtpClient;
use Hexgate\Channel\FtpChannel;
use Hexgate\Channel\LocalChannel;
use Hexgate\Channel\SftpChannel;
use Hexgate\Channel\WebdavChannel;

/**
 * Owns the PHP session and turns stored connection descriptors into live
 * channels.
 *
 * Credentials live in the session only. Nothing is written to disk by Hexgate;
 * the session store itself is the operator's responsibility (see README).
 */
final class Session
{
    /** @var array<string,Channel> Per-request channel cache. */
    private array $live = [];

    public function __construct()
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $lifetime = Config::get()->int('session_lifetime');
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Strict',
                'secure' => $this->isHttps(),
            ]);
            ini_set('session.gc_maxlifetime', (string) $lifetime);
            ini_set('session.use_strict_mode', '1');
            session_name('hexgate');
            session_start();
        }

        $this->expireIfIdle();
        $_SESSION['seen'] = time();
        $_SESSION['connections'] ??= [];
    }

    private function isHttps(): bool
    {
        return (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off')
            || ($_SERVER['SERVER_PORT'] ?? '') === '443'
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    private function expireIfIdle(): void
    {
        $lifetime = Config::get()->int('session_lifetime');
        $seen = $_SESSION['seen'] ?? null;

        if (is_int($seen) && $lifetime > 0 && time() - $seen > $lifetime) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
    }

    public function csrfToken(): string
    {
        if (!isset($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }

        return (string) $_SESSION['csrf'];
    }

    public function checkCsrf(?string $token): bool
    {
        return is_string($token) && $token !== '' && hash_equals($this->csrfToken(), $token);
    }

    public function isUnlocked(): bool
    {
        return !Config::get()->gateEnabled() || ($_SESSION['unlocked'] ?? false) === true;
    }

    public function unlock(string $password): bool
    {
        if (!Config::get()->gateMatches($password)) {
            return false;
        }
        session_regenerate_id(true);
        $_SESSION['unlocked'] = true;
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));

        return true;
    }

    public function lock(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    /**
     * Store a connection descriptor and return its id.
     *
     * @param array<string,mixed> $descriptor
     */
    public function addConnection(array $descriptor): string
    {
        $id = bin2hex(random_bytes(8));
        $descriptor['id'] = $id;
        $descriptor['opened'] = time();
        $_SESSION['connections'][$id] = $descriptor;

        return $id;
    }

    public function removeConnection(string $id): void
    {
        unset($_SESSION['connections'][$id], $this->live[$id]);
    }

    /** @return array<string,array<string,mixed>> */
    public function connections(): array
    {
        return $_SESSION['connections'] ?? [];
    }

    /** @return array<string,mixed>|null */
    public function connection(string $id): ?array
    {
        return $_SESSION['connections'][$id] ?? null;
    }

    /**
     * Public, credential-free view of a connection, for the UI.
     *
     * @return array<string,mixed>
     */
    public static function describe(array $descriptor): array
    {
        return [
            'id' => $descriptor['id'] ?? '',
            'protocol' => $descriptor['protocol'] ?? '',
            'label' => $descriptor['label'] ?? '',
            'host' => $descriptor['host'] ?? '',
            'port' => $descriptor['port'] ?? null,
            'username' => $descriptor['username'] ?? '',
            'name' => $descriptor['name'] ?? '',
            'home' => $descriptor['home'] ?? '/',
            'capabilities' => $descriptor['capabilities'] ?? [],
            'opened' => $descriptor['opened'] ?? null,
        ];
    }

    /**
     * Resolve a channel id to a connected channel.
     *
     * `local` is the reserved id for the host filesystem.
     */
    public function channel(string $id): Channel
    {
        if (isset($this->live[$id])) {
            return $this->live[$id];
        }

        $channel = $id === 'local' ? $this->localChannel() : $this->remoteChannel($id);
        $channel->connect();

        return $this->live[$id] = $channel;
    }

    private function localChannel(): Channel
    {
        $config = Config::get();
        if (!$config->bool('host_enabled')) {
            throw new ChannelException(
                'The host filesystem is switched off on this deployment.',
                'Set host_enabled to true in config.php to browse it.',
                403,
            );
        }

        return new LocalChannel($config->hostRoot(), $config->string('host_start', '/'));
    }

    private function remoteChannel(string $id): Channel
    {
        $descriptor = $this->connection($id);
        if ($descriptor === null) {
            throw new ChannelException(
                'That connection is no longer open.',
                'Sessions end when the browser closes. Connect again to continue.',
                410,
            );
        }

        return self::build($descriptor);
    }

    /** @param array<string,mixed> $d */
    public static function build(array $d): Channel
    {
        $timeout = Config::get()->int('timeout');
        $protocol = (string) ($d['protocol'] ?? '');
        $start = isset($d['start']) && is_string($d['start']) && $d['start'] !== '' ? $d['start'] : null;

        return match ($protocol) {
            'sftp' => new SftpChannel(
                host: (string) $d['host'],
                port: (int) ($d['port'] ?: 22),
                username: (string) $d['username'],
                password: (string) ($d['password'] ?? ''),
                privateKey: isset($d['privateKey']) && $d['privateKey'] !== '' ? (string) $d['privateKey'] : null,
                passphrase: (string) ($d['passphrase'] ?? ''),
                startPath: $start,
                timeout: $timeout,
            ),
            'ftp', 'ftps' => new FtpChannel(
                host: (string) $d['host'],
                port: (int) ($d['port'] ?: ($protocol === 'ftps' && ($d['security'] ?? '') === 'implicit' ? 990 : 21)),
                username: (string) ($d['username'] ?: 'anonymous'),
                password: (string) ($d['password'] ?? ''),
                security: $protocol === 'ftps'
                    ? (($d['security'] ?? 'explicit') === 'implicit' ? FtpClient::SEC_IMPLICIT : FtpClient::SEC_EXPLICIT)
                    : FtpClient::SEC_NONE,
                passive: ($d['passive'] ?? true) !== false,
                verifyPeer: ($d['verifyPeer'] ?? true) !== false,
                startPath: $start,
                timeout: $timeout,
            ),
            'webdav' => new WebdavChannel(
                url: (string) $d['url'],
                port: ($d['port'] ?? 0) > 0 ? (int) $d['port'] : null,
                username: (string) ($d['username'] ?? ''),
                password: (string) ($d['password'] ?? ''),
                verifyPeer: ($d['verifyPeer'] ?? true) !== false,
                startPath: $start,
                timeout: max($timeout, 30),
            ),
            default => throw new ChannelException(
                'Unknown protocol "' . $protocol . '".',
                'Hexgate speaks SFTP, FTP, FTPS and WebDAV.',
                400,
            ),
        };
    }
}
