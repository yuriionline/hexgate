# Hexgate

Hexgate is a self-hosted web file-transfer client for PHP 8.1+. It puts the
filesystem of the machine running Hexgate beside an FTP, FTPS, SFTP, or WebDAV
server, then lets you browse, edit, upload, download, copy, move, rename, delete,
and change permissions without installing a desktop client.

The interface is keyboard-first and supports desktop file/folder drops,
pane-to-pane drag and drop, server-side remote transfers, streamed ZIP downloads,
and direct text editing with syntax highlighting.

## Requirements

- PHP 8.1 or newer
- PHP extensions: `curl`, `json`, `mbstring`, `openssl`, `simplexml`
- Any ordinary PHP web host
- HTTPS for any deployment that is not strictly local

Hexgate does **not** require `ext-ftp`, `ext-ssh2`, or `ext-zip`:

- FTP and FTPS use Hexgate's socket client.
- SFTP uses the vendored pure-PHP `phpseclib` package.
- ZIP files are streamed without staging the whole archive on disk.

## Install

1. Upload the complete `hexgate` folder to your PHP web space.
2. Open that folder in a browser.

That is all. There are no commands to run, no package manager, no database, no
build process, and no installer. SFTP, the editor, fonts, and every browser asset
are already bundled.

For a public server, optionally copy `config.sample.php` to `config.php` and set
an access password plus a restrictive host root. Hexgate also works without a
`config.php` file.

For a quick local-only test:

```sh
php -S 127.0.0.1:8080
```

Then open `http://127.0.0.1:8080`.

## Configuration

Configuration is optional. To override the defaults, copy `config.sample.php` to
`config.php` in the uploaded folder and edit it. The file must return an array.

```php
<?php

return [
    'host_root' => '/var/www',
    'host_start' => '/',
    'host_enabled' => true,
    'gate_password' => '$2y$12$replace_this_with_a_real_password_hash',
    'max_edit_bytes' => 4 * 1024 * 1024,
    'max_upload_bytes' => 2 * 1024 * 1024 * 1024,
    'timeout' => 20,
    'session_lifetime' => 7200,
    'protocols' => ['sftp', 'ftp', 'ftps', 'webdav'],
];
```

Generate a password hash with:

```sh
php -r "echo password_hash('choose-a-long-password', PASSWORD_DEFAULT), PHP_EOL;"
```

### Host jail

`host_root` is the root shown as **This server**. Set it to the smallest directory
the operator needs. For example, `/var/www` exposes sites beneath that directory
but not `/etc`, `/home`, or the rest of the host.

Leaving `host_root` as `null` exposes every path the PHP process can read or
write. This is useful for a localhost administration tool and unsafe for a
network-facing default.

Set `host_enabled` to `false` when Hexgate should only connect remote services.

### Credentials and sessions

Connection passwords and private keys are not stored in Hexgate configuration or
a database. They are held in the PHP session and are removed when the session is
locked or expires.

The phrase "session-only" does not guarantee RAM-only storage: PHP commonly
stores sessions as files. To prevent remote credentials from reaching disk,
configure PHP to use a memory-backed session handler such as Redis and protect
that service appropriately. This is controlled by `session.save_handler` and
`session.save_path` in PHP, not by Hexgate.

The optional `gate_password` protects the application itself with one shared
password. It is not a multi-user account system. For an internet-reachable
deployment, also put Hexgate behind a VPN, identity-aware proxy, or web-server
authentication.

## Web-Server Protection

Keep the included `.htaccess` on Apache or `web.config` on IIS. They disable
directory browsing and block direct HTTP access to configuration and runtime
library folders.

On Nginx or another server that ignores those files, deny direct access to
`src/`, `lib/`, `bootstrap.php`, `config.php`, and `config.sample.php` in the
virtual-host configuration. `index.php`, `api.php`, and `assets/` must remain
public.

## PHP Limits

Browser uploads are bounded by all three values:

- Hexgate's `max_upload_bytes`
- PHP's `upload_max_filesize`
- PHP's `post_max_size`

`post_max_size` must be slightly larger than `upload_max_filesize` because a
multipart request includes headers and form fields.

Example `php.ini` values for 2 GB uploads:

```ini
upload_max_filesize = 2G
post_max_size = 2050M
max_execution_time = 0
max_input_time = 0
memory_limit = 256M
```

Large transfers are streamed and do not require an equally large
`memory_limit`. Web-server and reverse-proxy body-size and timeout limits still
apply. For Nginx, set an appropriate `client_max_body_size`.

The editor has a separate `max_edit_bytes` ceiling because editing loads the
whole text file into the browser and PHP process.

## Connections

### SFTP

Enter the SSH host, port, username, and either a password or private key.
OpenSSH, PKCS#1, and PKCS#8 private keys are supported. Encrypted keys require
their passphrase.

Hexgate currently authenticates the server using the SSH protocol's negotiated
host key but does not maintain a persisted `known_hosts` database. Use SFTP over
a trusted network/VPN or place Hexgate where the target's network identity is
already controlled.

### FTP and FTPS

Plain FTP sends credentials and data without encryption. Prefer SFTP or FTPS.

FTPS supports:

- Explicit TLS (`AUTH TLS`), normally on port 21
- Implicit TLS, normally on port 990
- Certificate verification, enabled by default
- Passive mode, enabled by default

Disable certificate verification only for a known internal server with a
self-signed certificate. Active FTP requires an inbound data connection and is
usually unsuitable behind NAT.

### WebDAV

Use the full DAV endpoint, not the service's normal web page. A Nextcloud URL is
typically:

```text
https://cloud.example.com/remote.php/dav/files/USERNAME
```

Nextcloud and ownCloud commonly require an app password.

## Using Hexgate

- Double-click or press `Enter` to open a folder or editable file.
- Drag files between panes to copy. Hold `Shift` while dropping across panes to
  move; within one pane, dragging to another folder moves by default.
- Drop files or folders from the operating system into either pane to upload.
- Right-click a selection for edit, transfer, download, rename, permissions,
  properties, and delete actions.
- Press `F5` with a selection to copy to the other pane; press `F6` to move.
- Press `F4` to edit, `F2` to rename, `F7` for a folder, and `F9` for permissions.
- Press `?` for the full keyboard reference.

Folders and multi-file selections download as streamed ZIP archives. A single
file downloads directly.

## Protocol Differences

Not every operation exists on every protocol:

- WebDAV has no POSIX `chmod`; permissions are managed by the WebDAV service.
- FTP `SITE CHMOD` is server-specific. Hexgate offers it when the server exposes
  Unix-style modes or advertises support, but the server may still refuse it.
- SFTP disk usage depends on the optional OpenSSH `statvfs` extension. The pane
  simply omits its disk gauge when the server does not support it.
- Windows/NTFS does not expose POSIX mode bits even if a test FTP/SFTP server
  accepts a chmod request.

## Security Checklist

Before network deployment:

- Keep the included `.htaccess` or `web.config` file. On Nginx, add equivalent
  deny rules as described above.
- Use HTTPS.
- Set a hashed `gate_password`.
- Set a restrictive `host_root`, or disable the host pane.
- Put the application behind a VPN, reverse-proxy login, or web-server auth.
- Prefer Redis or another memory-backed PHP session handler when remote secrets
  must not be written to disk.
- Disable protocols you do not use.
- Keep PHP and cURL/OpenSSL updated.
- Run the PHP/web-server account with only the filesystem permissions it needs.
- Do not disable FTPS/WebDAV certificate verification outside a controlled
  internal environment.

## Architecture

`Hexgate\Channel\Channel` is the common contract for the host filesystem and all
remote protocols. The UI sends JSON or multipart requests to `api.php`.
Each HTTP request reconstructs and connects the requested channel from the
session descriptor; remote sockets are not held between requests.

Pane-to-pane transfers run on the Hexgate server. For example, an SFTP-to-WebDAV
copy opens both channels server-side and streams through a bounded temporary
buffer, so the bytes do not travel through the browser.

Important paths:

```text
index.php                        application shell
api.php                          JSON and streaming endpoint
assets/                          browser application, editor and fonts
bootstrap.php                    bundled runtime class loader
lib/                             bundled SFTP support code
src/Channel/                     protocol adapters
src/Transfer/                    cross-channel copier and progress
src/Support/ZipStream.php        streaming ZIP writer
config.sample.php                optional deployment settings
```

## Bundled Components

The SFTP implementation, CodeMirror editor, and fonts ship in the uploaded
folder. Hexgate makes no CDN requests at runtime and does not need Composer.

## License

MIT. See `LICENSE`.
