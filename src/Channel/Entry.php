<?php

declare(strict_types=1);

namespace Hexgate\Channel;

use Hexgate\Support\Mime;
use Hexgate\Support\Path;

/** One row in a directory listing. */
final class Entry implements \JsonSerializable
{
    public function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly bool $isDir,
        public readonly int $size = 0,
        public readonly ?int $mtime = null,
        public readonly ?int $mode = null,
        public readonly ?string $owner = null,
        public readonly ?string $group = null,
        public readonly bool $isLink = false,
        public readonly ?string $target = null,
    ) {
    }

    public function jsonSerialize(): array
    {
        $kind = $this->isDir ? 'dir' : Mime::kind($this->path);

        return [
            'name' => $this->name,
            'path' => $this->path,
            'dir' => $this->isDir,
            'size' => $this->size,
            'mtime' => $this->mtime,
            'mode' => $this->mode,
            'modeText' => $this->mode !== null ? sprintf('%04o', $this->mode & 0o7777) : null,
            'rwx' => $this->rwx(),
            'owner' => $this->owner,
            'group' => $this->group,
            'link' => $this->isLink,
            'target' => $this->target,
            'ext' => $this->isDir ? '' : Path::extension($this->name),
            'kind' => $kind,
            'editable' => !$this->isDir && Mime::isEditable($this->path),
            'viewable' => !$this->isDir && (Mime::isImage($this->path) || Mime::isMedia($this->path)),
        ];
    }

    /** `drwxr-xr-x` style string, or null when the protocol gave us no mode. */
    public function rwx(): ?string
    {
        if ($this->mode === null) {
            return null;
        }

        $type = $this->isLink ? 'l' : ($this->isDir ? 'd' : '-');
        $out = $type;
        for ($shift = 6; $shift >= 0; $shift -= 3) {
            $bits = ($this->mode >> $shift) & 7;
            $out .= ($bits & 4 ? 'r' : '-') . ($bits & 2 ? 'w' : '-') . ($bits & 1 ? 'x' : '-');
        }

        return $out;
    }
}
