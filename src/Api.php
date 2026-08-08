<?php
// api
declare(strict_types=1);

namespace Hexgate;

use Hexgate\Channel\Channel;
use Hexgate\Channel\ChannelException;
use Hexgate\Channel\Entry;
use Hexgate\Channel\WebdavChannel;
use Hexgate\Http\Request;
use Hexgate\Http\Response;
use Hexgate\Support\Mime;
use Hexgate\Support\Path;
use Hexgate\Support\ZipStream;
use Hexgate\Transfer\Copier;
use Hexgate\Transfer\Progress;

final class Api
{
    private Session $session;

    private Request $request;

    /** Actions allowed before the gate password has been entered. */
    private const PUBLIC_ACTIONS = ['unlock', 'boot'];

    /** Actions that stream their own body and must not emit JSON on success. */
    private const STREAMING_ACTIONS = ['download', 'archive', 'preview'];

    public function __construct()
    {
        $this->session = new Session();
        $this->request = new Request();
    }

    public function handle(): void
    {
        $action = $this->request->action();

        try {
            if (!in_array($action, self::PUBLIC_ACTIONS, true)) {
                if (!$this->session->isUnlocked()) {
                    Response::fail(
                        'This session is locked.',
                        'Enter the access password to continue.',
                        401,
                    );
                }
                if ($this->isWriting($action) && !$this->session->checkCsrf($this->request->csrf())) {
                    Response::fail(
                        'That request could not be verified.',
                        'Reload the page and try again.',
                        419,
                    );
                }
            }

            $this->dispatch($action);
        } catch (ChannelException $e) {
            $this->bail($e->getMessage(), $e->hint, $e->status);
        } catch (\Throwable $e) {
            $this->bail(
                'Hexgate hit an unexpected error.',
                $this->describeThrowable($e),
                500,
            );
        }
    }

    private function describeThrowable(\Throwable $e): string
    {
        $where = basename($e->getFile()) . ':' . $e->getLine();
        $message = trim($e->getMessage());

        return ($message !== '' ? $message : $e::class) . ' (' . $where . ')';
    }

    /** Streaming actions may have already sent bytes; do not corrupt them further. */
    private function bail(string $message, ?string $hint, int $status): never
    {
        if (headers_sent()) {
            exit;
        }
        Response::fail($message, $hint, $status);
    }

    private function isWriting(string $action): bool
    {
        return $this->request->method() !== 'GET'
            || in_array($action, ['download', 'archive'], true) === false && $this->request->method() === 'POST';
    }

    private function dispatch(string $action): void
    {
        match ($action) {
            'boot' => $this->boot(),
            'unlock' => $this->unlock(),
            'lock' => $this->lockSession(),
            'connect' => $this->connect(),
            'disconnect' => $this->disconnect(),
            'list' => $this->list(),
            'mkdir' => $this->mkdir(),
            'touch' => $this->touchFile(),
            'delete' => $this->delete(),
            'rename' => $this->rename(),
            'chmod' => $this->chmod(),
            'read' => $this->read(),
            'save' => $this->save(),
            'stat' => $this->statPath(),
            'usage' => $this->usage(),
            'upload' => $this->upload(),
            'download' => $this->download(),
            'archive' => $this->archive(),
            'preview' => $this->preview(),
            'transfer' => $this->transfer(),
            'progress' => $this->pollProgress(),
            'cancel' => $this->cancelTransfer(),
            'exists' => $this->existsBatch(),
            default => Response::fail(
                'Unknown action "' . $action . '".',
                'This build of Hexgate does not know that request.',
                404,
            ),
        };
    }

    // ---------------------------------------------------------------- session

    private function boot(): void
    {
        $config = Config::get();

        Response::ok([
            'locked' => !$this->session->isUnlocked(),
            'csrf' => $this->session->isUnlocked() ? $this->session->csrfToken() : null,
            'hostEnabled' => $config->bool('host_enabled'),
            'hostRoot' => $config->hostRoot(),
            'protocols' => $config->protocols(),
            'maxEditBytes' => $config->int('max_edit_bytes'),
            'maxUploadBytes' => min($config->int('max_upload_bytes'), $this->phpUploadCeiling()),
            'connections' => array_map(
                static fn (array $c): array => Session::describe($c),
                array_values($this->session->connections()),
            ),
        ]);
    }

    private function phpUploadCeiling(): int
    {
        $post = $this->bytesFromIni((string) ini_get('post_max_size'));
        $file = $this->bytesFromIni((string) ini_get('upload_max_filesize'));
        $values = array_filter([$post, $file], static fn (int $v): bool => $v > 0);

        return $values === [] ? PHP_INT_MAX : (int) min($values);
    }

    private function bytesFromIni(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $unit = strtolower($value[strlen($value) - 1]);
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function unlock(): void
    {
        if (!Config::get()->gateEnabled()) {
            Response::ok(['csrf' => $this->session->csrfToken()]);
        }

        // A small constant delay blunts online guessing without a rate-limit store.
        usleep(250000);

        if (!$this->session->unlock($this->request->str('password'))) {
            Response::fail('That password is not right.', 'Check for a stray capital or a trailing space.', 401);
        }

        Response::ok(['csrf' => $this->session->csrfToken()]);
    }

    private function lockSession(): void
    {
        $this->session->lock();
        Response::ok();
    }

    // ------------------------------------------------------------ connections

    private function connect(): void
    {
        $protocol = $this->request->str('protocol');
        if (!in_array($protocol, Config::get()->protocols(), true)) {
            Response::fail(
                ucfirst($protocol ?: 'That protocol') . ' is switched off on this deployment.',
                'Enable it in the protocols list in config.php.',
                403,
            );
        }

        $descriptor = [
            'protocol' => $protocol,
            'host' => trim($this->request->str('host')),
            'port' => $this->request->int('port'),
            'username' => $this->request->str('username'),
            'password' => $this->request->str('password'),
            'privateKey' => $this->request->str('privateKey'),
            'passphrase' => $this->request->str('passphrase'),
            'url' => trim($this->request->str('url')),
            'security' => $this->request->str('security', 'explicit'),
            'passive' => $this->request->bool('passive', true),
            'verifyPeer' => $this->request->bool('verifyPeer', true),
            'start' => $this->request->str('start'),
            'name' => trim($this->request->str('name')),
        ];

        if ($protocol === 'webdav') {
            if ($descriptor['url'] === '') {
                Response::fail('A WebDAV connection needs a URL.', 'For example https://cloud.example.com/remote.php/dav/files/you', 400);
            }
        } elseif ($descriptor['host'] === '') {
            Response::fail('A host is required.', 'Enter the server name or IP address.', 400);
        }

        $channel = Session::build($descriptor);
        $channel->connect();

        $home = $channel->home();
        $descriptor['label'] = $channel->label();
        $descriptor['home'] = $home;
        $descriptor['capabilities'] = $channel->capabilities();
        if ($descriptor['name'] === '') {
            $descriptor['name'] = $channel->label();
        }

        $id = $this->session->addConnection($descriptor);
        $descriptor['id'] = $id;

        Response::ok([
            'connection' => Session::describe($descriptor),
            'listing' => $this->listingPayload($channel, $home, $id),
        ]);
    }

    private function disconnect(): void
    {
        $id = $this->request->str('channel');
        $this->session->removeConnection($id);
        Response::ok();
    }

    // --------------------------------------------------------------- browsing

    private function channel(string $key = 'channel'): Channel
    {
        $id = $this->request->str($key);
        if ($id === '') {
            Response::fail('No channel was named for that request.', null, 400);
        }

        return $this->session->channel($id);
    }

    /** @return array<string,mixed> */
    private function listingPayload(Channel $channel, string $path, string $id): array
    {
        $path = Path::normalize($path);
        $entries = $channel->list($path);

        $files = 0;
        $dirs = 0;
        $bytes = 0;
        foreach ($entries as $entry) {
            if ($entry->isDir) {
                ++$dirs;
            } else {
                ++$files;
                $bytes += $entry->size;
            }
        }

        return [
            'channel' => $id,
            'path' => $path,
            'parent' => Path::parent($path),
            'entries' => array_map(static fn (Entry $e): array => $e->jsonSerialize(), $entries),
            'protocol' => $channel->protocol(),
            'capabilities' => $channel->capabilities(),
            'summary' => ['files' => $files, 'dirs' => $dirs, 'bytes' => $bytes],
        ];
    }

    private function list(): void
    {
        $id = $this->request->str('channel');
        $channel = $this->session->channel($id);
        $path = $this->request->str('path', $channel->home());

        Response::ok(['listing' => $this->listingPayload($channel, $path, $id)]);
    }

    private function statPath(): void
    {
        $channel = $this->channel();
        $entry = $channel->stat($this->request->str('path'));

        if ($entry === null) {
            Response::fail('That item is not there any more.', 'The listing may be stale. Refresh the pane.', 404);
        }

        Response::ok(['entry' => $entry->jsonSerialize()]);
    }

    private function usage(): void
    {
        $channel = $this->channel();

        try {
            $usage = $channel->usage($this->request->str('path', '/'));
        } catch (ChannelException) {
            $usage = null;
        }

        Response::ok(['usage' => $usage]);
    }

    /** Which of these names already exist at the destination? Drives the overwrite prompt. */
    private function existsBatch(): void
    {
        $channel = $this->channel();
        $dir = $this->request->str('path');
        $names = array_map('strval', $this->request->arr('names'));

        $present = [];
        try {
            $listing = [];
            foreach ($channel->list($dir) as $entry) {
                $listing[$entry->name] = $entry->isDir;
            }
            foreach ($names as $name) {
                if (array_key_exists($name, $listing)) {
                    $present[] = ['name' => $name, 'dir' => $listing[$name]];
                }
            }
        } catch (ChannelException) {
            $present = [];
        }

        Response::ok(['collisions' => $present]);
    }

    // -------------------------------------------------------------- mutations

    private function mkdir(): void
    {
        $channel = $this->channel();
        $name = trim($this->request->str('name'));

        if (!Path::isSafeName($name)) {
            Response::fail(
                'That folder name will not work.',
                'Slashes, line breaks, "." and ".." are not allowed.',
                400,
            );
        }

        $path = Path::join($this->request->str('path'), $name);
        $channel->makeDirectory($path);

        Response::ok(['path' => $path]);
    }

    private function touchFile(): void
    {
        $channel = $this->channel();
        $name = trim($this->request->str('name'));

        if (!Path::isSafeName($name)) {
            Response::fail(
                'That file name will not work.',
                'Slashes, line breaks, "." and ".." are not allowed.',
                400,
            );
        }

        $path = Path::join($this->request->str('path'), $name);
        if ($channel->exists($path)) {
            Response::fail('Something with that name is already here.', $name, 409);
        }

        $channel->touch($path);
        Response::ok(['path' => $path]);
    }

    private function delete(): void
    {
        $channel = $this->channel();
        $items = $this->request->arr('items');

        if ($items === []) {
            Response::fail('Nothing was selected to delete.', null, 400);
        }

        $failed = [];
        $done = 0;

        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['path'])) {
                continue;
            }
            $path = (string) $item['path'];
            if (Path::normalize($path) === '/') {
                $failed[] = ['path' => $path, 'reason' => 'Refusing to delete the root directory.'];
                continue;
            }
            try {
                $channel->delete($path, (bool) ($item['dir'] ?? false));
                ++$done;
            } catch (ChannelException $e) {
                $failed[] = ['path' => $path, 'reason' => $e->getMessage()];
            }
        }

        Response::ok(['deleted' => $done, 'failed' => $failed]);
    }

    private function rename(): void
    {
        $channel = $this->channel();
        $from = $this->request->str('path');
        $name = trim($this->request->str('name'));

        if (!Path::isSafeName($name)) {
            Response::fail(
                'That name will not work.',
                'Slashes, line breaks, "." and ".." are not allowed.',
                400,
            );
        }

        $to = Path::join(Path::parent($from), $name);
        if ($to === $from) {
            Response::ok(['path' => $to]);
        }

        $channel->rename($from, $to);
        Response::ok(['path' => $to]);
    }

    /** Move within one channel: a rename when the protocol allows it. */
    private function moveWithin(Channel $channel, string $from, string $targetDir): string
    {
        $to = Path::join($targetDir, Path::basename($from));
        $channel->rename($from, $to);

        return $to;
    }

    private function chmod(): void
    {
        $channel = $this->channel();
        $mode = $this->request->str('mode');
        $recursive = $this->request->bool('recursive');

        if (preg_match('/^[0-7]{3,4}$/', $mode) !== 1) {
            Response::fail(
                'That is not a valid permission value.',
                'Use three or four octal digits, for example 755 or 0644.',
                400,
            );
        }

        $octal = intval($mode, 8);
        $items = $this->request->arr('items');
        $failed = [];
        $done = 0;

        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['path'])) {
                continue;
            }
            try {
                $channel->chmod((string) $item['path'], $octal, $recursive && ($item['dir'] ?? false));
                ++$done;
            } catch (ChannelException $e) {
                $failed[] = ['path' => (string) $item['path'], 'reason' => $e->getMessage()];
            }
        }

        Response::ok(['changed' => $done, 'failed' => $failed]);
    }

    // ----------------------------------------------------------------- editor

    private function read(): void
    {
        $channel = $this->channel();
        $path = $this->request->str('path');
        $limit = Config::get()->int('max_edit_bytes');

        $entry = $channel->stat($path);
        if ($entry !== null && $entry->size > $limit) {
            Response::fail(
                'That file is too large to edit here.',
                'The limit is ' . $this->humanBytes($limit) . '; this file is ' . $this->humanBytes($entry->size)
                    . '. Download it instead, or raise max_edit_bytes in config.php.',
                413,
            );
        }

        $contents = $channel->read($path);

        if (strlen($contents) > $limit) {
            Response::fail(
                'That file is too large to edit here.',
                'The limit is ' . $this->humanBytes($limit) . '. Download it instead.',
                413,
            );
        }

        $binary = !mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0");

        Response::ok([
            'path' => $path,
            'name' => Path::basename($path),
            'size' => strlen($contents),
            'mtime' => $entry?->mtime,
            'binary' => $binary,
            'content' => $binary ? null : $contents,
            'eol' => str_contains($contents, "\r\n") ? 'crlf' : 'lf',
            'mime' => Mime::forPath($path),
        ]);
    }

    private function save(): void
    {
        $channel = $this->channel();
        $path = $this->request->str('path');
        $content = $this->request->str('content');

        if ($this->request->str('eol') === 'crlf') {
            $content = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $content));
        }

        $channel->write($path, $content);
        $entry = $channel->stat($path);

        Response::ok([
            'path' => $path,
            'size' => strlen($content),
            'mtime' => $entry?->mtime ?? time(),
        ]);
    }

    // -------------------------------------------------------------- transfers

    private function upload(): void
    {
        $channel = $this->channel();
        $dir = $this->request->str('path');

        if (($_FILES['file'] ?? null) === null) {
            $limit = $this->humanBytes($this->phpUploadCeiling());
            Response::fail(
                'No file arrived with that upload.',
                'PHP may have dropped it for being over its own limit of ' . $limit
                    . '. Raise upload_max_filesize and post_max_size, or send it in smaller pieces.',
                400,
            );
        }

        $file = $_FILES['file'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Response::fail(
                'The upload did not complete.',
                $this->uploadErrorHint((int) $file['error']),
                400,
            );
        }

        // A dropped folder carries its relative path in a sibling field.
        $relative = trim($this->request->str('relativePath'));
        $name = $relative !== '' ? $relative : (string) $file['name'];
        $name = str_replace('\\', '/', $name);

        $parts = array_values(array_filter(
            explode('/', $name),
            static fn (string $p): bool => $p !== '' && $p !== '.' && $p !== '..',
        ));

        if ($parts === []) {
            Response::fail('That file has no usable name.', null, 400);
        }

        $filename = array_pop($parts);
        $targetDir = $parts === [] ? $dir : Path::join($dir, implode('/', $parts));

        if ($parts !== [] && !$channel->exists($targetDir)) {
            $channel->makeDirectory($targetDir);
        }

        $target = Path::join($targetDir, $filename);

        if ($this->request->str('conflict') === 'rename') {
            for ($n = 2; $channel->exists($target) && $n < 500; ++$n) {
                $target = Path::join($targetDir, Path::dedupeName($filename, $n));
            }
        }

        $stream = fopen($file['tmp_name'], 'rb');
        if ($stream === false) {
            Response::fail('The uploaded file could not be read back.', 'PHP\'s temp directory may be full.', 500);
        }

        try {
            $channel->writeFrom($target, $stream, (int) $file['size']);
        } finally {
            fclose($stream);
        }

        Response::ok(['path' => $target, 'name' => Path::basename($target), 'size' => (int) $file['size']]);
    }

    private function uploadErrorHint(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE => 'The file is bigger than PHP\'s upload_max_filesize.',
            UPLOAD_ERR_FORM_SIZE => 'The file is bigger than the form allows.',
            UPLOAD_ERR_PARTIAL => 'Only part of the file arrived. The connection dropped mid-transfer.',
            UPLOAD_ERR_NO_TMP_DIR => 'PHP has no temp directory to stage uploads in.',
            UPLOAD_ERR_CANT_WRITE => 'PHP could not write to its temp directory.',
            UPLOAD_ERR_EXTENSION => 'A PHP extension blocked the upload.',
            default => 'PHP reported upload error code ' . $code . '.',
        };
    }

    private function download(): void
    {
        $channel = $this->channel();
        $path = $this->request->str('path');
        $entry = $channel->stat($path);

        if ($entry === null) {
            Response::fail('That file is not there any more.', $path, 404);
        }
        if ($entry->isDir) {
            Response::fail('That is a folder.', 'Use "Download as ZIP" for folders.', 400);
        }

        $this->sendFileHeaders(Path::basename($path), $entry->size, Mime::forPath($path), true);
        $out = fopen('php://output', 'wb');
        $channel->readTo($path, $out);
        fclose($out);
        exit;
    }

    /** Inline delivery for the image and media preview. */
    private function preview(): void
    {
        $channel = $this->channel();
        $path = $this->request->str('path');
        $entry = $channel->stat($path);

        if ($entry === null || $entry->isDir) {
            http_response_code(404);
            exit;
        }

        $this->sendFileHeaders(Path::basename($path), $entry->size, Mime::forPath($path), false);
        $out = fopen('php://output', 'wb');
        $channel->readTo($path, $out);
        fclose($out);
        exit;
    }

    private function sendFileHeaders(string $name, int $size, string $type, bool $attachment): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? 'download';
        $ascii = str_replace(['"', '\\'], '_', $ascii);

        header('Content-Type: ' . $type);
        header(sprintf(
            '%s; filename="%s"; filename*=UTF-8\'\'%s',
            $attachment ? 'Content-Disposition: attachment' : 'Content-Disposition: inline',
            $ascii,
            rawurlencode($name),
        ));
        if ($size > 0) {
            header('Content-Length: ' . $size);
        }
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        set_time_limit(0);
        ignore_user_abort(false);
    }

    private function archive(): void
    {
        $channel = $this->channel();
        $items = $this->request->arr('items');

        if ($items === []) {
            Response::fail('Nothing was selected to download.', null, 400);
        }

        $name = trim($this->request->str('name'));
        if ($name === '') {
            $name = count($items) === 1 && isset($items[0]['path'])
                ? Path::basename((string) $items[0]['path'])
                : 'hexgate';
        }

        $this->sendFileHeaders($name . '.zip', 0, 'application/zip', true);

        $out = fopen('php://output', 'wb');
        $zip = new ZipStream($out);

        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['path'])) {
                continue;
            }
            $path = (string) $item['path'];
            $base = Path::basename($path);

            if ($item['dir'] ?? false) {
                $this->zipDirectory($zip, $channel, $path, $base);
            } else {
                $this->zipFile($zip, $channel, $path, $base);
            }
        }

        $zip->finish();
        fclose($out);
        exit;
    }

    private function zipDirectory(ZipStream $zip, Channel $channel, string $dir, string $prefix): void
    {
        try {
            $entries = $channel->list($dir);
        } catch (ChannelException) {
            return;
        }

        if ($entries === []) {
            $zip->addEmptyDirectory($prefix);

            return;
        }

        foreach ($entries as $entry) {
            $inner = $prefix . '/' . $entry->name;
            if ($entry->isDir && !$entry->isLink) {
                $this->zipDirectory($zip, $channel, $entry->path, $inner);
            } elseif (!$entry->isDir) {
                $this->zipFile($zip, $channel, $entry->path, $inner, $entry->mtime);
            }
        }
    }

    private function zipFile(ZipStream $zip, Channel $channel, string $path, string $name, ?int $mtime = null): void
    {
        $buffer = fopen('php://temp/maxmemory:' . (8 * 1024 * 1024), 'w+b');
        if ($buffer === false) {
            return;
        }

        try {
            $channel->readTo($path, $buffer);
            rewind($buffer);
            $zip->addStream($name, $buffer, $mtime);
        } catch (ChannelException) {
            // A single unreadable file must not abort a large archive.
        } finally {
            fclose($buffer);
        }
    }

    /** Server-side copy or move, within one channel or across two. */
    private function transfer(): void
    {
        Progress::sweep();

        $sourceId = $this->request->str('from');
        $targetId = $this->request->str('to');
        $targetDir = $this->request->str('path');
        $move = $this->request->bool('move');
        $conflict = $this->request->str('conflict', Copier::ON_CONFLICT_ASK);

        /** @var list<array{path:string,dir:bool}> $items */
        $items = [];
        foreach ($this->request->arr('items') as $item) {
            if (is_array($item) && isset($item['path'])) {
                $items[] = ['path' => (string) $item['path'], 'dir' => (bool) ($item['dir'] ?? false)];
            }
        }

        if ($items === []) {
            Response::fail('Nothing was selected to transfer.', null, 400);
        }

        $source = $this->session->channel($sourceId);
        $destination = $sourceId === $targetId ? $source : $this->session->channel($targetId);

        // Refuse to drop a folder inside itself: the copy would never terminate.
        foreach ($items as $item) {
            if ($item['dir'] && $sourceId === $targetId && Path::contains($item['path'], $targetDir)) {
                Response::fail(
                    'A folder cannot be moved inside itself.',
                    Path::basename($item['path']) . ' contains the destination.',
                    400,
                );
            }
        }

        $token = $this->request->str('token');
        $progress = $token !== '' ? new Progress($token) : null;

        // Same channel, plain move: the protocol's own rename is instant.
        if ($sourceId === $targetId && $move) {
            $moved = 0;
            $failed = [];

            foreach ($items as $item) {
                try {
                    if (Path::parent($item['path']) === Path::normalize($targetDir)) {
                        continue;
                    }
                    $this->moveWithin($source, $item['path'], $targetDir);
                    ++$moved;
                } catch (ChannelException $e) {
                    $failed[] = ['path' => $item['path'], 'reason' => $e->getMessage()];
                }
            }

            $progress?->write(['stage' => 'Done', 'done' => true, 'filesDone' => $moved, 'filesTotal' => $moved]);
            Response::ok(['files' => $moved, 'bytes' => 0, 'skipped' => $failed]);
        }

        // Same-channel WebDAV copy: let the server do it natively.
        if ($sourceId === $targetId && !$move && $source instanceof WebdavChannel) {
            $copied = 0;
            $failed = [];

            foreach ($items as $item) {
                $to = Path::join($targetDir, Path::basename($item['path']));
                try {
                    $source->copy($item['path'], $to);
                    ++$copied;
                } catch (ChannelException $e) {
                    $failed[] = ['path' => $item['path'], 'reason' => $e->getMessage()];
                }
            }

            $progress?->write(['stage' => 'Done', 'done' => true, 'filesDone' => $copied, 'filesTotal' => $copied]);
            Response::ok(['files' => $copied, 'bytes' => 0, 'skipped' => $failed]);
        }

        set_time_limit(0);
        ignore_user_abort(true);

        $copier = new Copier($source, $destination, $progress, $conflict);
        $result = $copier->run($items, $targetDir, $move);

        Response::ok($result);
    }

    private function pollProgress(): void
    {
        $progress = new Progress($this->request->str('token'));
        Response::ok(['progress' => $progress->read()]);
    }

    private function cancelTransfer(): void
    {
        $progress = new Progress($this->request->str('token'));
        $progress->cancel();
        Response::ok();
    }

    private function humanBytes(int $bytes): string
    {
        if ($bytes >= PHP_INT_MAX) {
            return 'unlimited';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $value = (float) $bytes;

        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            ++$i;
        }

        return ($value >= 10 || $i === 0 ? number_format($value, 0) : number_format($value, 1)) . ' ' . $units[$i];
    }
}
