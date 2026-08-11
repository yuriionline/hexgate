<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Hexgate\Config;
use Hexgate\Session;

mb_internal_encoding('UTF-8');

$session = new Session();
$config = Config::get();
$locked = !$session->isUnlocked();
$version = '1.0.0';

/**
 * Newest mtime across the JS modules.
 *
 * `app.js` imports `./api.js` and friends as bare relative paths, so a version
 * only on the entry script leaves every other module cached forever. One shared
 * stamp on the whole module graph means editing any file invalidates all of it.
 */
function moduleVersion(): string
{
    static $stamp = null;
    if ($stamp !== null) {
        return $stamp;
    }

    $newest = 0;
    foreach ((array) glob(__DIR__ . '/assets/js/*.js') as $file) {
        $newest = max($newest, (int) @filemtime((string) $file));
    }

    return $stamp = (string) ($newest ?: time());
}

/** Cache-bust static assets on change without a build step. */
function asset(string $path): string
{
    $file = __DIR__ . '/' . ltrim($path, '/');
    $stamp = is_file($file) ? (string) filemtime($file) : '0';

    if (str_starts_with($path, 'assets/js/')) {
        $stamp = moduleVersion();
    }

    return htmlspecialchars($path . '?v=' . $stamp, ENT_QUOTES);
}

function icon(string $name, int $size = 16, string $class = ''): string
{
    $body = Hexgate\Ui\Icons::get($name);
    $classAttr = $class !== '' ? ' class="' . htmlspecialchars($class, ENT_QUOTES) . '"' : '';

    return sprintf(
        '<svg%s width="%d" height="%d" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">%s</svg>',
        $classAttr,
        $size,
        $size,
        $body,
    );
}

$boot = [
    'locked' => $locked,
    'csrf' => $locked ? null : $session->csrfToken(),
    'hostEnabled' => $config->bool('host_enabled'),
    'hostJailed' => $config->hostRoot() !== '/',
    'protocols' => $config->protocols(),
    'maxEditBytes' => $config->int('max_edit_bytes'),
    'version' => $version,
];
?>
<!doctype html>
<html lang="en" data-theme="noir">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="dark">
<meta name="robots" content="noindex, nofollow">
<meta name="description" content="Hexgate — a self-hosted web client for FTP, FTPS, SFTP and WebDAV.">
<meta name="theme-color" content="#0d1112">
<title>Hexgate</title>
<link rel="icon" href="<?= asset('assets/img/mark.svg') ?>" type="image/svg+xml">
<link rel="preload" href="<?= asset('assets/fonts/commit-mono-latin-400-normal.woff2') ?>" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="<?= asset('assets/fonts/archivo-variable.woff2') ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= asset('assets/editor/lib/codemirror.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/editor/addon/dialog/dialog.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/editor/addon/fold/foldgutter.css') ?>">
<link rel="stylesheet" href="<?= asset('assets/editor/addon/search/matchesonscrollbar.css') ?>">
<!-- Last, so the chassis wins over CodeMirror's white default. -->
<link rel="stylesheet" href="<?= asset('assets/css/app.css') ?>">
</head>
<body>
<!--
  THESIS: A transfer client where the two ends are equals, not "local" and
  "server". The pane, not a dialog, is the connection. It refuses the FTP-client
  default of a chrome-heavy toolbar strip over two undifferentiated white lists.
  OWN-WORLD: Rack-mounted equipment. Graphite chassis (#0d1112 → #253032),
  engraved mono plate labels, 1px hairlines, no rounded cards. Two signal hues
  that carry meaning: amber = this machine, teal = the far machine. Every accent
  inside a pane inherits its side's hue.
  STORY: The operator sees which end is which before reading a word, connects in
  one dialog, drags between panes, and edits in place without a round trip.
  FIRST VIEWPORT: 46px rail; two equal panes under it, each with a lamp + protocol
  plate + path row; the host pane already listing, the remote pane holding a
  single Connect action at its centre. Transfer dock and status strip pinned low.
  FORM: Rack equipment panel, chosen from the operator's own scene (pinned by the
  user as Terminal Noir; no roll).
  FINISH: unreviewed and undocumented is unfinished; this build ends with the
  finish review, the verdict, and DESIGN.md
-->

<div class="boot" id="boot" aria-hidden="true">
  <?= icon('hexgate', 44, 'boot__mark') ?>
</div>

<!-- ===================== gate ===================== -->
<div class="gate" id="gate"<?= $locked ? '' : ' hidden' ?>>
  <form class="gate__panel" id="gate-form" autocomplete="off">
    <div class="gate__brand">
      <?= icon('hexgate', 40) ?>
      <h1>Hexgate</h1>
      <p>This gateway is password protected.</p>
    </div>
    <div class="field">
      <label for="gate-password">Access password</label>
      <input class="input" id="gate-password" name="password" type="password"
             autocomplete="current-password" required autofocus>
    </div>
    <div class="warn" id="gate-error" hidden>
      <?= icon('alert', 15) ?>
      <span></span>
    </div>
    <button class="btn btn--primary btn--lg btn--block" type="submit">
      <?= icon('unlock', 15) ?> Unlock
    </button>
  </form>
</div>

<!-- ===================== app ===================== -->
<div class="app" id="app"<?= $locked ? ' hidden' : '' ?>>

  <header class="rail">
    <div class="brand">
      <?= icon('hexgate', 22, 'brand__mark') ?>
      <span class="brand__name">HEXGATE</span>
    </div>

    <div class="switcher" role="group" aria-label="Which pane to show">
      <button type="button" data-mobile-pane="host" aria-pressed="true">Host</button>
      <button type="button" data-mobile-pane="remote" aria-pressed="false">Remote</button>
    </div>

    <div class="rail__spacer"></div>

    <div class="rail__group">
      <button class="btn" type="button" data-act="connect">
        <?= icon('plug', 15) ?> Connect
      </button>
    </div>

    <div class="rail__sep rail__desktop-only"></div>

    <div class="rail__group rail__desktop-only">
      <button class="icon-btn" type="button" data-act="toggle-hidden"
              aria-pressed="false" title="Show hidden files (Ctrl+H)" aria-label="Show hidden files">
        <?= icon('eye', 16) ?>
      </button>
      <button class="icon-btn" type="button" data-act="sync-panes"
              title="Open the same path in the other pane" aria-label="Mirror this path in the other pane">
        <?= icon('sync', 16) ?>
      </button>
      <button class="icon-btn" type="button" data-act="refresh-all"
              title="Refresh both panes (F5)" aria-label="Refresh both panes">
        <?= icon('refresh', 16) ?>
      </button>
    </div>

    <div class="rail__sep"></div>

    <div class="rail__group">
      <button class="icon-btn" type="button" data-act="help" title="Keyboard shortcuts (?)" aria-label="Keyboard shortcuts">
        <?= icon('keyboard', 16) ?>
      </button>
      <?php if ($config->gateEnabled()): ?>
      <button class="icon-btn" type="button" data-act="lock" title="Lock Hexgate" aria-label="Lock Hexgate">
        <?= icon('lock', 16) ?>
      </button>
      <?php endif; ?>
    </div>
  </header>

  <main class="workspace" id="workspace" data-mobile="host">
    <?php foreach (['host', 'remote'] as $side): ?>
    <section class="pane" data-side="<?= $side ?>" data-connected="false"
             data-active="<?= $side === 'host' ? 'true' : 'false' ?>"
             aria-label="<?= $side === 'host' ? 'This server' : 'Remote server' ?>">

      <div class="pane__head">
        <span class="pane__lamp" aria-hidden="true"></span>
        <span class="pane__proto" data-el="proto"><?= $side === 'host' ? 'HOST' : 'OFF' ?></span>
        <span class="pane__title" data-el="title"><?= $side === 'host' ? 'This server' : 'Not connected' ?></span>
        <?php if ($side === 'host'): ?>
        <div class="source" role="group" aria-label="Which machine this pane shows" data-el="source">
          <button type="button" data-source="server" aria-pressed="true">Server</button>
          <button type="button" data-source="computer" aria-pressed="false">My computer</button>
        </div>
        <?php endif; ?>
        <div class="pane__head-actions">
          <button class="icon-btn" type="button" data-act="pane-connect"
                  title="Connect this pane" aria-label="Connect this pane">
            <?= icon('plug', 15) ?>
          </button>
          <button class="icon-btn" type="button" data-act="pane-disconnect" disabled
                  title="Disconnect" aria-label="Disconnect this pane">
            <?= icon('unplug', 15) ?>
          </button>
          <button class="icon-btn rail__desktop-only" type="button" data-act="pane-maximize"
                  aria-pressed="false" title="Widen this pane" aria-label="Widen this pane">
            <?= icon('expand', 15) ?>
          </button>
        </div>
      </div>

      <div class="pane__bar">
        <button class="icon-btn" type="button" data-act="back" disabled title="Back (Alt+Left)" aria-label="Back">
          <?= icon('arrow-left', 15) ?>
        </button>
        <button class="icon-btn" type="button" data-act="forward" disabled title="Forward (Alt+Right)" aria-label="Forward">
          <?= icon('arrow-right', 15) ?>
        </button>
        <button class="icon-btn" type="button" data-act="up" disabled title="Up one level (Backspace)" aria-label="Up one level">
          <?= icon('arrow-up', 15) ?>
        </button>

        <nav class="crumbs" data-el="crumbs" aria-label="Path"></nav>

        <button class="icon-btn" type="button" data-act="new-folder" disabled title="New folder (F7)" aria-label="New folder">
          <?= icon('folder-plus', 15) ?>
        </button>
        <button class="icon-btn" type="button" data-act="upload" disabled title="Upload files here" aria-label="Upload files here">
          <?= icon('upload', 15) ?>
        </button>
        <button class="icon-btn" type="button" data-act="refresh" disabled title="Refresh (F5)" aria-label="Refresh this pane">
          <?= icon('refresh', 15) ?>
        </button>

        <div class="pane__progress" data-el="progress" hidden>
          <span class="pane__progress-fill"></span>
        </div>
      </div>

      <div class="listing" data-el="listing" tabindex="0" role="grid"
           aria-label="<?= $side === 'host' ? 'Files on this server' : 'Files on the remote server' ?>"></div>

      <div class="pane__foot">
        <span data-el="tally">—</span>
        <span class="pane__foot-right" data-el="usage"></span>
      </div>
    </section>

    <?php if ($side === 'host'): ?>
    <div class="splitter" id="splitter" role="separator" aria-orientation="vertical"
         aria-label="Resize panes" tabindex="0"></div>
    <?php endif; ?>
    <?php endforeach; ?>
  </main>

  <section class="dock" id="dock" hidden aria-label="Transfers">
    <div class="dock__head">
      <span class="plate">Transfers</span>
      <span class="dock__count" id="dock-count" data-idle="true">0</span>
      <div class="dock__actions">
        <button class="icon-btn" type="button" data-act="clear-jobs" title="Clear finished" aria-label="Clear finished transfers">
          <?= icon('broom', 15) ?>
        </button>
        <button class="icon-btn" type="button" data-act="toggle-dock" aria-expanded="true"
                title="Collapse" aria-label="Collapse the transfer list">
          <?= icon('chevron-down', 15) ?>
        </button>
      </div>
    </div>
    <div class="dock__list" id="dock-list"></div>
  </section>

  <footer class="status">
    <span class="status__msg" id="status-msg">Ready.</span>
    <span class="status__right">
      <span class="kbd rail__desktop-only"><b>F2</b> rename</span>
      <span class="kbd rail__desktop-only"><b>F5</b> refresh</span>
      <span class="kbd rail__desktop-only"><b>Del</b> delete</span>
      <span class="kbd"><b>?</b> keys</span>
    </span>
  </footer>
</div>

<div class="toasts" id="toasts" role="status" aria-live="polite"></div>
<input type="file" id="file-picker" multiple hidden>
<input type="file" id="folder-picker" webkitdirectory directory multiple hidden>

<script>window.HEXGATE_BOOT = <?= json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="<?= asset('assets/editor/lib/codemirror.js') ?>"></script>
<script src="<?= asset('assets/editor/mode/meta.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/mode/loadmode.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/dialog/dialog.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/search/searchcursor.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/search/search.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/search/jump-to-line.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/search/matchesonscrollbar.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/edit/matchbrackets.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/edit/closebrackets.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/comment/comment.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/selection/active-line.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/fold/foldcode.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/fold/foldgutter.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/fold/brace-fold.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/fold/xml-fold.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/fold/indent-fold.js') ?>"></script>
<script src="<?= asset('assets/editor/addon/fold/comment-fold.js') ?>"></script>
<script src="<?= asset('assets/editor/keymap/sublime.js') ?>"></script>
<script type="module" src="module.php?m=app.js&amp;v=<?= htmlspecialchars(moduleVersion(), ENT_QUOTES) ?>"></script>
</body>
</html>
