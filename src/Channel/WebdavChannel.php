<?php

declare(strict_types=1);

namespace Hexgate\Channel;

use Hexgate\Support\Path;

/**
 * WebDAV over cURL. Speaks PROPFIND/MKCOL/MOVE/COPY, and works against
 * Nextcloud, ownCloud, Apache mod_dav, IIS and rclone's serve dav.
 */
final class WebdavChannel implements Channel
{
    /** Base URL with no trailing slash, e.g. https://host/remote.php/dav/files/me */
    private string $base;

    private string $basePath;

    public function __construct(
        string $url,
        private readonly string $username = '',
        private readonly string $password = '',
        private readonly bool $verifyPeer = true,
        private readonly ?string $startPath = null,
        private readonly int $timeout = 30,
        // Appended, never inserted: positional callers keep their meaning.
        ?int $port = null,
    ) {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        if ($port !== null) {
            if ($port < 1 || $port > 65535) {
                throw new ChannelException('That port is not valid.', 'Enter a number from 1 to 65535.', 400);
            }
            $url = (string) preg_replace_callback(
                '~^(https?://)((?:[^@/?#]+@)?)(\[[^\]]+\]|[^:/?#]+)(?::\d+)?~i',
                static fn (array $match): string => $match[1] . $match[2] . $match[3] . ':' . $port,
                $url,
                1,
            );
        }
        $this->base = rtrim($url, '/');

        $parsed = parse_url($this->base);
        if ($parsed === false || !isset($parsed['host'])) {
            throw new ChannelException(
                'That does not look like a WebDAV address.',
                'Use the full URL, for example https://cloud.example.com/remote.php/dav/files/you',
                400,
            );
        }
        $this->basePath = rtrim($parsed['path'] ?? '', '/');
    }

    public function connect(): void
    {
        // A depth-0 PROPFIND on the root is the cheapest way to prove the URL,
        // the credentials and the DAV support all at once.
        $response = $this->request('PROPFIND', '/', [
            'Depth: 0',
            'Content-Type: application/xml; charset=utf-8',
        ], self::PROPFIND_BODY);

        if ($response['status'] === 401 || $response['status'] === 403) {
            throw new ChannelException(
                'The WebDAV server rejected those credentials.',
                'Nextcloud and ownCloud need an app password here, not your login password.',
                401,
            );
        }
        if ($response['status'] === 405 || $response['status'] === 501) {
            throw new ChannelException(
                'That URL answers, but does not speak WebDAV.',
                'Check you are using the DAV endpoint. Nextcloud uses /remote.php/dav/files/<user>.',
                502,
            );
        }
        if ($response['status'] >= 400 || $response['status'] === 0) {
            throw new ChannelException(
                'Could not reach the WebDAV server.',
                $response['error'] !== '' ? $response['error'] : 'HTTP ' . $response['status'],
                502,
            );
        }
    }

    public function disconnect(): void
    {
    }

    public function protocol(): string
    {
        return 'webdav';
    }

    public function label(): string
    {
        $host = parse_url($this->base, PHP_URL_HOST) ?: $this->base;

        return $this->username !== '' ? $this->username . '@' . $host : (string) $host;
    }

    public function capabilities(): array
    {
        return [self::CAP_MOVE, self::CAP_COPY, self::CAP_RAW];
    }

    public function home(): string
    {
        return $this->startPath !== null && $this->startPath !== ''
            ? Path::normalize($this->startPath)
            : '/';
    }

    private const PROPFIND_BODY = '<?xml version="1.0" encoding="utf-8"?>'
        . '<d:propfind xmlns:d="DAV:"><d:prop>'
        . '<d:resourcetype/><d:getcontentlength/><d:getlastmodified/>'
        . '<d:getcontenttype/><d:displayname/><d:quota-used-bytes/><d:quota-available-bytes/>'
        . '</d:prop></d:propfind>';

    private function url(string $path): string
    {
        $path = Path::normalize($path);
        if ($path === '/') {
            return $this->base . '/';
        }

        $encoded = implode('/', array_map(
            static fn (string $seg): string => rawurlencode($seg),
            array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''),
        ));

        return $this->base . '/' . $encoded;
    }

    /**
     * @param list<string> $headers
     *
     * @return array{status:int,body:string,error:string,headers:array<string,string>}
     */
    private function request(
        string $method,
        string $path,
        array $headers = [],
        ?string $body = null,
        $sink = null,
        $source = null,
        ?int $sourceSize = null,
    ): array {
        $ch = curl_init($this->url($path));
        if ($ch === false) {
            throw new ChannelException('Could not start an HTTP request.', 'cURL failed to initialise.', 500);
        }

        $responseHeaders = [];

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => $sink === null,
            CURLOPT_HTTPHEADER => array_merge(['User-Agent: Hexgate'], $headers),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => $this->verifyPeer,
            CURLOPT_SSL_VERIFYHOST => $this->verifyPeer ? 2 : 0,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                $colon = strpos($line, ':');
                if ($colon !== false) {
                    $responseHeaders[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
                }

                return strlen($line);
            },
        ]);

        if ($this->username !== '') {
            curl_setopt($ch, CURLOPT_USERPWD, $this->username . ':' . $this->password);
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC | CURLAUTH_DIGEST);
        }

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        if ($sink !== null) {
            curl_setopt($ch, CURLOPT_FILE, $sink);
        }

        if ($source !== null) {
            curl_setopt($ch, CURLOPT_UPLOAD, true);
            curl_setopt($ch, CURLOPT_INFILE, $source);
            if ($sourceSize !== null) {
                curl_setopt($ch, CURLOPT_INFILESIZE, $sourceSize);
            }
            // Some servers choke on the 100-continue handshake.
            curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(
                ['User-Agent: Hexgate', 'Expect:'],
                $headers,
            ));
        }

        $result = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($status === 0 && $error !== '' && str_contains(strtolower($error), 'certificate')) {
            throw new ChannelException(
                'The server\'s TLS certificate could not be verified.',
                'If this is an internal server with a self-signed certificate, turn off certificate verification for this connection.',
                502,
            );
        }

        return [
            'status' => $status,
            'body' => is_string($result) ? $result : '',
            'error' => $error,
            'headers' => $responseHeaders,
        ];
    }

    /** @return list<Entry> */
    public function list(string $path): array
    {
        $path = Path::normalize($path);
        $response = $this->request('PROPFIND', $path, [
            'Depth: 1',
            'Content-Type: application/xml; charset=utf-8',
        ], self::PROPFIND_BODY);

        if ($response['status'] === 404) {
            throw new ChannelException('That folder is not there any more.', $path, 404);
        }
        if ($response['status'] >= 400) {
            throw new ChannelException(
                'Could not list ' . $path . '.',
                'The server answered HTTP ' . $response['status'] . '.',
                $response['status'],
            );
        }

        return $this->parseMultistatus($response['body'], $path);
    }

    /** @return list<Entry> */
    private function parseMultistatus(string $xml, string $dir, bool $includeSelf = false): array
    {
        if (trim($xml) === '') {
            return [];
        }

        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($doc === false) {
            throw new ChannelException(
                'The server sent a reply Hexgate could not read.',
                'It answered with something that is not valid WebDAV XML.',
                502,
            );
        }

        $doc->registerXPathNamespace('d', 'DAV:');
        $responses = $doc->xpath('//d:response') ?: [];
        $selfPath = rtrim($this->basePath . ($dir === '/' ? '' : $dir), '/');

        $out = [];
        foreach ($responses as $node) {
            $node->registerXPathNamespace('d', 'DAV:');
            $href = (string) ($node->xpath('d:href')[0] ?? '');
            if ($href === '') {
                continue;
            }

            $hrefPath = rtrim(rawurldecode((string) parse_url($href, PHP_URL_PATH)), '/');
            if (!$includeSelf && $hrefPath === $selfPath) {
                continue;
            }

            $relative = $this->basePath !== '' && str_starts_with($hrefPath, $this->basePath)
                ? substr($hrefPath, strlen($this->basePath))
                : $hrefPath;
            $relative = Path::normalize($relative === '' ? '/' : $relative);

            $isDir = $node->xpath('d:propstat/d:prop/d:resourcetype/d:collection') !== [];
            $size = (string) ($node->xpath('d:propstat/d:prop/d:getcontentlength')[0] ?? '');
            $modified = (string) ($node->xpath('d:propstat/d:prop/d:getlastmodified')[0] ?? '');
            $display = (string) ($node->xpath('d:propstat/d:prop/d:displayname')[0] ?? '');

            $name = $display !== '' ? $display : Path::basename($relative);
            if ($name === '' || $name === '/') {
                continue;
            }

            $out[] = new Entry(
                name: $name,
                path: $relative,
                isDir: $isDir,
                size: $isDir ? 0 : (int) $size,
                mtime: $modified !== '' ? (strtotime($modified) ?: null) : null,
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

        $response = $this->request('PROPFIND', $path, [
            'Depth: 0',
            'Content-Type: application/xml; charset=utf-8',
        ], self::PROPFIND_BODY);

        if ($response['status'] === 404 || $response['status'] >= 400) {
            return null;
        }

        $entries = $this->parseMultistatus($response['body'], $path, true);

        return $entries[0] ?? null;
    }

    public function exists(string $path): bool
    {
        return $this->stat($path) !== null;
    }

    public function makeDirectory(string $path): void
    {
        $response = $this->request('MKCOL', $path);

        if ($response['status'] === 405) {
            throw new ChannelException('Something with that name is already here.', Path::basename($path), 409);
        }
        if ($response['status'] === 409) {
            throw new ChannelException(
                'Could not create that folder.',
                'The parent folder ' . Path::parent($path) . ' does not exist.',
                409,
            );
        }
        if ($response['status'] >= 400) {
            throw new ChannelException(
                'Could not create that folder.',
                'The server answered HTTP ' . $response['status'] . '.',
                $response['status'],
            );
        }
    }

    public function touch(string $path): void
    {
        $empty = fopen('php://temp', 'r+b');
        $this->writeFrom($path, $empty, 0);
        fclose($empty);
    }

    public function delete(string $path, bool $isDir): void
    {
        // DELETE on a collection is recursive per RFC 4918.
        $response = $this->request('DELETE', $path, ['Depth: infinity']);

        if ($response['status'] === 404) {
            return;
        }
        if ($response['status'] >= 400) {
            throw new ChannelException(
                'Could not delete ' . Path::basename($path) . '.',
                'The server answered HTTP ' . $response['status'] . '.',
                $response['status'],
            );
        }
    }

    public function rename(string $from, string $to): void
    {
        $response = $this->request('MOVE', $from, [
            'Destination: ' . $this->url($to),
            'Overwrite: F',
        ]);

        if ($response['status'] === 412) {
            throw new ChannelException('Something with that name is already here.', Path::basename($to), 409);
        }
        if ($response['status'] >= 400) {
            throw new ChannelException(
                'Could not rename ' . Path::basename($from) . '.',
                'The server answered HTTP ' . $response['status'] . '.',
                $response['status'],
            );
        }
    }

    public function copy(string $from, string $to): void
    {
        $response = $this->request('COPY', $from, [
            'Destination: ' . $this->url($to),
            'Overwrite: F',
            'Depth: infinity',
        ]);

        if ($response['status'] >= 400) {
            throw new ChannelException(
                'Could not copy ' . Path::basename($from) . '.',
                'The server answered HTTP ' . $response['status'] . '.',
                $response['status'],
            );
        }
    }

    public function chmod(string $path, int $mode, bool $recursive = false): void
    {
        throw new ChannelException(
            'WebDAV has no concept of file permissions.',
            'Permissions are managed by the server that hosts the share.',
            400,
        );
    }

    public function read(string $path): string
    {
        $response = $this->request('GET', $path);

        if ($response['status'] === 404) {
            throw new ChannelException('That file is not there any more.', $path, 404);
        }
        if ($response['status'] >= 400) {
            throw new ChannelException(
                'Could not read ' . Path::basename($path) . '.',
                'The server answered HTTP ' . $response['status'] . '.',
                $response['status'],
            );
        }

        return $response['body'];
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
        $response = $this->request('GET', $path, [], null, $stream);

        if ($response['status'] >= 400) {
            throw new ChannelException(
                'Could not download ' . Path::basename($path) . '.',
                'The server answered HTTP ' . $response['status'] . '.',
                $response['status'],
            );
        }
    }

    public function writeFrom(string $path, $stream, ?int $size = null): void
    {
        $response = $this->request('PUT', $path, [], null, null, $stream, $size);

        if ($response['status'] === 409) {
            throw new ChannelException(
                'Could not upload ' . Path::basename($path) . '.',
                'The folder ' . Path::parent($path) . ' does not exist on the server.',
                409,
            );
        }
        if ($response['status'] === 507) {
            throw new ChannelException(
                'The server is out of space.',
                'Free some room in the share and try again.',
                507,
            );
        }
        if ($response['status'] >= 400) {
            throw new ChannelException(
                'Could not upload ' . Path::basename($path) . '.',
                'The server answered HTTP ' . $response['status'] . '.',
                $response['status'],
            );
        }
    }

    public function usage(string $path): ?array
    {
        $response = $this->request('PROPFIND', $path, [
            'Depth: 0',
            'Content-Type: application/xml; charset=utf-8',
        ], self::PROPFIND_BODY);

        if ($response['status'] >= 400) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($response['body']);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($doc === false) {
            return null;
        }
        $doc->registerXPathNamespace('d', 'DAV:');

        $used = $doc->xpath('//d:quota-used-bytes');
        $available = $doc->xpath('//d:quota-available-bytes');

        if ($used === [] || $available === [] || $used === false || $available === false) {
            return null;
        }

        $usedBytes = (int) (string) $used[0];
        $freeBytes = (int) (string) $available[0];
        if ($freeBytes < 0) {
            return null; // -3 means "unlimited" in the Nextcloud dialect.
        }

        return ['total' => $usedBytes + $freeBytes, 'free' => $freeBytes];
    }
}
