/**
 * Drag and drop.
 *
 * Three flows share this file:
 *   1. Pane → pane (and pane → folder row): an internal drag, tracked with a
 *      module-level payload because DataTransfer cannot be read during
 *      dragover in any browser.
 *   2. OS → pane: files and whole folder trees from the desktop, walked via
 *      the webkitGetAsEntry API so directory structure survives.
 *   3. Pane → OS: HTML5 native drag-out, which browsers only support for a
 *      single file, so the ghost tells the truth about that.
 */

import { $, el, P, throttle } from './module.php?m=util.js&v=__HEXGATE_V__';
import { icon } from './module.php?m=icons.js&v=__HEXGATE_V__';
import { isLocal } from './module.php?m=channel.js&v=__HEXGATE_V__';

/** The current internal drag, or null. */
let payload = null;
let ghost = null;

export function currentDrag() {
  return payload;
}

/* ========================================================================
   Ghost
   ======================================================================== */

function makeGhost(count, name) {
  ghost = el(
    'div',
    { class: 'ghost' },
    el('span', { html: icon(count > 1 ? 'copy' : 'file', 14) }),
    el('span', { text: count > 1 ? `${count} items` : name }),
    count > 1 ? el('span', { class: 'ghost__count', text: String(count) }) : null,
  );
  document.body.append(ghost);
}

const moveGhost = throttle((x, y) => {
  if (ghost) ghost.style.transform = `translate(${x + 14}px, ${y + 14}px)`;
}, 16);

function killGhost() {
  ghost?.remove();
  ghost = null;
}

/* ========================================================================
   OS file tree walking
   ======================================================================== */

/**
 * Turn a DataTransfer into a flat list of { file, relativePath }, descending
 * into dropped directories where the browser exposes them.
 */
export async function readDropped(dataTransfer) {
  const items = Array.from(dataTransfer.items || []);
  const entries = items
    .map((item) => (item.kind === 'file' && item.webkitGetAsEntry ? item.webkitGetAsEntry() : null))
    .filter(Boolean);

  if (entries.length === 0) {
    return Array.from(dataTransfer.files || []).map((file) => ({ file, relativePath: '' }));
  }

  const out = [];
  await Promise.all(entries.map((entry) => walkEntry(entry, '', out)));
  return out;
}

async function walkEntry(entry, prefix, out) {
  if (entry.isFile) {
    const file = await new Promise((resolve, reject) => entry.file(resolve, reject)).catch(() => null);
    if (file) out.push({ file, relativePath: prefix ? `${prefix}/${entry.name}` : '' });
    return;
  }

  if (!entry.isDirectory) return;

  const dirPath = prefix ? `${prefix}/${entry.name}` : entry.name;
  const reader = entry.createReader();

  // readEntries returns at most 100 per call; keep reading until it is empty.
  const children = [];
  for (;;) {
    const batch = await new Promise((resolve) => reader.readEntries(resolve, () => resolve([])));
    if (!batch.length) break;
    children.push(...batch);
  }

  await Promise.all(children.map((child) => walkEntry(child, dirPath, out)));
}

/* ========================================================================
   Wiring
   ======================================================================== */

export function wirePane(pane, app) {
  const list = pane.el.listing;

  /* ---- source: dragging rows out --------------------------------------- */

  list.addEventListener('dragstart', (e) => {
    const row = e.target.closest('[data-index]');
    if (!row) return;

    const index = Number(row.dataset.index);
    if (index < 0) {
      e.preventDefault();
      return;
    }

    if (!pane.selection.has(index)) {
      pane.selectOnly(index);
      pane.paintSelection();
    }

    const items = pane.selected();
    if (items.length === 0) {
      e.preventDefault();
      return;
    }

    payload = { pane, items };

    e.dataTransfer.effectAllowed = 'copyMove';
    e.dataTransfer.setData('text/plain', items.map((i) => i.path).join('\n'));

    // Native drag-out to the desktop works for exactly one file, and only in
    // Chromium. Advertising it for a folder or a multi-selection would lie.
    // A file already on this machine has no server URL to hand over.
    if (items.length === 1 && !items[0].dir && !isLocal(pane.channel)) {
      const url = new URL(
        `api.php?action=download&channel=${encodeURIComponent(pane.channel)}&path=${encodeURIComponent(items[0].path)}`,
        location.href,
      ).href;
      try {
        e.dataTransfer.setData(
          'DownloadURL',
          `application/octet-stream:${items[0].name}:${url}`,
        );
      } catch {
        /* Firefox rejects DownloadURL; the in-app drop still works */
      }
    }

    // A transparent 1px image suppresses the browser's own ghost so ours shows.
    const blank = new Image();
    blank.src =
      'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
    e.dataTransfer.setDragImage(blank, 0, 0);

    makeGhost(items.length, items[0].name);
    document.body.style.cursor = 'grabbing';
  });

  list.addEventListener('drag', (e) => {
    if (e.clientX || e.clientY) moveGhost(e.clientX, e.clientY);
  });

  list.addEventListener('dragend', () => {
    payload = null;
    killGhost();
    document.body.style.cursor = '';
    clearDropMarks();
  });

  /* ---- target: dropping onto this pane --------------------------------- */

  let depth = 0;

  const markRow = (row) => {
    clearDropMarks();
    if (row) row.dataset.drop = 'true';
    else list.dataset.drop = 'true';
  };

  list.addEventListener('dragenter', (e) => {
    if (!pane.connected) return;
    e.preventDefault();
    depth += 1;
  });

  list.addEventListener('dragover', (e) => {
    if (!pane.connected) return;
    e.preventDefault();

    const internal = payload !== null;
    const row = e.target.closest('[data-index]');
    const index = row ? Number(row.dataset.index) : null;
    const entry = index !== null && index >= 0 ? pane.entries[index] : null;
    const overFolder = entry?.dir === true || index === -1;

    if (internal) {
      // Same pane, same folder, and not onto a subfolder: nothing to do.
      if (payload.pane === pane && !overFolder) {
        e.dataTransfer.dropEffect = 'none';
        clearDropMarks();
        return;
      }
      // Refuse dropping a folder into itself.
      if (
        entry &&
        payload.pane === pane &&
        payload.items.some((i) => i.dir && P.contains(i.path, entry.path))
      ) {
        e.dataTransfer.dropEffect = 'none';
        clearDropMarks();
        return;
      }
      e.dataTransfer.dropEffect = e.ctrlKey || e.metaKey ? 'copy' : payload.pane === pane ? 'move' : 'copy';
    } else {
      e.dataTransfer.dropEffect = 'copy';
    }

    markRow(overFolder ? row : null);
  });

  list.addEventListener('dragleave', (e) => {
    depth -= 1;
    if (depth <= 0) {
      depth = 0;
      clearDropMarks();
    }
  });

  list.addEventListener('drop', async (e) => {
    e.preventDefault();
    e.stopPropagation();
    depth = 0;
    clearDropMarks();

    if (!pane.connected) return;

    const row = e.target.closest('[data-index]');
    const index = row ? Number(row.dataset.index) : null;
    const entry = index !== null && index >= 0 ? pane.entries[index] : null;

    let targetDir = pane.path;
    if (entry?.dir) targetDir = entry.path;
    else if (index === -1) targetDir = P.parent(pane.path);

    /* internal: pane to pane */
    if (payload) {
      const source = payload.pane;
      const items = payload.items;
      payload = null;
      killGhost();
      document.body.style.cursor = '';

      // A move within one pane into the folder it already sits in is a no-op.
      if (source === pane && P.normalize(targetDir) === P.normalize(source.path) && !e.ctrlKey) {
        return;
      }

      const move = source === pane ? !e.ctrlKey && !e.metaKey : e.shiftKey;

      await app.transfers.transfer({
        from: source,
        to: pane,
        items,
        targetDir,
        move,
      });
      return;
    }

    /* external: the operating system */
    const files = await readDropped(e.dataTransfer);
    if (files.length === 0) return;

    app.transfers.acceptFiles(pane, targetDir, files);
  });
}

function clearDropMarks() {
  document.querySelectorAll('[data-drop="true"]').forEach((n) => n.removeAttribute('data-drop'));
}

/* ========================================================================
   Whole-window drop veil
   ======================================================================== */

/**
 * When files come in from the desktop but not over a pane, show a target that
 * names exactly where they will land.
 */
export function wireWindowDrop(app) {
  let veil = null;
  let depth = 0;

  const isFileDrag = (e) =>
    Array.from(e.dataTransfer?.types || []).includes('Files') && payload === null;

  const show = () => {
    if (veil) return;
    const pane = app.activePane;
    veil = el(
      'div',
      { class: 'drop-veil' },
      el(
        'div',
        { class: 'drop-veil__frame' },
        el('span', { html: icon('upload', 30) }),
        el('h3', { text: `Drop to upload to ${pane?.name || 'the active pane'}` }),
        el('p', { text: pane?.path || '' }),
      ),
    );
    document.body.append(veil);
  };

  const hide = () => {
    veil?.remove();
    veil = null;
    depth = 0;
  };

  window.addEventListener('dragenter', (e) => {
    if (!isFileDrag(e)) return;
    depth += 1;
    show();
  });

  window.addEventListener('dragover', (e) => {
    if (isFileDrag(e)) e.preventDefault();
  });

  window.addEventListener('dragleave', () => {
    depth -= 1;
    if (depth <= 0) hide();
  });

  window.addEventListener('drop', async (e) => {
    if (!isFileDrag(e)) {
      hide();
      return;
    }
    e.preventDefault();
    hide();

    // A drop that landed on a pane was already handled and stopped propagation.
    if (e.defaultPrevented && e.target.closest('.listing')) return;

    const pane = app.activePane;
    if (!pane?.connected) return;

    const files = await readDropped(e.dataTransfer);
    if (files.length) app.transfers.acceptFiles(pane, pane.path, files);
  });
}
