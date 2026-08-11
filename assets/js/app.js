/**
 * Hexgate — application shell.
 *
 * Owns the two panes, the global keyboard map, the context menu, the clipboard,
 * and every dialog that is not a pane's own business.
 */

import { $, $$, el, bytes, fullDate, P, perms, MOD, modKey, uid } from './module.php?m=util.js&v=__HEXGATE_V__';
import { icon, iconEl } from './module.php?m=icons.js&v=__HEXGATE_V__';
import { api, setCsrf, downloadViaForm, streamUrl } from './module.php?m=api.js&v=__HEXGATE_V__';
import * as channel from './module.php?m=channel.js&v=__HEXGATE_V__';
import {
  LocalChannel,
  LOCAL_CHANNEL,
  localSupported,
  localUnsupportedReason,
} from './module.php?m=local.js&v=__HEXGATE_V__';
import {
  status,
  toast,
  toastError,
  dialog,
  confirmDialog,
  promptDialog,
  contextMenu,
  closeMenu,
  closeDialog,
  hasDialog,
} from './module.php?m=ui.js&v=__HEXGATE_V__';
import { Pane } from './module.php?m=pane.js&v=__HEXGATE_V__';
import { Transfers } from './module.php?m=transfers.js&v=__HEXGATE_V__';
import { Editor } from './module.php?m=editor.js&v=__HEXGATE_V__';
import { openConnectDialog } from './module.php?m=connect.js&v=__HEXGATE_V__';
import { wirePane, wireWindowDrop } from './module.php?m=dnd.js&v=__HEXGATE_V__';

class App {
  constructor(boot) {
    this.boot = boot;
    this.showHidden = localStorage.getItem('hexgate.hidden') === '1';
    this.clipboard = null;
    this.panes = {};
    this.activePane = null;
    this.solo = null;

    setCsrf(boot.csrf);

    this.transfers = new Transfers(this);
    this.editor = new Editor(this);

    this.mountPanes();
    this.wireRail();
    this.wireKeyboard();
    this.wireSplitter();
    this.wirePickers();
    wireWindowDrop(this);

    this.syncHiddenButton();
  }

  /* ==================================================================== */
  /* setup                                                                */
  /* ==================================================================== */

  mountPanes() {
    for (const side of ['host', 'remote']) {
      const root = document.querySelector(`.pane[data-side="${side}"]`);
      const pane = new Pane(root, side, this);
      this.panes[side] = pane;
      wirePane(pane, this);
    }

    this.activePane = this.panes.host;
    this.setActive(this.panes.host);

    if (this.boot.hostEnabled) {
      this.panes.host.connect('local', { name: 'This server', protocol: 'local', home: '/' });
    } else {
      this.panes.host.root.dataset.connected = 'false';
      this.panes.host.render();
    }

    this.panes.remote.render();
    this.panes.remote.syncToolbar();
    this.syncSourceSwitch();
  }

  /* ---- this computer --------------------------------------------------- */

  /**
   * Swap the host pane between the server Hexgate runs on and the machine the
   * browser is on. The browser hands out one folder at a time and only after an
   * explicit gesture, so picking is part of switching.
   */
  async setHostSource(pane, source) {
    if (!pane.isHost) return;

    if (source === 'server') {
      if (!pane.isBrowser) return;
      channel.unregisterLocal();
      this.localChannel = null;

      if (this.boot.hostEnabled) {
        await pane.connect('local', { name: 'This server', protocol: 'local', home: '/' });
      } else {
        pane.disconnect();
      }
      this.syncSourceSwitch();
      status('Showing the server Hexgate runs on.');
      return;
    }

    if (!localSupported()) {
      const why = localUnsupportedReason();
      toast(why.title, why.hint, 'warn', 8000);
      this.syncSourceSwitch();
      return;
    }

    let local;
    try {
      local = await LocalChannel.pick();
    } catch (err) {
      // Dismissing the picker is a decision, not a failure.
      if (err?.name !== 'AbortError') toastError(err);
      this.syncSourceSwitch();
      return;
    }

    this.localChannel = local;
    channel.registerLocal(local);

    await pane.connect(LOCAL_CHANNEL, {
      name: local.name,
      protocol: 'local',
      label: `${local.name} · this computer`,
      home: '/',
    });

    this.syncSourceSwitch();
    status(`Showing ${local.name} from this computer.`, 'good');
  }

  /** Keep the switch, and its availability, in step with the pane. */
  syncSourceSwitch() {
    const pane = this.panes.host;
    const box = pane?.el.source;
    if (!box) return;

    const active = pane.isBrowser ? 'computer' : 'server';
    box.querySelectorAll('[data-source]').forEach((btn) => {
      btn.setAttribute('aria-pressed', btn.dataset.source === active ? 'true' : 'false');
    });

    const serverBtn = box.querySelector('[data-source="server"]');
    if (serverBtn && !this.boot.hostEnabled) {
      serverBtn.disabled = !pane.isBrowser;
      serverBtn.title = 'The host filesystem is switched off in config.php.';
    }

    const computerBtn = box.querySelector('[data-source="computer"]');
    if (computerBtn && !localSupported()) {
      const why = localUnsupportedReason();
      computerBtn.title = `${why.title} ${why.hint}`;
    }
  }

  wireRail() {
    const on = (act, fn) => {
      $$(`.rail [data-act="${act}"]`).forEach((b) => b.addEventListener('click', fn));
    };

    on('connect', () => this.openConnect(this.panes.remote));
    on('toggle-hidden', () => this.toggleHidden());
    on('refresh-all', () => this.refreshAll());
    on('sync-panes', () => this.mirrorPath());
    on('help', () => this.showShortcuts());
    on('lock', () => this.lock());

    $$('[data-mobile-pane]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const side = btn.dataset.mobilePane;
        $('#workspace').dataset.mobile = side;
        $$('[data-mobile-pane]').forEach((b) => {
          b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
        });
        this.setActive(this.panes[side]);
      });
    });
  }

  wirePickers() {
    this.filePicker = $('#file-picker');
    this.folderPicker = $('#folder-picker');

    const handle = (input, useRelative) => {
      input.addEventListener('change', () => {
        const pane = this.uploadTarget || this.activePane;
        const files = Array.from(input.files || []).map((file) => ({
          file,
          relativePath: useRelative ? file.webkitRelativePath || '' : '',
        }));
        input.value = '';
        if (files.length && pane?.connected) {
          // Sends to a server, or copies onto this machine, as the pane requires.
          this.transfers.acceptFiles(pane, pane.path, files);
        }
      });
    };

    handle(this.filePicker, false);
    handle(this.folderPicker, true);
  }

  wireSplitter() {
    const splitter = $('#splitter');
    const workspace = $('#workspace');
    if (!splitter) return;

    const saved = localStorage.getItem('hexgate.split');
    if (saved) workspace.style.gridTemplateColumns = saved;

    let dragging = false;

    const apply = (clientX) => {
      const rect = workspace.getBoundingClientRect();
      const ratio = Math.min(0.82, Math.max(0.18, (clientX - rect.left) / rect.width));
      const columns = `${(ratio * 100).toFixed(2)}% 7px minmax(0, 1fr)`;
      workspace.style.gridTemplateColumns = columns;
      localStorage.setItem('hexgate.split', columns);
    };

    splitter.addEventListener('pointerdown', (e) => {
      dragging = true;
      splitter.dataset.dragging = 'true';
      splitter.setPointerCapture(e.pointerId);
      document.body.style.userSelect = 'none';
      document.body.style.cursor = 'col-resize';
    });

    splitter.addEventListener('pointermove', (e) => {
      if (dragging) apply(e.clientX);
    });

    const stop = (e) => {
      if (!dragging) return;
      dragging = false;
      delete splitter.dataset.dragging;
      splitter.releasePointerCapture?.(e.pointerId);
      document.body.style.userSelect = '';
      document.body.style.cursor = '';
    };

    splitter.addEventListener('pointerup', stop);
    splitter.addEventListener('pointercancel', stop);

    splitter.addEventListener('dblclick', () => {
      workspace.style.gridTemplateColumns = '';
      localStorage.removeItem('hexgate.split');
    });

    splitter.addEventListener('keydown', (e) => {
      const rect = workspace.getBoundingClientRect();
      const current = this.panes.host.root.getBoundingClientRect().width;
      if (e.key === 'ArrowLeft') {
        e.preventDefault();
        apply(rect.left + current - 32);
      } else if (e.key === 'ArrowRight') {
        e.preventDefault();
        apply(rect.left + current + 32);
      }
    });
  }

  /* ==================================================================== */
  /* pane coordination                                                    */
  /* ==================================================================== */

  setActive(pane) {
    if (!pane || this.activePane === pane) {
      if (pane) pane.root.dataset.active = 'true';
      return;
    }
    this.activePane = pane;
    for (const other of Object.values(this.panes)) {
      other.root.dataset.active = other === pane ? 'true' : 'false';
    }
  }

  get otherPane() {
    return this.activePane === this.panes.host ? this.panes.remote : this.panes.host;
  }

  other(pane) {
    return pane === this.panes.host ? this.panes.remote : this.panes.host;
  }

  onNavigate(pane) {
    if (pane === this.activePane) {
      status(`${pane.name} · ${pane.path}`);
    }
  }

  onSelectionChange() {
    /* the tally already re-renders; hook kept for future status detail */
  }

  toggleSolo(pane, button) {
    const workspace = $('#workspace');
    if (this.solo === pane.side) {
      this.solo = null;
      delete workspace.dataset.solo;
    } else {
      this.solo = pane.side;
      workspace.dataset.solo = pane.side;
    }

    $$('[data-act="pane-maximize"]').forEach((b) => {
      const owner = b.closest('.pane').dataset.side;
      const on = this.solo === owner;
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.innerHTML = icon(on ? 'collapse' : 'expand', 15);
      b.title = on ? 'Restore both panes' : 'Widen this pane';
    });
  }

  refreshAll() {
    for (const pane of Object.values(this.panes)) {
      if (pane.connected) pane.reload();
    }
    status('Refreshed.');
  }

  mirrorPath() {
    const source = this.activePane;
    const target = this.other(source);
    if (!source.connected || !target.connected) {
      toast('Both panes need a connection first.', 'Connect the other pane, then mirror the path.', 'warn');
      return;
    }
    target.go(source.path);
  }

  toggleHidden() {
    this.showHidden = !this.showHidden;
    localStorage.setItem('hexgate.hidden', this.showHidden ? '1' : '0');
    this.syncHiddenButton();
    for (const pane of Object.values(this.panes)) {
      if (pane.connected) pane.render();
    }
    status(this.showHidden ? 'Showing hidden files.' : 'Hidden files are filtered out.');
  }

  syncHiddenButton() {
    const btn = $('[data-act="toggle-hidden"]');
    if (!btn) return;
    btn.setAttribute('aria-pressed', this.showHidden ? 'true' : 'false');
    btn.title = this.showHidden ? 'Hide dotfiles (Ctrl+H)' : 'Show hidden files (Ctrl+H)';
  }

  /* ==================================================================== */
  /* connections                                                          */
  /* ==================================================================== */

  async openConnect(pane) {
    const target = pane && !pane.isHost ? pane : this.panes.remote;

    const result = await openConnectDialog({ protocols: this.boot.protocols });
    if (!result) return;

    // Replacing a live connection should not leak the old one server-side.
    // A browser-side channel has nothing to release.
    if (target.connected && target.channel !== 'local' && !channel.isLocal(target.channel)) {
      api.disconnect(target.channel).catch(() => {});
    }

    await target.connect(result.connection.id, result.connection, result.listing);
    this.setActive(target);

    if (this.solo === 'host') this.toggleSolo(this.panes.host, null);
    $('#workspace').dataset.mobile = target.side;
    $$('[data-mobile-pane]').forEach((b) => {
      b.setAttribute('aria-pressed', b.dataset.mobilePane === target.side ? 'true' : 'false');
    });

    toast(
      `Connected to ${result.connection.label}`,
      `${result.connection.protocol.toUpperCase()} · ${result.listing.path}`,
      'good',
      3200,
    );
  }

  async disconnectPane(pane, silent = false) {
    if (!pane.connected || pane.isHost) return;
    const id = pane.channel;
    pane.disconnect();

    try {
      await api.disconnect(id);
    } catch {
      /* the session may already be gone; the pane is closed either way */
    }

    if (!silent) status('Disconnected.');
  }

  async lock() {
    const ok = await confirmDialog({
      title: 'Lock Hexgate?',
      lede: 'Every open connection closes and their credentials are dropped from the session.',
      detail: 'Any transfer still running will be interrupted.',
      confirmLabel: 'Lock now',
      icon: 'lock',
      danger: true,
    });
    if (!ok) return;

    try {
      await api.lock();
    } finally {
      location.reload();
    }
  }

  /* ==================================================================== */
  /* file operations                                                      */
  /* ==================================================================== */

  openFile(pane, entry) {
    if (entry.editable || entry.viewable) {
      this.editor.openFile(pane, entry);
      return;
    }
    // Nothing sensible to render: send it to the operator's machine instead.
    this.downloadEntry(pane, entry);
  }

  async downloadEntry(pane, entry) {
    if (entry.dir) {
      this.downloadZip(pane, [entry]);
      return;
    }

    // A file already on this machine is saved with the browser's own dialog
    // rather than fetched from a server that cannot see it.
    const local = channel.localChannel(pane.channel);
    if (local) {
      try {
        const file = await local.getFile(entry.path);
        const url = URL.createObjectURL(file);
        const link = el('a', { href: url, download: entry.name, style: 'display:none' });
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 10000);
        status(`Saved a copy of ${entry.name}.`);
      } catch (err) {
        toastError(err);
      }
      return;
    }

    const link = el('a', {
      href: streamUrl('download', { channel: pane.channel, path: entry.path }),
      download: entry.name,
      style: 'display:none',
    });
    document.body.append(link);
    link.click();
    link.remove();
    status(`Downloading ${entry.name}…`);
  }

  downloadSelection(pane) {
    const items = pane.selected();
    if (items.length === 0) return;

    if (items.length === 1 && !items[0].dir) {
      this.downloadEntry(pane, items[0]);
      return;
    }
    this.downloadZip(pane, items);
  }

  downloadZip(pane, items) {
    // Zipping happens on the server; a folder on this machine is already where
    // the operator wants it, so say so rather than failing silently.
    if (channel.isLocal(pane.channel)) {
      toast(
        'These files are already on this computer.',
        'Drag them to the other pane to send them to a server.',
        'info',
        5000,
      );
      return;
    }

    const name =
      items.length === 1 ? items[0].name : `${P.basename(pane.path) || 'hexgate'}-selection`;

    downloadViaForm('archive', {
      channel: pane.channel,
      name,
      items: items.map((i) => ({ path: i.path, dir: !!i.dir })),
    });

    status(`Building ${name}.zip…`);
    toast(
      'Packing a ZIP',
      'The download starts as soon as the first bytes are ready. Large folders take a moment.',
      'info',
      5000,
    );
  }

  pickUpload(pane) {
    this.uploadTarget = pane;
    this.setActive(pane);
    this.filePicker.click();
  }

  pickUploadFolder(pane) {
    this.uploadTarget = pane;
    this.setActive(pane);
    this.folderPicker.click();
  }

  async newFolder(pane) {
    const name = await promptDialog({
      title: 'New folder',
      label: 'Folder name',
      placeholder: 'assets',
      confirmLabel: 'Create',
      icon: 'folder-plus',
      selectExtension: true,
      validate: (v) => this.validateName(v, pane),
    });
    if (!name) return;

    try {
      await pane.withBusy(`Creating ${name}…`, async () => {
        await channel.mkdir(pane.channel, pane.path, name);
        await pane.reload({ keepSelection: false });
      });
      const index = pane.entries.findIndex((e) => e.name === name);
      if (index >= 0) {
        pane.selectOnly(index);
        pane.paintSelection();
        pane.scrollToCursor();
      }
      status(`Created ${name}.`, 'good');
    } catch (err) {
      toastError(err);
    }
  }

  async newFile(pane) {
    const name = await promptDialog({
      title: 'New file',
      label: 'File name',
      placeholder: 'notes.md',
      confirmLabel: 'Create',
      icon: 'file-text',
      selectExtension: true,
      validate: (v) => this.validateName(v, pane),
    });
    if (!name) return;

    try {
      await pane.withBusy(`Creating ${name}…`, async () => {
        await channel.touch(pane.channel, pane.path, name);
        await pane.reload({ keepSelection: false });
      });
      const entry = pane.entries.find((e) => e.name === name);
      if (entry) this.editor.openFile(pane, entry);
      status(`Created ${name}.`, 'good');
    } catch (err) {
      toastError(err);
    }
  }

  validateName(value, pane, exclude = null) {
    if (!value) return 'A name is required.';
    if (value === '.' || value === '..') return 'That name is reserved by the filesystem.';
    if (/[\\/]/.test(value)) return 'Slashes are not allowed in a name.';
    // eslint-disable-next-line no-control-regex
    if (/[\u0000-\u001f]/.test(value)) return 'Control characters are not allowed in a name.';
    if (value.length > 255) return 'That name is longer than 255 characters.';
    if (pane?.entries.some((e) => e.name === value && e.name !== exclude)) {
      return 'Something with that name is already in this folder.';
    }
    return null;
  }

  async renameSelected(pane) {
    const items = pane.selected();
    if (items.length !== 1) return;
    const entry = items[0];

    const name = await promptDialog({
      title: `Rename ${entry.dir ? 'folder' : 'file'}`,
      label: 'New name',
      value: entry.name,
      confirmLabel: 'Rename',
      icon: 'rename',
      hint: P.parent(entry.path),
      validate: (v) => this.validateName(v, pane, entry.name),
    });
    if (!name || name === entry.name) return;

    try {
      await pane.withBusy(`Renaming ${entry.name}…`, async () => {
        await channel.rename(pane.channel, entry.path, name);
        await pane.reload();
      });
      status(`Renamed to ${name}.`, 'good');
    } catch (err) {
      toastError(err);
    }
  }

  async deleteSelected(pane) {
    const items = pane.selected();
    if (items.length === 0) return;

    const dirs = items.filter((i) => i.dir).length;
    const files = items.length - dirs;
    const totalBytes = items.reduce((sum, i) => sum + (i.dir ? 0 : i.size), 0);

    const what =
      items.length === 1
        ? `<strong>${escapeText(items[0].name)}</strong>`
        : [dirs ? `${dirs} folder${dirs === 1 ? '' : 's'}` : '', files ? `${files} file${files === 1 ? '' : 's'}` : '']
            .filter(Boolean)
            .join(' and ');

    const ok = await confirmDialog({
      title: items.length === 1 ? 'Delete this item?' : `Delete ${items.length} items?`,
      lede: `${what} will be removed from <strong>${escapeText(pane.name)}</strong>.`,
      detail:
        dirs > 0
          ? `Folders are deleted with everything inside them. ${
              files ? `${bytes(totalBytes)} of files are included. ` : ''
            }This cannot be undone — there is no trash on the other end of an FTP or SFTP connection.`
          : `${bytes(totalBytes)} will be gone for good. This cannot be undone.`,
      confirmLabel: items.length === 1 ? 'Delete' : `Delete ${items.length} items`,
      danger: true,
      icon: 'trash',
      list: items.length > 1 ? items.map((i) => ({ name: i.name, dir: i.dir })) : null,
    });

    if (!ok) return;

    status(`Deleting ${items.length} item${items.length === 1 ? '' : 's'}…`);

    try {
      const result = await pane.withBusy('', async () => {
        const response = await channel.remove(
          pane.channel,
          items.map((i) => ({ path: i.path, dir: !!i.dir })),
        );
        await pane.reload({ keepSelection: false });
        return response;
      });

      if (result.failed?.length) {
        toast(
          `${result.failed.length} item${result.failed.length === 1 ? '' : 's'} could not be deleted.`,
          result.failed
            .slice(0, 3)
            .map((f) => `${P.basename(f.path)}: ${f.reason}`)
            .join(' · '),
          'error',
        );
      } else {
        status(`Deleted ${result.deleted} item${result.deleted === 1 ? '' : 's'}.`, 'good');
      }
    } catch (err) {
      toastError(err);
    }
  }

  /* ---- chmod ----------------------------------------------------------- */

  async chmodSelected(pane) {
    const items = pane.selected();
    if (items.length === 0) return;

    const start = items[0].modeText ? items[0].modeText.slice(-3) : '644';
    const anyDir = items.some((i) => i.dir);

    const result = await dialog((close) => {
      let octal = start;
      let recursive = false;

      const octalInput = el('input', {
        class: 'input input--mono',
        id: 'chmod-octal',
        type: 'text',
        inputmode: 'numeric',
        maxlength: '4',
        value: octal,
        style: 'width:100px;text-align:center;letter-spacing:.14em;font-size:1rem',
      });

      const rwxOut = el('code', {
        class: 'num',
        style: 'font-size:1rem;color:var(--sig);letter-spacing:.06em',
        text: perms.toRwx(octal),
      });

      const boxes = {};

      const makeCell = (key) => {
        const input = el('input', { type: 'checkbox' });
        boxes[key] = input;
        input.addEventListener('change', () => {
          const bits = {};
          for (const [k, node] of Object.entries(boxes)) bits[k] = node.checked;
          octal = perms.fromBits(bits);
          octalInput.value = octal;
          rwxOut.textContent = perms.toRwx(octal);
        });
        return el('td', { style: 'text-align:center;padding:var(--s1)' }, input);
      };

      const syncBoxes = () => {
        const bits = perms.toBits(octal);
        for (const [key, node] of Object.entries(boxes)) node.checked = !!bits[key];
        rwxOut.textContent = perms.toRwx(octal);
      };

      octalInput.addEventListener('input', () => {
        const clean = octalInput.value.replace(/[^0-7]/g, '').slice(0, 4);
        octalInput.value = clean;
        if (clean.length >= 3) {
          octal = clean;
          syncBoxes();
        }
      });

      const headCell = (text) =>
        el('th', {
          class: 'plate',
          style: 'padding:var(--s1) var(--s2);font-weight:700;text-align:center',
          text,
        });

      const rowLabel = (text) =>
        el('th', {
          class: 'plate',
          style: 'padding:var(--s1) var(--s2);text-align:left;color:var(--text-dim)',
          text,
        });

      const table = el(
        'table',
        {
          style:
            'border-collapse:collapse;width:100%;background:var(--ink-800);border:1px solid var(--ink-400);border-radius:var(--r-md);overflow:hidden',
        },
        el('thead', {}, el('tr', {}, el('th', {}), headCell('Read'), headCell('Write'), headCell('Execute'))),
        el(
          'tbody',
          {},
          el('tr', {}, rowLabel('Owner'), makeCell('ur'), makeCell('uw'), makeCell('ux')),
          el('tr', {}, rowLabel('Group'), makeCell('gr'), makeCell('gw'), makeCell('gx')),
          el('tr', {}, rowLabel('Everyone'), makeCell('or'), makeCell('ow'), makeCell('ox')),
        ),
      );

      syncBoxes();

      const preset = (label, value, note) =>
        el(
          'button',
          {
            class: 'btn',
            type: 'button',
            title: note,
            onclick: () => {
              octal = value;
              octalInput.value = value;
              syncBoxes();
            },
          },
          el('span', { class: 'num', text: value }),
          el('span', { style: 'color:var(--text-faint);font-size:var(--t-micro)', text: label }),
        );

      const recursiveBox = el('input', { type: 'checkbox' });
      recursiveBox.addEventListener('change', () => {
        recursive = recursiveBox.checked;
      });

      const apply = () => {
        if (!/^[0-7]{3,4}$/.test(octal)) {
          toast('That is not a valid permission value.', 'Use three or four octal digits, like 755.', 'error');
          return;
        }
        close({ mode: octal, recursive });
      };

      return {
        title: items.length === 1 ? `Permissions for ${items[0].name}` : `Permissions for ${items.length} items`,
        icon: 'shield',
        onSubmit: apply,
        body: [
          el(
            'div',
            { style: 'display:flex;align-items:end;gap:var(--s4);flex-wrap:wrap' },
            el(
              'div',
              { class: 'field', style: 'flex:none' },
              el('label', { for: 'chmod-octal', text: 'Octal' }),
              octalInput,
            ),
            el(
              'div',
              { class: 'field', style: 'flex:none' },
              el('span', { class: 'field-label', text: 'Symbolic' }),
              el('div', { style: 'height:34px;display:flex;align-items:center' }, rwxOut),
            ),
          ),
          table,
          el(
            'div',
            { class: 'field' },
            el('span', { class: 'field-label', text: 'Presets' }),
            el(
              'div',
              { style: 'display:flex;gap:var(--s2);flex-wrap:wrap' },
              preset('files', '644', 'Owner writes, everyone reads'),
              preset('folders', '755', 'Owner writes, everyone reads and enters'),
              preset('scripts', '755', 'Executable by everyone'),
              preset('private', '600', 'Owner only'),
            ),
          ),
          anyDir
            ? el(
                'label',
                { class: 'check' },
                recursiveBox,
                el('span', { text: 'Apply to everything inside the selected folders' }),
              )
            : null,
          anyDir
            ? el('p', {
                class: 'hint',
                text: 'Recursive changes walk the whole tree one item at a time and can take a while on a slow link.',
              })
            : null,
        ],
        footer: [
          el('div', { class: 'spacer' }),
          el('button', { class: 'btn', type: 'button', text: 'Cancel', onclick: () => close(null) }),
          el('button', { class: 'btn btn--primary', type: 'button', text: 'Apply', onclick: apply }),
        ],
        focus: '#chmod-octal',
      };
    });

    if (!result) return;

    try {
      const response = await pane.withBusy(`Applying ${result.mode}…`, async () => {
        const changed = await channel.chmod(
          pane.channel,
          items.map((i) => ({ path: i.path, dir: !!i.dir })),
          result.mode,
          result.recursive,
        );
        await pane.reload();
        return changed;
      });

      if (response.failed?.length) {
        toast(
          `Permissions were refused on ${response.failed.length} item${response.failed.length === 1 ? '' : 's'}.`,
          response.failed[0].reason,
          'error',
        );
      } else {
        status(`Set ${result.mode} on ${response.changed} item${response.changed === 1 ? '' : 's'}.`, 'good');
      }
    } catch (err) {
      toastError(err);
    }
  }

  /* ---- properties ------------------------------------------------------ */

  showProperties(pane) {
    const items = pane.selected();
    if (items.length === 0) return;

    const rows = [];
    const add = (label, value, mono = false) => {
      rows.push(
        el(
          'div',
          { style: 'display:grid;grid-template-columns:110px minmax(0,1fr);gap:var(--s3);align-items:baseline' },
          el('span', { class: 'plate', text: label }),
          el('span', {
            class: mono ? 'num' : '',
            style: 'color:var(--text-bright);word-break:break-all;font-size:var(--t-small)',
            text: value,
          }),
        ),
      );
    };

    if (items.length === 1) {
      const e = items[0];
      add('Name', e.name);
      add('Path', e.path, true);
      add('Kind', e.dir ? 'Folder' : e.link ? 'Symbolic link' : `${e.kind}${e.ext ? ` (.${e.ext})` : ''}`);
      if (!e.dir) add('Size', `${bytes(e.size)}  ·  ${e.size.toLocaleString()} bytes`, true);
      add('Modified', fullDate(e.mtime));
      if (e.modeText) add('Permissions', `${e.modeText.slice(-3)}  ${e.rwx || ''}`, true);
      if (e.owner) add('Owner', `${e.owner}${e.group ? ` : ${e.group}` : ''}`, true);
      if (e.link && e.target) add('Points to', e.target, true);
    } else {
      const dirs = items.filter((i) => i.dir).length;
      const files = items.length - dirs;
      const total = items.reduce((sum, i) => sum + (i.dir ? 0 : i.size), 0);
      add('Selected', `${items.length} items`);
      add('Folders', String(dirs));
      add('Files', String(files));
      add('Total size', `${bytes(total)}  ·  ${total.toLocaleString()} bytes`, true);
      add('In', pane.path, true);
    }

    add('Channel', `${pane.protocol.toUpperCase()} · ${pane.name}`);

    dialog((close) => ({
      title: items.length === 1 ? items[0].name : 'Selection',
      icon: items.length === 1 && items[0].dir ? 'folder' : 'info',
      narrow: false,
      body: el('div', { style: 'display:grid;gap:var(--s3)' }, ...rows),
      footer: [
        el('div', { class: 'spacer' }),
        el('button', {
          class: 'btn',
          type: 'button',
          html: `${icon('copy', 14)}<span>Copy path</span>`,
          onclick: () => {
            navigator.clipboard
              ?.writeText(items.map((i) => i.path).join('\n'))
              .then(() => toast('Path copied to the clipboard.', '', 'good', 2000))
              .catch(() => toast('The browser would not give access to the clipboard.', '', 'warn'));
          },
        }),
        el('button', { class: 'btn btn--primary', type: 'button', text: 'Close', onclick: () => close(null) }),
      ],
    }));
  }

  /* ==================================================================== */
  /* clipboard and transfers                                              */
  /* ==================================================================== */

  copySelection(pane, cut = false) {
    const items = pane.selected();
    if (items.length === 0) return;

    this.clipboard = { pane, items, cut };
    this.paintCutState();

    status(
      `${cut ? 'Cut' : 'Copied'} ${items.length} item${items.length === 1 ? '' : 's'}. Paste into any pane with ${MOD}+V.`,
    );
  }

  paintCutState() {
    for (const pane of Object.values(this.panes)) {
      const cutPaths = new Set(
        this.clipboard?.cut && this.clipboard.pane === pane
          ? this.clipboard.items.map((i) => i.path)
          : [],
      );
      pane.el.listing.querySelectorAll('[data-index]').forEach((row) => {
        const index = Number(row.dataset.index);
        const entry = pane.entries[index];
        row.dataset.cut = entry && cutPaths.has(entry.path) ? 'true' : 'false';
      });
    }
  }

  async paste(pane) {
    if (!this.clipboard || !pane.connected) {
      toast('Nothing to paste.', `Copy or cut something first with ${MOD}+C.`, 'warn');
      return;
    }

    const { pane: source, items, cut } = this.clipboard;

    if (source === pane && P.normalize(pane.path) === P.normalize(P.parent(items[0].path)) && cut) {
      status('Those items are already here.');
      return;
    }

    await this.transfers.transfer({
      from: source,
      to: pane,
      items,
      targetDir: pane.path,
      move: cut,
    });

    if (cut) {
      this.clipboard = null;
      this.paintCutState();
    }
  }

  /** Send the selection to the opposite pane. F5 in the Norton-commander idiom. */
  async sendToOther(pane, move = false) {
    const target = this.other(pane);
    const items = pane.selected();

    if (items.length === 0) return;
    if (!target.connected) {
      toast(
        'The other pane is not connected.',
        'Connect a server there first, then transfer into it.',
        'warn',
      );
      return;
    }

    await this.transfers.transfer({
      from: pane,
      to: target,
      items,
      targetDir: target.path,
      move,
    });
  }

  /**
   * Ask what to do about names that already exist at the destination.
   * Resolves to 'overwrite' | 'rename' | 'skip', or null to abort.
   */
  async resolveConflicts(pane, dir, names) {
    if (!pane.connected || names.length === 0) return 'rename';

    let collisions = [];
    try {
      const result = await channel.exists(pane.channel, dir, names);
      collisions = result.collisions || [];
    } catch {
      return 'rename';
    }

    if (collisions.length === 0) return 'rename';

    return dialog((close) => ({
      title: collisions.length === 1 ? 'That name is already taken' : `${collisions.length} names are already taken`,
      icon: 'alert',
      cancelValue: null,
      body: [
        el('p', {
          class: 'sheet__lede',
          html: `<strong>${escapeText(P.basename(dir) || '/')}</strong> already contains ${
            collisions.length === 1 ? 'this item' : 'these items'
          }.`,
        }),
        el(
          'ul',
          { class: 'name-list' },
          ...collisions.slice(0, 60).map((c) =>
            el('li', {}, iconEl(c.dir ? 'folder' : 'file', 13), el('span', { text: c.name })),
          ),
          collisions.length > 60
            ? el('li', { class: 'name-list__more', text: `and ${collisions.length - 60} more` })
            : null,
        ),
        el('p', { class: 'hint', text: 'Overwriting is permanent. There is no version history on the far end.' }),
      ],
      footer: [
        el('button', { class: 'btn', type: 'button', text: 'Cancel', onclick: () => close(null) }),
        el('div', { class: 'spacer' }),
        el('button', {
          class: 'btn',
          type: 'button',
          text: 'Skip these',
          onclick: () => close('skip'),
        }),
        el('button', {
          class: 'btn',
          type: 'button',
          html: `${icon('copy', 14)}<span>Keep both</span>`,
          onclick: () => close('rename'),
        }),
        el('button', {
          class: 'btn btn--danger',
          type: 'button',
          text: 'Overwrite',
          onclick: () => close('overwrite'),
        }),
      ],
    }));
  }

  /* ==================================================================== */
  /* context menu                                                         */
  /* ==================================================================== */

  showContextMenu(pane, x, y, index) {
    const onRow = index !== null && index >= 0;
    const items = onRow ? pane.selected() : [];
    const single = items.length === 1 ? items[0] : null;
    const target = this.other(pane);
    const canChmod = pane.can('chmod');
    const anyDir = items.some((i) => i.dir);

    const menu = [];

    if (onRow) {
      menu.push({
        header: true,
        label: items.length === 1 ? single.name : `${items.length} items selected`,
      });

      if (single) {
        menu.push({
          label: single.dir ? 'Open' : single.editable ? 'Edit' : single.viewable ? 'View' : 'Download',
          icon: single.dir ? 'folder' : single.editable ? 'edit' : single.viewable ? 'eye' : 'download',
          key: 'Enter',
          run: () => pane.open(single),
        });

        if (!single.dir && single.editable) {
          menu.push({
            label: 'Edit in Hexgate',
            icon: 'edit',
            key: 'F4',
            run: () => this.editor.openFile(pane, single),
          });
        }
      }

      menu.push('-');

      menu.push({
        label: target.connected
          ? `Copy to ${target.name}`
          : 'Copy to the other pane',
        icon: 'transfer',
        key: 'F5',
        disabled: !target.connected,
        run: () => this.sendToOther(pane, false),
      });

      menu.push({
        label: target.connected ? `Move to ${target.name}` : 'Move to the other pane',
        icon: 'scissors',
        key: 'F6',
        disabled: !target.connected,
        run: () => this.sendToOther(pane, true),
      });

      menu.push({
        label: items.length === 1 && !single.dir ? 'Download' : 'Download as ZIP',
        icon: 'download',
        run: () => this.downloadSelection(pane),
      });

      menu.push('-');

      menu.push({ label: 'Copy', icon: 'copy', key: `${MOD}+C`, run: () => this.copySelection(pane, false) });
      menu.push({ label: 'Cut', icon: 'scissors', key: `${MOD}+X`, run: () => this.copySelection(pane, true) });
      menu.push({
        label: 'Rename',
        icon: 'rename',
        key: 'F2',
        disabled: items.length !== 1,
        run: () => this.renameSelected(pane),
      });

      menu.push({
        label: canChmod ? 'Permissions' : 'Permissions (not supported here)',
        icon: 'shield',
        key: 'F9',
        disabled: !canChmod,
        run: () => this.chmodSelected(pane),
      });

      menu.push('-');

      menu.push({
        label: 'Copy path',
        icon: 'clipboard',
        run: () => {
          navigator.clipboard
            ?.writeText(items.map((i) => i.path).join('\n'))
            .then(() => status('Path copied to the clipboard.', 'good'))
            .catch(() => toast('The browser would not give access to the clipboard.', '', 'warn'));
        },
      });

      menu.push({ label: 'Properties', icon: 'info', key: `${MOD}+I`, run: () => this.showProperties(pane) });

      menu.push('-');

      menu.push({
        label: items.length === 1 ? 'Delete' : `Delete ${items.length} items`,
        icon: 'trash',
        key: 'Del',
        danger: true,
        run: () => this.deleteSelected(pane),
      });
    } else {
      menu.push({ header: true, label: pane.path });

      menu.push({ label: 'New folder', icon: 'folder-plus', key: 'F7', run: () => this.newFolder(pane) });
      menu.push({ label: 'New file', icon: 'file-text', run: () => this.newFile(pane) });

      menu.push('-');

      menu.push({
        label: 'Paste',
        icon: 'clipboard',
        key: `${MOD}+V`,
        disabled: !this.clipboard,
        run: () => this.paste(pane),
      });
      menu.push({ label: 'Upload files…', icon: 'upload', run: () => this.pickUpload(pane) });
      menu.push({ label: 'Upload a folder…', icon: 'folder-plus', run: () => this.pickUploadFolder(pane) });

      menu.push('-');

      menu.push({ label: 'Select all', icon: 'check', key: `${MOD}+A`, run: () => pane.selectAll() });
      menu.push({
        label: 'Select by pattern…',
        icon: 'search',
        run: () => this.selectByPattern(pane),
      });
      menu.push({
        label: this.showHidden ? 'Hide dotfiles' : 'Show hidden files',
        icon: 'eye',
        key: `${MOD}+H`,
        run: () => this.toggleHidden(),
      });

      menu.push('-');

      menu.push({ label: 'Refresh', icon: 'refresh', key: 'F5', run: () => pane.reload() });
      menu.push({
        label: 'Mirror this path in the other pane',
        icon: 'sync',
        disabled: !target.connected,
        run: () => {
          this.setActive(pane);
          this.mirrorPath();
        },
      });
    }

    contextMenu(x, y, menu);
  }

  async selectByPattern(pane) {
    const pattern = await promptDialog({
      title: 'Select by pattern',
      label: 'Pattern',
      value: '*',
      placeholder: '*.log',
      confirmLabel: 'Select',
      icon: 'search',
      hint: 'Use * for any run of characters and ? for a single one. Matching ignores case.',
      selectExtension: true,
      validate: (v) => (v ? null : 'Enter a pattern, for example *.log'),
    });
    if (!pattern) return;

    pane.selectPattern(pattern, false);
    const count = pane.selection.size;
    status(count ? `${count} item${count === 1 ? '' : 's'} matched ${pattern}.` : `Nothing matched ${pattern}.`);
  }

  /* ==================================================================== */
  /* keyboard                                                             */
  /* ==================================================================== */

  wireKeyboard() {
    window.addEventListener('keydown', (e) => {
      if (this.editor.open) return;

      const inField =
        e.target.matches('input, textarea, select') || e.target.isContentEditable;

      if (hasDialog()) return;

      const pane = this.activePane;
      const mod = modKey(e);

      // Shortcuts that work even from a text field.
      if (e.key === 'Escape') {
        closeMenu();
        return;
      }

      if (inField) return;

      switch (e.key) {
        case 'F2':
          e.preventDefault();
          this.renameSelected(pane);
          return;
        case 'F4':
          e.preventDefault();
          {
            const one = pane.selected()[0];
            if (one && !one.dir) this.editor.openFile(pane, one);
          }
          return;
        case 'F5':
          e.preventDefault();
          if (e.shiftKey) this.refreshAll();
          else if (pane.selection.size > 0) this.sendToOther(pane, false);
          else pane.reload();
          return;
        case 'F6':
          e.preventDefault();
          this.sendToOther(pane, true);
          return;
        case 'F7':
          e.preventDefault();
          this.newFolder(pane);
          return;
        case 'F9':
          e.preventDefault();
          this.chmodSelected(pane);
          return;
        case 'Delete':
          e.preventDefault();
          this.deleteSelected(pane);
          return;
        case 'Tab':
          // Tab swaps panes the way a file manager should — but only from
          // inside a listing. Swallowing it everywhere would strand a keyboard
          // operator in the grid with no way to reach the toolbar.
          if (!e.shiftKey && !mod && e.target.classList.contains('listing')) {
            e.preventDefault();
            const next = this.other(pane);
            this.setActive(next);
            next.el.listing.focus();
          }
          return;
        case '?':
          e.preventDefault();
          this.showShortcuts();
          return;
        default:
          break;
      }

      if (e.altKey && e.key === 'ArrowLeft') {
        e.preventDefault();
        pane.back();
        return;
      }
      if (e.altKey && e.key === 'ArrowRight') {
        e.preventDefault();
        pane.forward();
        return;
      }
      if (e.altKey && e.key === 'ArrowUp') {
        e.preventDefault();
        pane.up();
        return;
      }

      if (!mod) return;

      switch (e.key.toLowerCase()) {
        case 'c':
          e.preventDefault();
          this.copySelection(pane, false);
          break;
        case 'x':
          e.preventDefault();
          this.copySelection(pane, true);
          break;
        case 'v':
          e.preventDefault();
          this.paste(pane);
          break;
        case 'h':
          e.preventDefault();
          this.toggleHidden();
          break;
        case 'i':
          e.preventDefault();
          this.showProperties(pane);
          break;
        case 'd':
          e.preventDefault();
          this.downloadSelection(pane);
          break;
        case 'l':
          e.preventDefault();
          pane.editPath();
          break;
        case 'r':
          if (e.shiftKey) {
            e.preventDefault();
            this.refreshAll();
          }
          break;
        case 'n':
          if (e.shiftKey) {
            e.preventDefault();
            this.newFolder(pane);
          }
          break;
        case 'k':
          e.preventDefault();
          this.openConnect(this.panes.remote);
          break;
        default:
          break;
      }
    });
  }

  showShortcuts() {
    const groups = [
      [
        'Moving around',
        [
          ['↑ ↓', 'Move the cursor'],
          ['Enter', 'Open the folder or file'],
          ['Backspace', 'Up one level'],
          ['Alt + ← / →', 'Back and forward'],
          ['Tab', 'Switch pane'],
          [`${MOD} + L`, 'Type a path'],
          ['A–Z', 'Jump to a name'],
        ],
      ],
      [
        'Selecting',
        [
          ['Shift + click', 'Extend the selection'],
          [`${MOD} + click`, 'Add or remove one'],
          [`${MOD} + A`, 'Select everything'],
          ['Space', 'Toggle the row under the cursor'],
        ],
      ],
      [
        'Working with files',
        [
          ['F2', 'Rename'],
          ['F4', 'Edit'],
          ['F5', 'Copy to the other pane'],
          ['F6', 'Move to the other pane'],
          ['F7', 'New folder'],
          ['F9', 'Permissions'],
          ['Delete', 'Delete'],
          [`${MOD} + C / X / V`, 'Copy, cut, paste'],
          [`${MOD} + D`, 'Download'],
          [`${MOD} + I`, 'Properties'],
        ],
      ],
      [
        'The app',
        [
          ['F5', 'Refresh the pane'],
          ['Shift + F5', 'Refresh both'],
          [`${MOD} + H`, 'Show or hide dotfiles'],
          [`${MOD} + K`, 'Connect a server'],
          ['?', 'This list'],
        ],
      ],
    ];

    dialog((close) => ({
      title: 'Keyboard',
      icon: 'keyboard',
      wide: true,
      body: el(
        'div',
        { style: 'display:grid;gap:var(--s5);grid-template-columns:repeat(auto-fit,minmax(240px,1fr))' },
        ...groups.map(([name, pairs]) =>
          el(
            'div',
            { style: 'display:grid;gap:var(--s2);align-content:start' },
            el('div', { class: 'plate', text: name }),
            ...pairs.map(([keys, what]) =>
              el(
                'div',
                {
                  style:
                    'display:grid;grid-template-columns:max-content minmax(0,1fr);gap:var(--s3);align-items:baseline',
                },
                el('span', {
                  class: 'num',
                  style:
                    'color:var(--text-bright);background:var(--ink-800);border:1px solid var(--ink-400);border-radius:3px;padding:1px 6px;font-size:var(--t-micro);white-space:nowrap',
                  text: keys,
                }),
                el('span', { style: 'color:var(--text-dim);font-size:var(--t-small)', text: what }),
              ),
            ),
          ),
        ),
      ),
      footer: [
        el('span', { class: 'hint', text: `Hexgate ${this.boot.version}` }),
        el('div', { class: 'spacer' }),
        el('button', { class: 'btn btn--primary', type: 'button', text: 'Close', onclick: () => close(null) }),
      ],
    }));
  }
}

function escapeText(text) {
  return String(text).replace(
    /[&<>"']/g,
    (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c],
  );
}

/* ======================================================================== */
/* gate + boot                                                              */
/* ======================================================================== */

function wireGate() {
  const form = $('#gate-form');
  if (!form) return;

  const errorBox = $('#gate-error');
  const input = $('#gate-password');
  const button = form.querySelector('button[type="submit"]');

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    button.disabled = true;
    errorBox.hidden = true;

    try {
      const result = await api.unlock(input.value);
      setCsrf(result.csrf);
      $('#gate').hidden = true;
      $('#app').hidden = false;
      window.HEXGATE_BOOT.csrf = result.csrf;
      window.HEXGATE_BOOT.locked = false;
      start(window.HEXGATE_BOOT);
    } catch (err) {
      errorBox.hidden = false;
      errorBox.lastElementChild.textContent = err.hint ? `${err.message} ${err.hint}` : err.message;
      input.value = '';
      input.focus();
    } finally {
      button.disabled = false;
    }
  });
}

let app = null;

function start(boot) {
  if (app) return;
  app = new App(boot);
  window.hexgate = app;
}

function hideBoot() {
  const splash = $('#boot');
  if (!splash) return;
  splash.dataset.gone = 'true';
  setTimeout(() => splash.remove(), 400);
}

document.addEventListener('DOMContentLoaded', () => {
  const boot = window.HEXGATE_BOOT || {};
  wireGate();

  if (!boot.locked) start(boot);
  hideBoot();
});

// A stale CSRF token after a session expiry is the one failure that looks like
// a bug rather than a logout. Name it plainly.
window.addEventListener('unhandledrejection', (e) => {
  if (e.reason?.status === 419) {
    toast('This session expired.', 'Reload the page and connect again.', 'warn', 0);
  }
});
