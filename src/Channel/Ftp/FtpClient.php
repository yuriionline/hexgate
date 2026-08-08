<?php

declare(strict_types=1);

namespace Hexgate\Channel\Ftp;

use Hexgate\Channel\ChannelException;

/**
 * A raw-socket FTP/FTPS client.
 *
 * ext-ftp is absent on a lot of shared hosting and on most minimal Docker PHP
 * images, so Hexgate speaks the protocol itself over stream sockets. That also
 * buys us MLSD, explicit AUTH TLS, and control over the data-connection reuse
 * that ext-ftp hides.
 */
final class FtpClient
{
    public const SEC_NONE = 'none';
    public const SEC_EXPLICIT = 'explicit';   // plain connect, then AUTH TLS
    public const SEC_IMPLICIT = 'implicit';   // TLS from byte zero, usually :990

    /** @var resource|null */
    private $control;

    private bool $passive = true;
    private bool $utf8 = false;
    private bool $secured = false;

    /** @var list<string> Server FEAT capabilities, upper-cased. */
    private array $features = [];

    private string $welcome = '';
    private string $lastReply = '';

    public function __construct(
        private readonly string $host,
        private readonly int $port = 21,
        private readonly string $security = self::SEC_NONE,
        private readonly bool $verifyPeer = true,
        private readonly int $timeout = 20,
    ) {
    }

    public function isConnected(): bool
    {
        return is_resource($this->control) && !feof($this->control);
    }

    public function setPassive(bool $passive): void
    {
        $this->passive = $passive;
    }

    public function welcome(): string
    {
        return $this->welcome;
    }

    /** @return list<string> */
    public function features(): array
    {
        return $this->features;
    }

    public function supports(string $feature): bool
    {
        $feature = strtoupper($feature);
        foreach ($this->features as $line) {
            if ($line === $feature || str_starts_with($line, $feature . ' ')) {
                return true;
            }
        }

        return false;
    }

    public function isSecured(): bool
    {
        return $this->secured;
    }

    private function context(): mixed
    {
        return stream_context_create(['ssl' => [
            'verify_peer' => $this->verifyPeer,
            'verify_peer_name' => $this->verifyPeer,
            'allow_self_signed' => !$this->verifyPeer,
            'SNI_enabled' => true,
            'peer_name' => $this->host,
        ]]);
    }

    public function connect(string $username, string $password): void
    {
        $scheme = $this->security === self::SEC_IMPLICIT ? 'ssl://' : 'tcp://';
        $errno = 0;
        $error = '';

        $socket = @stream_socket_client(
            $scheme . $this->host . ':' . $this->port,
            $errno,
            $error,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $this->context(),
        );

        if ($socket === false) {
            throw new ChannelException(
                'Could not reach ' . $this->host . ' on port ' . $this->port . '.',
                $error !== '' ? $error : 'The host refused the connection or is unreachable.',
                502,
            );
        }

        $this->control = $socket;
        stream_set_timeout($this->control, $this->timeout);
        $this->secured = $this->security === self::SEC_IMPLICIT;

        $hello = $this->readReply();
        if ($hello['code'] >= 400) {
            throw new ChannelException('The FTP server refused the connection.', $hello['text'], 502);
        }
        $this->welcome = $hello['text'];

        if ($this->security === self::SEC_EXPLICIT) {
            $this->startTls();
        }

        $this->login($username, $password);
        $this->loadFeatures();

        if ($this->supports('UTF8')) {
            $this->utf8 = $this->send('OPTS UTF8 ON')['code'] < 300;
        }

        if ($this->secured) {
            // Protect the data channel too. Without PROT P the listing and file
            // bytes would cross the wire in the clear despite the TLS login.
            $this->send('PBSZ 0');
            $prot = $this->send('PROT P');
            if ($prot['code'] >= 300) {
                throw new ChannelException(
                    'The server accepted TLS for the login but refused to encrypt the data channel.',
                    'Turn off TLS for this connection only if you accept plaintext transfers.',
                    502,
                );
            }
        }
    }

    private function startTls(): void
    {
        $reply = $this->send('AUTH TLS');
        if ($reply['code'] >= 300) {
            $reply = $this->send('AUTH SSL');
        }
        if ($reply['code'] >= 300) {
            throw new ChannelException(
                'This server does not offer explicit TLS.',
                'Try "None" for an unencrypted connection, or "Implicit" on port 990.',
                502,
            );
        }

        $ok = @stream_socket_enable_crypto(
            $this->control,
            true,
            STREAM_CRYPTO_METHOD_TLS_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        );

        if ($ok !== true) {
            throw new ChannelException(
                'The TLS handshake failed.',
                'If the server uses a self-signed certificate, disable certificate verification for this connection.',
                502,
            );
        }
        $this->secured = true;
    }

    private function login(string $username, string $password): void
    {
        $user = $this->send('USER ' . $username);

        if ($user['code'] === 331) {
            $pass = $this->send('PASS ' . $password);
            if ($pass['code'] >= 300) {
                throw new ChannelException(
                    'The FTP server rejected those credentials.',
                    $this->cleanReply($pass['text']),
                    401,
                );
            }

            return;
        }

        if ($user['code'] >= 300) {
            throw new ChannelException(
                'The FTP server rejected that username.',
                $this->cleanReply($user['text']),
                401,
            );
        }
    }

    private function loadFeatures(): void
    {
        $reply = $this->send('FEAT');
        if ($reply['code'] !== 211) {
            return;
        }
        $lines = explode("\n", $reply['text']);
        array_shift($lines);
        foreach ($lines as $line) {
            $line = strtoupper(trim($line));
            if ($line === '' || str_starts_with($line, '211')) {
                continue;
            }
            $this->features[] = $line;
        }
    }

    private function cleanReply(string $text): string
    {
        $text = trim(preg_replace('/^\d{3}[- ]/m', '', $text) ?? $text);
        $text = trim(str_replace(["\r", "\n"], ' ', $text));

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 197) . '...' : $text;
    }

    public function disconnect(): void
    {
        if ($this->isConnected()) {
            @fwrite($this->control, "QUIT\r\n");
            @fclose($this->control);
        }
        $this->control = null;
    }

    /** @return array{code:int,text:string} */
    public function send(string $command): array
    {
        if (!$this->isConnected()) {
            throw new ChannelException('The FTP connection dropped.', 'Reconnect and try again.', 502);
        }

        $wire = $this->utf8 ? $command : mb_convert_encoding($command, 'ISO-8859-1', 'UTF-8');
        @fwrite($this->control, $wire . "\r\n");

        return $this->readReply();
    }

    /** @return array{code:int,text:string} */
    private function readReply(): array
    {
        $text = '';
        $code = 0;
        $multiline = false;
        $marker = '';

        while (true) {
            $line = @fgets($this->control, 8192);
            if ($line === false) {
                $meta = is_resource($this->control) ? stream_get_meta_data($this->control) : ['timed_out' => false];
                throw new ChannelException(
                    ($meta['timed_out'] ?? false)
                        ? 'The FTP server stopped responding.'
                        : 'The FTP connection closed unexpectedly.',
                    'The server may have an idle timeout. Reconnect and try again.',
                    502,
                );
            }
            $text .= $line;

            if (!$multiline && preg_match('/^(\d{3})-/', $line, $m) === 1) {
                $multiline = true;
                $marker = $m[1] . ' ';
                $code = (int) $m[1];
                continue;
            }
            if ($multiline) {
                if (str_starts_with($line, $marker)) {
                    break;
                }
                continue;
            }
            if (preg_match('/^(\d{3}) /', $line, $m) === 1) {
                $code = (int) $m[1];
                break;
            }
        }

        $this->lastReply = $text;

        return ['code' => $code, 'text' => rtrim($text, "\r\n")];
    }

    public function lastReply(): string
    {
        return $this->cleanReply($this->lastReply);
    }

    /**
     * Open a data connection, honouring passive/active and mirroring the
     * control channel's TLS session where the server supports it.
     *
     * @return resource
     */
    private function openData(string $command)
    {
        if ($this->passive) {
            $socket = $this->openPassive();
            $listener = null;
        } else {
            // In active mode PORT only tells the server where to connect. The
            // server does not open that connection until LIST / RETR / STOR is
            // sent, so accepting before the command deadlocks both sides.
            $listener = $this->openActiveListener();
            $socket = null;
        }

        $reply = $this->send($command);
        if ($reply['code'] >= 300) {
            if (is_resource($socket)) {
                @fclose($socket);
            }
            if (is_resource($listener)) {
                @fclose($listener);
            }
            throw new ChannelException(
                'The server refused the transfer.',
                $this->cleanReply($reply['text']),
                $reply['code'] === 550 ? 404 : 502,
            );
        }

        if (is_resource($listener)) {
            $socket = $this->acceptActive($listener);
        }

        if ($this->secured) {
            $this->secureDataSocket($socket);
        }

        return $socket;
    }

    /** @param resource $socket */
    private function secureDataSocket($socket): void
    {
        $ok = @stream_socket_enable_crypto(
            $socket,
            true,
            STREAM_CRYPTO_METHOD_TLS_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        );
        if ($ok !== true) {
            @fclose($socket);
            throw new ChannelException(
                'The encrypted data connection could not be established.',
                'Some servers require TLS session resumption that PHP cannot perform. Try passive mode, or plain FTP.',
                502,
            );
        }
    }

    /** @return resource */
    private function openPassive()
    {
        $host = null;
        $port = null;

        // EPSV first: it is IPv6-safe and avoids NAT-mangled PASV addresses.
        $epsv = $this->send('EPSV');
        if ($epsv['code'] === 229 && preg_match('/\((.)\1\1(\d+)\1\)/', $epsv['text'], $m) === 1) {
            $host = $this->host;
            $port = (int) $m[2];
        } else {
            $pasv = $this->send('PASV');
            if ($pasv['code'] !== 227 || preg_match('/(\d+),(\d+),(\d+),(\d+),(\d+),(\d+)/', $pasv['text'], $m) !== 1) {
                throw new ChannelException(
                    'The server would not open a passive data connection.',
                    $this->cleanReply($pasv['text']),
                    502,
                );
            }
            $advertised = "$m[1].$m[2].$m[3].$m[4]";
            $port = ((int) $m[5] << 8) + (int) $m[6];

            // Servers behind NAT often advertise a private address. The control
            // channel's peer is the address that actually works.
            $host = $this->isPrivate($advertised) && !$this->isPrivate($this->host)
                ? $this->host
                : $advertised;
        }

        $errno = 0;
        $error = '';
        $socket = @stream_socket_client(
            'tcp://' . $host . ':' . $port,
            $errno,
            $error,
            $this->timeout,
            STREAM_CLIENT_CONNECT,
            $this->context(),
        );

        if ($socket === false) {
            throw new ChannelException(
                'The passive data connection was blocked.',
                'A firewall is likely closing port ' . $port . '. Try active mode.',
                502,
            );
        }
        stream_set_timeout($socket, $this->timeout);

        return $socket;
    }

    /** Advertise and return the listener the server will connect to. @return resource */
    private function openActiveListener()
    {
        $localIp = $this->localAddress();
        $listen = @stream_socket_server('tcp://0.0.0.0:0', $errno, $error);
        if ($listen === false) {
            throw new ChannelException('Could not open a local port for active mode.', $error, 500);
        }

        $name = stream_socket_get_name($listen, false);
        $port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);

        $reply = $this->send(sprintf(
            'PORT %s,%d,%d',
            str_replace('.', ',', $localIp),
            $port >> 8,
            $port & 0xFF,
        ));

        if ($reply['code'] >= 300) {
            @fclose($listen);
            throw new ChannelException(
                'The server refused active mode.',
                'Switch this connection to passive mode.',
                502,
            );
        }

        return $listen;
    }

    /** @param resource $listen @return resource */
    private function acceptActive($listen)
    {
        $socket = @stream_socket_accept($listen, $this->timeout);
        @fclose($listen);

        if ($socket === false) {
            throw new ChannelException(
                'The server never connected back for active mode.',
                'Your firewall or NAT is blocking the inbound connection. Use passive mode.',
                502,
            );
        }
        stream_set_timeout($socket, $this->timeout);

        return $socket;
    }

    private function localAddress(): string
    {
        $name = stream_socket_get_name($this->control, false);
        $ip = substr((string) $name, 0, (int) strrpos((string) $name, ':'));

        return trim($ip, '[]') ?: '127.0.0.1';
    }

    private function isPrivate(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) === false;
    }

    /** Run a data command and return everything the server sent. */
    public function fetch(string $command, bool $binary = false): string
    {
        $this->setType($binary);
        $socket = $this->openData($command);
        $body = stream_get_contents($socket) ?: '';
        fclose($socket);
        $this->finishTransfer();

        return $body;
    }

    /** Stream a RETR straight into an open stream. */
    public function download(string $path, $out): void
    {
        $this->setType(true);
        $socket = $this->openData('RETR ' . $this->encode($path));
        stream_copy_to_stream($socket, $out);
        fclose($socket);
        $this->finishTransfer();
    }

    /** Stream STOR from an open stream. */
    public function upload(string $path, $in): void
    {
        $this->setType(true);
        $socket = $this->openData('STOR ' . $this->encode($path));
        stream_copy_to_stream($in, $socket);
        fclose($socket);
        $this->finishTransfer();
    }

    private function finishTransfer(): void
    {
        $reply = $this->readReply();
        if ($reply['code'] >= 400) {
            throw new ChannelException('The transfer did not complete.', $this->cleanReply($reply['text']), 502);
        }
    }

    private function setType(bool $binary): void
    {
        $this->send($binary ? 'TYPE I' : 'TYPE A');
    }

    /** Paths go out in the control channel's encoding. */
    public function encode(string $path): string
    {
        return $path;
    }

    public function utf8(): bool
    {
        return $this->utf8;
    }
}
