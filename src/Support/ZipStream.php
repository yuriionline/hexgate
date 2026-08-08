<?php

declare(strict_types=1);

namespace Hexgate\Support;

/**
 * A streaming ZIP writer.
 *
 * ext-zip needs a seekable file on disk, which means buffering a whole remote
 * folder before the first byte reaches the browser. This writes the archive
 * straight to the output stream instead: entries are stored (no deflate) with
 * data descriptors, and Zip64 fields are always present so archives over 4 GB
 * and over 65535 files stay valid.
 */
final class ZipStream
{
    /** @var list<array{name:string,crc:int,size:int,offset:int,time:int}> */
    private array $entries = [];

    private int $offset = 0;

    /** @param resource $out */
    public function __construct(private $out)
    {
    }

    private function put(string $bytes): void
    {
        fwrite($this->out, $bytes);
        $this->offset += strlen($bytes);
    }

    /**
     * Copy a stream into the archive under `$name`.
     *
     * @param resource $stream
     */
    public function addStream(string $name, $stream, ?int $mtime = null): void
    {
        $name = $this->sanitize($name);
        $time = $mtime ?? time();
        $start = $this->offset;

        $this->put($this->localHeader($name, $time));

        $crc = hash_init('crc32b');
        $size = 0;

        while (!feof($stream)) {
            $chunk = fread($stream, 262144);
            if ($chunk === false || $chunk === '') {
                break;
            }
            hash_update($crc, $chunk);
            $size += strlen($chunk);
            $this->put($chunk);
        }

        $crc32 = (int) hexdec(hash_final($crc));

        // Data descriptor, Zip64 form (8-byte sizes).
        $this->put("\x50\x4b\x07\x08" . pack('V', $crc32) . $this->long($size) . $this->long($size));

        $this->entries[] = [
            'name' => $name,
            'crc' => $crc32,
            'size' => $size,
            'offset' => $start,
            'time' => $time,
        ];
    }

    public function addEmptyDirectory(string $name, ?int $mtime = null): void
    {
        $name = rtrim($this->sanitize($name), '/') . '/';
        $time = $mtime ?? time();
        $start = $this->offset;

        $this->put($this->localHeader($name, $time));
        $this->put("\x50\x4b\x07\x08" . pack('V', 0) . $this->long(0) . $this->long(0));

        $this->entries[] = ['name' => $name, 'crc' => 0, 'size' => 0, 'offset' => $start, 'time' => $time];
    }

    private function localHeader(string $name, int $time): string
    {
        $extra = pack('v', 0x0001) . pack('v', 16) . $this->long(0) . $this->long(0);

        return "\x50\x4b\x03\x04"
            . pack('v', 45)                    // version needed: 4.5 for Zip64
            . pack('v', 0x0808)                // bit 3 data descriptor, bit 11 UTF-8 names
            . pack('v', 0)                     // stored
            . pack('v', $this->dosTime($time))
            . pack('v', $this->dosDate($time))
            . pack('V', 0)                     // crc, in the descriptor
            . pack('V', 0xFFFFFFFF)            // sizes, in the descriptor / zip64
            . pack('V', 0xFFFFFFFF)
            . pack('v', strlen($name))
            . pack('v', strlen($extra))
            . $name
            . $extra;
    }

    public function finish(): void
    {
        $centralStart = $this->offset;

        foreach ($this->entries as $entry) {
            $extra = pack('v', 0x0001) . pack('v', 24)
                . $this->long($entry['size'])
                . $this->long($entry['size'])
                . $this->long($entry['offset']);

            $this->put(
                "\x50\x4b\x01\x02"
                . pack('v', 45) . pack('v', 45)
                . pack('v', 0x0808)
                . pack('v', 0)
                . pack('v', $this->dosTime($entry['time']))
                . pack('v', $this->dosDate($entry['time']))
                . pack('V', $entry['crc'])
                . pack('V', 0xFFFFFFFF)
                . pack('V', 0xFFFFFFFF)
                . pack('v', strlen($entry['name']))
                . pack('v', strlen($extra))
                . pack('v', 0)                  // comment length
                . pack('v', 0)                  // disk number
                . pack('v', 0)                  // internal attrs
                . pack('V', str_ends_with($entry['name'], '/') ? 0x10 : 0)
                . pack('V', 0xFFFFFFFF)         // offset, in the zip64 extra
                . $entry['name']
                . $extra,
            );
        }

        $centralSize = $this->offset - $centralStart;
        $count = count($this->entries);

        // Zip64 end of central directory + locator.
        $zip64Start = $this->offset;
        $this->put(
            "\x50\x4b\x06\x06"
            . $this->long(44)
            . pack('v', 45) . pack('v', 45)
            . pack('V', 0) . pack('V', 0)
            . $this->long($count) . $this->long($count)
            . $this->long($centralSize) . $this->long($centralStart),
        );
        $this->put("\x50\x4b\x06\x07" . pack('V', 0) . $this->long($zip64Start) . pack('V', 1));

        // Classic end of central directory, with the escape values.
        $this->put(
            "\x50\x4b\x05\x06"
            . pack('v', 0) . pack('v', 0)
            . pack('v', min($count, 0xFFFF)) . pack('v', min($count, 0xFFFF))
            . pack('V', 0xFFFFFFFF) . pack('V', 0xFFFFFFFF)
            . pack('v', 0),
        );
    }

    private function long(int $value): string
    {
        return pack('P', $value);
    }

    private function dosTime(int $stamp): int
    {
        $t = getdate($stamp);

        return ($t['hours'] << 11) | ($t['minutes'] << 5) | ($t['seconds'] >> 1);
    }

    private function dosDate(int $stamp): int
    {
        $t = getdate($stamp);
        $year = max($t['year'], 1980);

        return (($year - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
    }

    private function sanitize(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = ltrim($name, '/');
        $parts = [];
        foreach (explode('/', $name) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts) ?: 'file';
    }
}
