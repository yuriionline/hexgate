<?php

declare(strict_types=1);

namespace Hexgate\Channel;

use Hexgate\Support\Path;
use phpseclib3\Crypt\Common\AsymmetricKey;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\NoSupportedAlgorithmsException;
use phpseclib3\Net\SFTP;

/**
 * SSH file transfer, via phpseclib (pure PHP, no ext-ssh2 required).
 */
final class SftpChannel implements Channel
{
    private ?SFTP $sftp = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        private readonly string $password = '',
        private readonly ?string $privateKey = null,
        private readonly string $passphrase = '',
        private readonly ?string $startPath = null,
        private readonly int $timeout = 20,
    ) {
    }

    public function connect(): void
    {
        if ($this->sftp instanceof SFTP && $this->sftp->isConnected()) {
            return;
        }

        // Parsed before the connection is attempted: a bad key is the operator's
        // typo, not a network fault, and must not be reported as one.
        $credentials = $this->credentials();

        $sftp = new SFTP($this->host, $this->port, $this->timeout);
        $sftp->setPreferredAlgorithms(['hostkey' => null]);

        try {
            $ok = $sftp->login($this->username, ...$credentials);
        } catch (NoSupportedAlgorithmsException $e) {
            throw new ChannelException(
                'No shared encryption algorithm with that SSH server.',
                'The server may only offer ciphers this PHP build cannot do.',
                502,
                $e,
            );
        } catch (ChannelException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ChannelException(
                'Could not reach ' . $this->host . ' on port ' . $this->port . '.',
                $this->firstLine($e->getMessage()),
                502,
                $e,
            );
        }

        if ($ok !== true) {
            throw new ChannelException(
                'The SSH server rejected those credentials.',
                $this->privateKey !== null
                    ? 'Check the key matches an entry in the account\'s authorized_keys, and that the passphrase is right.'
                    : 'Check the username and password. Some servers also require a key.',
                401,
            );
        }

        $this->sftp = $sftp;
    }

    /** @return list<AsymmetricKey|string> */
    private function credentials(): array
    {
        if ($this->privateKey === null || trim($this->privateKey) === '') {
            return [$this->password];
        }

        try {
            $key = PublicKeyLoader::load(trim($this->privateKey), $this->passphrase);
        } catch (\Throwable $e) {
            throw new ChannelException(
                'That private key could not be read.',
                'It may be in an unsupported format, or the passphrase is wrong. OpenSSH, PKCS#1 and PKCS#8 keys are supported.',
                400,
                $e,
            );
        }

        // Some servers want key *and* password (keyboard-interactive second factor).
        return $this->password !== '' ? [$key, $this->password] : [$key];
    }

    private function firstLine(string $message): string
    {
        $line = trim(strtok($message, "\n") ?: $message);

        return mb_strlen($line) > 160 ? mb_substr($line, 0, 157) . '...' : $line;
    }

    private function client(): SFTP
    {
        if (!$this->sftp instanceof SFTP) {
            $this->connect();
        }

        /** @var SFTP */
        return $this->sftp;
    }

    public function disconnect(): void
    {
        $this->sftp?->disconnect();
        $this->sftp = null;
    }

    public function protocol(): string
    {
        return 'sftp';
    }

    public function label(): string
    {
        return $this->username . '@' . $this->host;
    }

    public function capabilities(): array
    {
        return [
            self::CAP_CHMOD, self::CAP_SYMLINK, self::CAP_OWNER,
            self::CAP_MOVE, self::CAP_TOUCH, self::CAP_RAW,
        ];
    }

    public function home(): string
    {
        if ($this->startPath !== null && $this->startPath !== '') {
            return Path::normalize($this->startPath);
        }
        $pwd = $this->client()->pwd();

        return $pwd === false ? '/' : Path::normalize($pwd);
    }

    public function list(string $path): array
    {
        $path = Path::normalize($path);
        $raw = $this->client()->rawlist($path);

        if ($raw === false) {
            throw new ChannelException(
                'Could not list ' . $path . '.',
                'The folder is gone, or the account cannot read it.',
                404,
            );
        }

        $out = [];
        foreach ($raw as $name => $meta) {
            $name = (string) $name;
            if ($name === '.' || $name === '..') {
                continue;
            }
            $type = $meta['type'] ?? NET_SFTP_TYPE_REGULAR;
            $isLink = $type === NET_SFTP_TYPE_SYMLINK;
            $mode = isset($meta['mode']) ? ((int) $meta['mode'] & 0o7777) : null;
            $isDir = $type === NET_SFTP_TYPE_DIRECTORY;

            if ($isLink) {
                // Resolve so the row behaves like what it points at.
                $isDir = $this->client()->is_dir(Path::join($path, $name));
            }

            $out[] = new Entry(
                name: $name,
                path: Path::join($path, $name),
                isDir: $isDir,
                size: $isDir ? 0 : (int) ($meta['size'] ?? 0),
                mtime: isset($meta['mtime']) ? (int) $meta['mtime'] : null,
                mode: $mode,
                owner: isset($meta['uid']) ? (string) $meta['uid'] : null,
                group: isset($meta['gid']) ? (string) $meta['gid'] : null,
                isLink: $isLink,
            );
        }

        return $out;
    }

    public function stat(string $path): ?Entry
    {
        $path = Path::normalize($path);
        if ($path === '/') {
            return new Entry('/', '/', true);
        }
        $meta = $this->client()->stat($path);
        if ($meta === false) {
            return null;
        }
        $isDir = ($meta['type'] ?? null) === NET_SFTP_TYPE_DIRECTORY;

        return new Entry(
            name: Path::basename($path),
            path: $path,
            isDir: $isDir,
            size: $isDir ? 0 : (int) ($meta['size'] ?? 0),
            mtime: isset($meta['mtime']) ? (int) $meta['mtime'] : null,
            mode: isset($meta['mode']) ? ((int) $meta['mode'] & 0o7777) : null,
            owner: isset($meta['uid']) ? (string) $meta['uid'] : null,
            group: isset($meta['gid']) ? (string) $meta['gid'] : null,
        );
    }

    public function exists(string $path): bool
    {
        return $this->client()->file_exists(Path::normalize($path));
    }

    public function makeDirectory(string $path): void
    {
        if ($this->client()->mkdir(Path::normalize($path), -1, true) === false) {
            throw new ChannelException(
                'Could not create that folder.',
                'The account may not have write access to ' . Path::parent($path) . '.',
                403,
            );
        }
    }

    public function touch(string $path): void
    {
        if ($this->client()->touch(Path::normalize($path)) === false) {
            throw new ChannelException('Could not create that file.', Path::parent($path) . ' is not writable.', 403);
        }
    }

    public function delete(string $path, bool $isDir): void
    {
        if ($this->client()->delete(Path::normalize($path), true) === false) {
            throw new ChannelException(
                'Could not delete ' . Path::basename($path) . '.',
                'Permission denied by the SSH server.',
                403,
            );
        }
    }

    public function rename(string $from, string $to): void
    {
        $to = Path::normalize($to);
        if ($this->client()->file_exists($to)) {
            throw new ChannelException('Something with that name is already here.', Path::basename($to), 409);
        }
        if ($this->client()->rename(Path::normalize($from), $to) === false) {
            throw new ChannelException(
                'Could not rename ' . Path::basename($from) . '.',
                'Permission denied by the SSH server.',
                403,
            );
        }
    }

    public function chmod(string $path, int $mode, bool $recursive = false): void
    {
        $path = Path::normalize($path);
        if ($this->client()->chmod($mode, $path, $recursive) === false) {
            throw new ChannelException(
                'Could not change permissions on ' . Path::basename($path) . '.',
                'Only the file owner or root may do this.',
                403,
            );
        }
    }

    public function read(string $path): string
    {
        $data = $this->client()->get(Path::normalize($path));
        if ($data === false) {
            throw new ChannelException('Could not read ' . Path::basename($path) . '.', 'Permission denied.', 403);
        }

        return is_string($data) ? $data : '';
    }

    public function write(string $path, string $contents): void
    {
        if ($this->client()->put(Path::normalize($path), $contents) === false) {
            throw new ChannelException(
                'Could not save ' . Path::basename($path) . '.',
                'The remote file is read-only for this account.',
                403,
            );
        }
    }

    public function readTo(string $path, $stream): void
    {
        // phpseclib fstat()s a destination resource to support resume. Streams
        // such as php://output have no stat metadata, which emits a warning and
        // breaks a browser download under Hexgate's strict error handler. Its
        // callback mode streams the same packets without assuming a real file.
        $ok = $this->client()->get(
            Path::normalize($path),
            static function (string $chunk) use ($stream): void {
                $offset = 0;
                $length = strlen($chunk);

                while ($offset < $length) {
                    $written = fwrite($stream, substr($chunk, $offset));
                    if ($written === false || $written === 0) {
                        throw new ChannelException(
                            'The download stream closed before the file was complete.',
                            'The browser may have cancelled the download.',
                            499,
                        );
                    }
                    $offset += $written;
                }
            },
        );
        if ($ok === false) {
            throw new ChannelException('Could not download ' . Path::basename($path) . '.', 'Permission denied.', 403);
        }
    }

    public function writeFrom(string $path, $stream, ?int $size = null): void
    {
        // phpseclib detects a stream resource on its own and reads it in
        // packet-sized chunks; passing a SOURCE_* mode here would make it treat
        // the handle as a string instead.
        $ok = $this->client()->put(Path::normalize($path), $stream);
        if ($ok === false) {
            throw new ChannelException(
                'Could not upload ' . Path::basename($path) . '.',
                Path::parent($path) . ' is not writable by this account.',
                403,
            );
        }
    }

    public function usage(string $path): ?array
    {
        // statvfs@openssh.com is optional. phpseclib throws when the server did
        // not advertise it; absence means "usage unknown", not a broken pane.
        try {
            $stat = $this->client()->statvfs(Path::normalize($path));
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($stat) || !isset($stat['f_blocks'], $stat['f_frsize'])) {
            return null;
        }
        $unit = (int) $stat['f_frsize'];

        return [
            'total' => (int) $stat['f_blocks'] * $unit,
            'free' => (int) ($stat['f_bavail'] ?? 0) * $unit,
        ];
    }
}
