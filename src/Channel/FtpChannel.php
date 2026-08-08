<?php

declare(strict_types=1);

namespace Hexgate\Channel;

use Hexgate\Channel\Ftp\FtpClient;
use Hexgate\Channel\Ftp\ListParser;
use Hexgate\Support\Path;

/**
 * FTP and FTPS, on top of the raw-socket client.
 */
final class FtpChannel implements Channel
{
    private ?FtpClient $client = null;

    /** @var array<string,list<Entry>> Per-request listing memo; a move needs several stats. */
    private array $memo = [];

    /**
     * Did any listing come back with Unix permission bits?
     *
     * FEAT is not a reliable answer for SITE CHMOD: hardly any server
     * advertises it even when it works, so trusting FEAT alone greys out the
     * Permissions command on most real hosts. A Unix-style listing is the
     * better signal — it means a POSIX filesystem is behind the server.
     */
    private bool $sawUnixModes = false;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $username,
        private readonly string $password,
        private readonly string $security = FtpClient::SEC_NONE,
        private readonly bool $passive = true,
        private readonly bool $verifyPeer = true,
        private readonly ?string $startPath = null,
        private readonly int $timeout = 20,
    ) {
    }

    public function connect(): void
    {
        if ($this->client?->isConnected()) {
            return;
        }

        $client = new FtpClient($this->host, $this->port, $this->security, $this->verifyPeer, $this->timeout);
        $client->setPassive($this->passive);
        $client->connect($this->username, $this->password);
        $this->client = $client;
    }

    private function client(): FtpClient
    {
        if (!$this->client?->isConnected()) {
            $this->connect();
        }

        /** @var FtpClient */
        return $this->client;
    }

    public function disconnect(): void
    {
        $this->client?->disconnect();
        $this->client = null;
    }

    public function protocol(): string
    {
        return $this->security === FtpClient::SEC_NONE ? 'ftp' : 'ftps';
    }

    public function label(): string
    {
        return $this->username . '@' . $this->host;
    }

    public function capabilities(): array
    {
        $caps = [self::CAP_MOVE, self::CAP_RAW];

        if ($this->sawUnixModes || $this->client?->supports('SITE CHMOD') === true) {
            $caps[] = self::CAP_CHMOD;
            $caps[] = self::CAP_OWNER;
        }

        return $caps;
    }

    public function home(): string
    {
        if ($this->startPath !== null && $this->startPath !== '') {
            return Path::normalize($this->startPath);
        }

        $reply = $this->client()->send('PWD');
        if (preg_match('/"(.*)"/', $reply['text'], $m) === 1) {
            return Path::normalize(str_replace('""', '"', $m[1]));
        }

        return '/';
    }

    public function list(string $path): array
    {
        $path = Path::normalize($path);
        if (isset($this->memo[$path])) {
            return $this->memo[$path];
        }

        $client = $this->client();
        $this->cwd($path);

        if ($client->supports('MLSD')) {
            $body = $client->fetch('MLSD');
            $entries = ListParser::mlsd($body, $path);
            if ($entries !== [] || trim($body) === '') {
                return $this->memo[$path] = $this->decode($entries, $client->utf8());
            }
        }

        $entries = ListParser::list($client->fetch('LIST -a'), $path);
        if ($entries === []) {
            $entries = ListParser::list($client->fetch('LIST'), $path);
        }

        return $this->memo[$path] = $this->decode($entries, $client->utf8());
    }

    /**
     * Servers that never negotiated UTF-8 send latin1 filenames. Anything that
     * is already valid UTF-8 is left alone.
     *
     * @param list<Entry> $entries
     *
     * @return list<Entry>
     */
    private function decode(array $entries, bool $utf8): array
    {
        foreach ($entries as $entry) {
            if ($entry->mode !== null) {
                $this->sawUnixModes = true;
                break;
            }
        }

        if ($utf8) {
            return $entries;
        }

        $out = [];
        foreach ($entries as $entry) {
            if (mb_check_encoding($entry->name, 'UTF-8')) {
                $out[] = $entry;
                continue;
            }
            $name = mb_convert_encoding($entry->name, 'UTF-8', 'ISO-8859-1');
            $out[] = new Entry(
                name: $name,
                path: Path::join(Path::parent($entry->path), $name),
                isDir: $entry->isDir,
                size: $entry->size,
                mtime: $entry->mtime,
                mode: $entry->mode,
                owner: $entry->owner,
                group: $entry->group,
                isLink: $entry->isLink,
                target: $entry->target,
            );
        }

        return $out;
    }

    private function cwd(string $path): void
    {
        $reply = $this->client()->send('CWD ' . $path);
        if ($reply['code'] >= 300) {
            throw new ChannelException(
                'Could not open ' . $path . '.',
                $this->client()->lastReply(),
                404,
            );
        }
    }

    public function stat(string $path): ?Entry
    {
        $path = Path::normalize($path);
        if ($path === '/') {
            return new Entry('/', '/', true);
        }

        $name = Path::basename($path);
        foreach ($this->list(Path::parent($path)) as $entry) {
            if ($entry->name === $name) {
                return $entry;
            }
        }

        return null;
    }

    public function exists(string $path): bool
    {
        return $this->stat($path) !== null;
    }

    public function makeDirectory(string $path): void
    {
        $reply = $this->client()->send('MKD ' . Path::normalize($path));
        if ($reply['code'] >= 300) {
            throw new ChannelException(
                'Could not create that folder.',
                $this->client()->lastReply(),
                403,
            );
        }
        unset($this->memo[Path::parent($path)]);
    }

    public function touch(string $path): void
    {
        $empty = fopen('php://temp', 'r+b');
        $this->writeFrom($path, $empty, 0);
        fclose($empty);
    }

    public function delete(string $path, bool $isDir): void
    {
        $path = Path::normalize($path);

        if (!$isDir) {
            $reply = $this->client()->send('DELE ' . $path);
            if ($reply['code'] >= 300) {
                throw new ChannelException(
                    'Could not delete ' . Path::basename($path) . '.',
                    $this->client()->lastReply(),
                    403,
                );
            }
            unset($this->memo[Path::parent($path)]);

            return;
        }

        foreach ($this->list($path) as $child) {
            $this->delete($child->path, $child->isDir && !$child->isLink);
        }
        unset($this->memo[$path]);

        $reply = $this->client()->send('RMD ' . $path);
        if ($reply['code'] >= 300) {
            throw new ChannelException(
                'Could not delete the folder ' . Path::basename($path) . '.',
                $this->client()->lastReply(),
                403,
            );
        }
        unset($this->memo[Path::parent($path)]);
    }

    public function rename(string $from, string $to): void
    {
        $client = $this->client();
        $rnfr = $client->send('RNFR ' . Path::normalize($from));
        if ($rnfr['code'] >= 400) {
            throw new ChannelException(
                'Could not rename ' . Path::basename($from) . '.',
                $client->lastReply(),
                404,
            );
        }
        $rnto = $client->send('RNTO ' . Path::normalize($to));
        if ($rnto['code'] >= 300) {
            throw new ChannelException(
                'Could not rename ' . Path::basename($from) . '.',
                $client->lastReply(),
                403,
            );
        }
        $this->memo = [];
    }

    public function chmod(string $path, int $mode, bool $recursive = false): void
    {
        $path = Path::normalize($path);
        $reply = $this->client()->send(sprintf('SITE CHMOD %04o %s', $mode & 0o7777, $path));

        if ($reply['code'] >= 300) {
            throw new ChannelException(
                'This FTP server does not allow changing permissions.',
                'SITE CHMOD was refused: ' . $this->client()->lastReply(),
                403,
            );
        }

        if ($recursive) {
            $entry = $this->stat($path);
            if ($entry !== null && $entry->isDir) {
                foreach ($this->list($path) as $child) {
                    $this->chmod($child->path, $mode, true);
                }
            }
        }

        $this->memo = [];
    }

    public function read(string $path): string
    {
        $buffer = fopen('php://temp', 'r+b');
        $this->readTo($path, $buffer);
        rewind($buffer);
        $data = stream_get_contents($buffer) ?: '';
        fclose($buffer);

        return $data;
    }

    public function write(string $path, string $contents): void
    {
        $buffer = fopen('php://temp', 'r+b');
        fwrite($buffer, $contents);
        rewind($buffer);
        $this->writeFrom($path, $buffer, strlen($contents));
        fclose($buffer);
    }

    public function readTo(string $path, $stream): void
    {
        $this->client()->download(Path::normalize($path), $stream);
    }

    public function writeFrom(string $path, $stream, ?int $size = null): void
    {
        $this->client()->upload(Path::normalize($path), $stream);
        unset($this->memo[Path::parent($path)]);
    }

    public function usage(string $path): ?array
    {
        return null;
    }
}
