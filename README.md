<div align="center">

<img src="assets/img/mark.svg" width="72" height="72" alt="Hexgate logo">

# HEXGATE

**A self-hosted file manager for FTP, FTPS, SFTP and WebDAV.**

Browse two filesystems side by side, move files between them without routing
the bytes through your browser, and edit remote source in place.

[Install](#install) · [Configuration](#configuration) · [Security](#security) · [Shortcuts](#keyboard-shortcuts)

</div>

![The Hexgate workspace: a local source folder on the left, a WebDAV release directory on the right](docs/screenshots/workspace.png)

## What it is

Hexgate is a single PHP folder. Upload it, open `index.php`, connect. No
database, no build step, no package manager, no daemon, no CDN.

Two panes sit side by side as equals — not "local" and "remote", but two ends of
the same job. Amber is the machine Hexgate runs on. Teal is the far end. Every
accent inside a pane inherits its side's colour, so you always know which
filesystem you are about to change.

Transfers between panes run on the server. An SFTP-to-WebDAV copy never touches
your browser.

## Features

**Files** — upload files or whole folder trees, download a file or a streamed
ZIP, copy and move between panes, create, rename, delete, change POSIX
permissions, sort, filter dotfiles, preview images, audio and video.

**Editing** — a CodeMirror editor with syntax highlighting, line numbers,
bracket matching, code folding, search, and keyboard save. The language comes
from the filename. The 4 MB default limit is configurable.

**Transfers** — a dock reporting files, bytes, speed, ETA, failures and
cancellation, for every job.

## Connecting

| Protocol | Authentication | Transport | Notes |
| --- | --- | --- | --- |
| **SFTP** | Password or private key | SSH | OpenSSH, PKCS#1 and PKCS#8 keys |
| **FTP** | Username and password | Plain | Passive and active modes |
| **FTPS** | Username and password | TLS | Explicit and implicit; certificate verification |
| **WebDAV** | Basic or digest | HTTPS when the endpoint provides it | Nextcloud, ownCloud, Apache `mod_dav`, IIS, rclone |

![The connection sheet, showing the WebDAV form with URL, port, and credentials](docs/screenshots/connect.png)

The port field shows the number the connection will actually use and follows the
URL as you type it. Set it yourself when the server listens somewhere else.

Hexgate keeps no sockets open between requests. PHP cannot, so each request
rebuilds the channel from a descriptor held in the session.

## Editing remote files

![The built-in editor showing a TypeScript file with syntax highlighting](docs/screenshots/editor.png)

Open any editable file from either pane. Hexgate reads it, detects the language,
and writes it back to the same server on save. Unsaved changes are tracked, and
closing with edits pending asks first.

## Your own computer

The left pane also browses the machine your **browser** is running on, not just
the server. Pick a folder, then work with it exactly like any other side: open,
edit, save, create, rename, delete, and drag files across to a server.

![The left pane showing a folder from the operator's own computer beside a remote server](docs/screenshots/local.png)

Files stay on your machine until you move them. Nothing is uploaded merely to be
opened or edited.

> **Requires Chrome, Edge or Opera, over HTTPS or `localhost`.**
> This uses the File System Access API, which Firefox and Safari do not
> implement. Those browsers show an explanation and can still use Upload.
> Copying a whole folder *down* from a server to your computer is not supported
> yet; individual files are.

## Install

**Requirements**

- PHP **8.1+**
- Extensions: `curl`, `json`, `mbstring`, `openssl`, `simplexml`
- Any web server that runs PHP
- HTTPS for anything network-facing

No `ext-ftp`, `ext-ssh2` or `ext-zip` needed. The FTP client, SFTP library, ZIP
writer, editor and fonts are bundled.

**Steps**

1. Download or clone this repository.
2. Upload the whole folder to your web space.
3. Open it in a browser.

```text
https://files.example.com/hexgate/
```

Keep `assets/`, `lib/` and `src/` beside `index.php`.

Locally:

```bash
php -S 127.0.0.1:8080
```

## Configuration

Hexgate runs with no config file. For anything network-facing, copy
`config.sample.php` to `config.php` and lock it down before connecting real
systems.

```php
<?php

return [
    // The root of the "This server" pane.
    'host_root' => '/var/www',
    'host_start' => '/',
    'host_enabled' => true,

    // Plain text works. A password_hash() value is better.
    'gate_password' => '$2y$12$replace_with_your_password_hash',

    'max_edit_bytes' => 4 * 1024 * 1024,
    'max_upload_bytes' => 2 * 1024 * 1024 * 1024,
    'timeout' => 20,
    'session_lifetime' => 7200,

    'protocols' => ['sftp', 'ftp', 'ftps', 'webdav'],
];
```

Generate a password hash:

```bash
php -r "echo password_hash('choose-a-long-password', PASSWORD_DEFAULT), PHP_EOL;"
```

| Key | Default | Purpose |
| --- | --- | --- |
| `host_root` | `/` | Confines the host pane to one tree |
| `host_start` | `/` | Opening path, relative to `host_root` |
| `host_enabled` | `true` | Enables the host filesystem pane |
| `gate_password` | `null` | Shared password required to open Hexgate |
| `max_edit_bytes` | `4194304` | Largest file the editor will load |
| `max_upload_bytes` | `2147483648` | Upload ceiling |
| `timeout` | `20` | Remote network timeout, seconds |
| `session_lifetime` | `7200` | Idle session lifetime, seconds |
| `protocols` | all four | Protocols offered in the connect sheet |

### Upload limits

The real limit is the smallest of: `max_upload_bytes`, `upload_max_filesize`,
`post_max_size`, and your web server or proxy body limit.

```ini
upload_max_filesize = 2G
post_max_size = 2050M
max_execution_time = 0
max_input_time = 0
memory_limit = 256M
```

Transfers are streamed, so `memory_limit` does not need to match the file size.

## Drag and drop

- Drop files from your desktop into a pane to upload them.
- Drop a folder to keep its structure.
- Drag a row to the other pane to copy it.
- Hold `Shift` while dropping across panes to move instead.
- Drag within a pane to move into a subfolder; hold `Ctrl`/`Cmd` to copy.

## Keyboard shortcuts

| Key | Action |
| --- | --- |
| `↑` `↓` | Move the cursor |
| `Enter` | Open the folder or file |
| `Backspace` | Up one level |
| `Alt` + `←` / `→` | Back and forward |
| `Tab` | Switch pane |
| `A`–`Z` | Jump to a name |
| `Shift` + click | Extend the selection |
| `Space` | Toggle the row under the cursor |
| `F2` | Rename |
| `F4` | Edit |
| `F5` | Copy to the other pane, or refresh when nothing is selected |
| `Shift` + `F5` | Refresh both panes |
| `F6` | Move to the other pane |
| `F7` | New folder |
| `F9` | Permissions |
| `Delete` | Delete |
| `Ctrl`/`Cmd` + `C` `X` `V` | Copy, cut, paste |
| `Ctrl`/`Cmd` + `D` | Download |
| `Ctrl`/`Cmd` + `H` | Show or hide dotfiles |
| `Ctrl`/`Cmd` + `I` | Properties |
| `Ctrl`/`Cmd` + `K` | Open the connect sheet |
| `Ctrl`/`Cmd` + `L` | Type a path |
| `?` | The shortcut list |

## On a phone

One pane at a time, with a Host/Remote switch in the top bar. Rows and controls
grow for touch, and lower-priority columns drop away.

<p align="center">
  <img src="docs/screenshots/mobile.png" width="360" alt="Hexgate on a phone, showing a single pane with a Host and Remote switcher">
</p>

## Security

Hexgate controls files and holds remote credentials in a PHP session. Treat it
as an administration tool.

Before putting it on a network:

1. Use HTTPS.
2. Set a hashed `gate_password`.
3. Point `host_root` at the smallest tree that works, or disable the host pane.
4. Keep the bundled `.htaccess` (Apache) or `web.config` (IIS).
5. Put it behind a VPN, identity-aware proxy, or web-server login.
6. Turn off protocols you do not use.
7. Run PHP as a dedicated account with limited filesystem rights.

On Nginx, or anywhere `.htaccess` and `web.config` are ignored, block HTTP access
to:

```text
src/
lib/
bootstrap.php
config.php
config.sample.php
```

Keep `index.php`, `api.php` and `assets/` reachable.

**Sessions.** Nothing is written to a database. Passwords and private keys live
in the PHP session until you lock Hexgate or it expires. Many PHP installs store
sessions as files — use a memory-backed handler such as Redis if credentials must
not touch disk.

**Protocols.** Plain FTP sends credentials and data in the clear; prefer SFTP or
FTPS. Keep certificate verification on except for a known internal host. Hexgate
keeps no SSH `known_hosts`, so use SFTP over a trusted network. WebDAV has no
POSIX `chmod`, and FTP `SITE CHMOD` may be refused by the server.

## Architecture

One channel contract for every filesystem:

```text
index.php                   application shell
api.php                     JSON, upload, download and ZIP endpoint
module.php                  serves browser modules with one cache stamp
assets/                     CSS, JavaScript, editor, fonts
assets/js/local.js          the operator's own machine, as a channel
assets/js/channel.js        routes each call to a server or the browser
bootstrap.php               bundled class loader
src/Channel/                local, FTP, SFTP and WebDAV adapters
src/Transfer/               cross-channel copy and progress
src/Support/ZipStream.php   streamed ZIP writer
lib/                        bundled SFTP support
config.sample.php           optional configuration
```

Every request rebuilds its channel from the session descriptor. No FTP, SSH or
WebDAV socket survives between HTTP requests.

## Browser support

Current Chrome, Edge, Firefox and Safari. Keyboard navigation, visible focus,
reduced-motion support, touch targets and single-pane layout are all in place.
Browsing your own computer is Chromium-only, as noted above.

## License

[MIT](LICENSE). Bundled libraries keep their own licenses in `lib/` and
`assets/editor/`.
