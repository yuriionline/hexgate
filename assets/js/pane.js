/**
 * A pane is one end of a transfer: the host filesystem or a remote channel.
 * It owns its own listing, selection, history, sort and drop handling; the app
 * shell coordinates the two.
 */

import { $, el, bytes, when, fullDate, P, compareNames, throttle } from './module.php?m=util.js&v=__HEXGATE_V__';
import { icon, iconEl, iconFor } from './module.php?m=icons.js&v=__HEXGATE_V__';
import * as channel from './module.php?m=channel.js&v=__HEXGATE_V__';
import { status, toastError } from './module.php?m=ui.js&v=__HEXGATE_V__';

const SORTS = {
  name: (a, b) => compareNames(a.name, b.name),
  size: (a, b) => a.size - b.size,
  mtime: (a, b) => (a.mtime || 0) - (b.mtime || 0),
  mode: (a, b) => (a.mode || 0) - (b.mode || 0),
};

export class Pane {
  constructor(root, side, app) {
    this.root = root;
    this.side = side;
    this.app = app;

    this.channel = side === 'host' ? 'local' : null;
    this.connection = null;
    this.path = '/';
    this.entries = [];
    this.capabilities = [];
    this.protocol = side === 'host' ? 'local' : null;
    this.summary = null;

    this.selection = new Set();
    this.cursor = -1;
    this.anchor = -1;

    this.sortKey = 'name';
    this.sortDir = 1;
    this.dirsFirst = true;

    this.history = [];
    this.historyIndex = -1;

    this.loading = false;
    this.loadToken = 0;

    this.el = {
      listing: root.querySelector('[data-el="listing"]'),
      crumbs: root.querySelector('[data-el="crumbs"]'),
      title: root.querySelector('[data-el="title"]'),
      proto: root.querySelector('[data-el="proto"]'),
      tally: root.querySelector('[data-el="tally"]'),
      usage: root.querySelector('[data-el="usage"]'),
      progress: root.querySelector('[data-el="progress"]'),
      source: root.querySelector('[data-el="source"]'),
    };

    // Counted, not a boolean: two overlapping actions must not let the first
    // one to finish switch the indicator off while the second is still running.
    this.busyCount = 0;

    this.bindToolbar();
    this.bindListing();
    this.renderCrumbs();
  }

  /* ------------------------------------------------------------- identity */

  get connected() {
    return this.channel !== null;
  }

  get isHost() {
    return this.side === 'host';
  }

  /* ------------------------------------------------------------- progress */

  /**
   * Show work in flight on this pane. Returns the matching `done` callback.
   *
   * A rename or mkdir is one round trip plus a reload, which on a distant FTP
   * or WebDAV server is long enough to look like nothing happened. This is the
   * acknowledgement for that gap.
   */
  busy(message = '') {
    this.busyCount += 1;
    this.syncProgress();
    if (message) status(message);

    let released = false;
    return () => {
      if (released) return;
      released = true;
      this.busyCount = Math.max(0, this.busyCount - 1);
      this.syncProgress();
    };
  }

  syncProgress() {
    const bar = this.el.progress;
    if (!bar) return;
    const on = this.busyCount > 0;
    bar.hidden = !on;
    this.root.dataset.busy = on ? 'true' : 'false';
  }

  /** Run `work` with the pane marked busy, whatever the outcome. */
  async withBusy(message, work) {
    const done = this.busy(message);
    try {
      return await work();
    } finally {
      done();
    }
  }

  can(capability) {
    return this.capabilities.includes(capability);
  }

  get name() {
    if (!this.connected) return 'Not connected';
    if (this.isBrowser) return this.connection?.name || 'This computer';
    return this.connection?.name || (this.isHost ? 'This server' : 'Remote');
  }

  /** True when this pane is showing the machine the browser is running on. */
  get isBrowser() {
    return this.channel === 'browser';
  }

  /* -------------------------------------------------------------- binding */

  bindToolbar() {
    const on = (act, fn) => {
      this.root.querySelectorAll(`[data-act="${act}"]`).forEach((b) => b.addEventListener('click', fn));
    };

    on('back', () => this.back());
    on('forward', () => this.forward());
    on('up', () => this.up());
    on('refresh', () => this.reload());
    on('new-folder', () => this.app.newFolder(this));
    on('upload', () => this.app.pickUpload(this));
    on('pane-connect', () => this.app.openConnect(this));
    on('pane-disconnect', () => this.app.disconnectPane(this));
    on('pane-maximize', (e) => this.app.toggleSolo(this, e.currentTarget));

    this.el.source?.querySelectorAll('[data-source]').forEach((btn) => {
      btn.addEventListener('click', () => this.app.setHostSource(this, btn.dataset.source));
    });

    this.el.crumbs.addEventListener('click', (e) => {
      const crumb = e.target.closest('[data-path]');
      if (crumb) {
        this.go(crumb.dataset.path);
        return;
      }
      // Clicking the empty strip turns the trail into an editable field.
      if (e.target === this.el.crumbs && this.connected) this.editPath();
    });
  }

  bindListing() {
    const list = this.el.listing;

    list.addEventListener('mousedown', (e) => {
      this.app.setActive(this);
      const row = e.target.closest('[data-index]');
      if (!row) {
        if (e.button === 0 && !e.shiftKey && !e.ctrlKey && !e.metaKey) this.clearSelection();
        return;
      }
      const index = Number(row.dataset.index);
      if (e.button === 2) {
        if (!this.selection.has(index)) this.selectOnly(index);
        return;
      }
      if (index < 0) return;
      this.onRowMouseDown(e, index);
    });

    list.addEventListener('dblclick', (e) => {
      const row = e.target.closest('[data-index]');
      if (!row) return;
      const index = Number(row.dataset.index);
      if (index === -1) this.up();
      else this.open(this.entries[index]);
    });

    list.addEventListener('contextmenu', (e) => {
      e.preventDefault();
      this.app.setActive(this);
      const row = e.target.closest('[data-index]');
      const index = row ? Number(row.dataset.index) : null;
      this.app.showContextMenu(this, e.clientX, e.clientY, index);
    });

    list.addEventListener('keydown', (e) => this.onKeyDown(e));
    list.addEventListener('focus', () => this.app.setActive(this));

    // Column sorting
    list.addEventListener('click', (e) => {
      const head = e.target.closest('[data-sort]');
      if (head) this.sortBy(head.dataset.sort);
    });
  }

  onRowMouseDown(e, index) {
    const isSelected = this.selection.has(index);

    if (e.shiftKey && this.anchor >= 0) {
      const [from, to] = this.anchor < index ? [this.anchor, index] : [index, this.anchor];
      if (!e.ctrlKey && !e.metaKey) this.selection.clear();
      for (let i = from; i <= to; i += 1) this.selection.add(i);
      this.cursor = index;
    } else if (e.ctrlKey || e.metaKey) {
      if (isSelected) this.selection.delete(index);
      else this.selection.add(index);
      this.cursor = index;
      this.anchor = index;
    } else if (!isSelected) {
      this.selectOnly(index);
    } else {
      // Keep a multi-selection intact so a drag can start from any of its rows.
      this.cursor = index;
      this.pendingCollapse = index;
    }

    this.paintSelection();
  }

  onKeyDown(e) {
    const count = this.entries.length;
    const mod = e.ctrlKey || e.metaKey;

    switch (e.key) {
      case 'ArrowDown':
        e.preventDefault();
        this.moveCursor(Math.min(this.cursor + 1, count - 1), e.shiftKey);
        break;
      case 'ArrowUp':
        e.preventDefault();
        this.moveCursor(Math.max(this.cursor - 1, 0), e.shiftKey);
        break;
      case 'Home':
        e.preventDefault();
        this.moveCursor(0, e.shiftKey);
        break;
      case 'End':
        e.preventDefault();
        this.moveCursor(count - 1, e.shiftKey);
        break;
      case 'PageDown':
        e.preventDefault();
        this.moveCursor(Math.min(this.cursor + this.pageSize(), count - 1), e.shiftKey);
        break;
      case 'PageUp':
        e.preventDefault();
        this.moveCursor(Math.max(this.cursor - this.pageSize(), 0), e.shiftKey);
        break;
      case 'Enter':
        e.preventDefault();
        if (this.entries[this.cursor]) this.open(this.entries[this.cursor]);
        break;
      case ' ':
        e.preventDefault();
        if (this.cursor >= 0) {
          if (this.selection.has(this.cursor)) this.selection.delete(this.cursor);
          else this.selection.add(this.cursor);
          this.paintSelection();
        }
        break;
      case 'Backspace':
        e.preventDefault();
        this.up();
        break;
      case 'a':
        if (mod) {
          e.preventDefault();
          this.selectAll();
        }
        break;
      default:
        // Type-ahead: jump to the next entry starting with the typed letter.
        if (!mod && !e.altKey && e.key.length === 1) this.typeAhead(e.key);
    }
  }

  pageSize() {
    const rowHeight = 30;
    return Math.max(1, Math.floor(this.el.listing.clientHeight / rowHeight) - 1);
  }

  typeAhead(char) {
    const now = performance.now();
    if (now - (this.typeAt || 0) > 700) this.typeBuffer = '';
    this.typeAt = now;
    this.typeBuffer = (this.typeBuffer || '') + char.toLowerCase();

    const start = this.typeBuffer.length === 1 ? this.cursor + 1 : this.cursor;
    for (let i = 0; i < this.entries.length; i += 1) {
      const index = (start + i + this.entries.length) % this.entries.length;
      if (this.entries[index].name.toLowerCase().startsWith(this.typeBuffer)) {
        this.selectOnly(index);
        this.paintSelection();
        this.scrollToCursor();
        return;
      }
    }
  }

  moveCursor(index, extend) {
    if (index < 0 || index >= this.entries.length) return;

    if (extend) {
      if (this.anchor < 0) this.anchor = this.cursor < 0 ? index : this.cursor;
      this.selection.clear();
      const [from, to] = this.anchor < index ? [this.anchor, index] : [index, this.anchor];
      for (let i = from; i <= to; i += 1) this.selection.add(i);
      this.cursor = index;
    } else {
      this.selectOnly(index);
    }

    this.paintSelection();
    this.scrollToCursor();
  }

  scrollToCursor() {
    const row = this.el.listing.querySelector(`[data-index="${this.cursor}"]`);
    row?.scrollIntoView({ block: 'nearest' });
  }

  /* ------------------------------------------------------------ selection */

  selectOnly(index) {
    this.selection.clear();
    if (index >= 0) this.selection.add(index);
    this.cursor = index;
    this.anchor = index;
  }

  clearSelection() {
    this.selection.clear();
    this.paintSelection();
  }

  selectAll() {
    this.entries.forEach((_, i) => this.selection.add(i));
    this.paintSelection();
  }

  invertSelection() {
    const next = new Set();
    this.entries.forEach((_, i) => {
      if (!this.selection.has(i)) next.add(i);
    });
    this.selection = next;
    this.paintSelection();
  }

  /** Select by glob-ish pattern: `*.log`, `build*`. */
  selectPattern(pattern, add = true) {
    const rx = new RegExp(
      `^${pattern.replace(/[.+^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*').replace(/\?/g, '.')}$`,
      'i',
    );
    if (!add) this.selection.clear();
    this.entries.forEach((entry, i) => {
      if (rx.test(entry.name)) this.selection.add(i);
    });
    this.paintSelection();
  }

  selected() {
    return Array.from(this.selection)
      .sort((a, b) => a - b)
      .map((i) => this.entries[i])
      .filter(Boolean);
  }

  paintSelection() {
    const rows = this.el.listing.querySelectorAll('[data-index]');
    rows.forEach((row) => {
      const index = Number(row.dataset.index);
      if (index < 0) return;
      row.dataset.selected = this.selection.has(index) ? 'true' : 'false';
      row.dataset.cursor = index === this.cursor ? 'true' : 'false';
      row.setAttribute('aria-selected', this.selection.has(index) ? 'true' : 'false');
    });
    this.renderTally();
    this.app.onSelectionChange(this);
  }

  /* -------------------------------------------------------------- loading */

  async connect(channelId, connection, listing) {
    this.channel = channelId;
    this.connection = connection;
    this.protocol = connection?.protocol || (this.isHost ? 'local' : null);
    this.history = [];
    this.historyIndex = -1;

    this.root.dataset.connected = 'true';
    this.el.proto.textContent = (this.protocol || '').toUpperCase() || 'ON';
    this.el.title.textContent = this.name;
    this.el.title.title = connection?.label || this.name;

    if (listing) {
      this.applyListing(listing, true);
    } else {
      await this.go(connection?.home || '/', true);
    }

    this.refreshUsage();
  }

  disconnect() {
    this.channel = null;
    this.connection = null;
    this.protocol = null;
    this.entries = [];
    this.capabilities = [];
    this.selection.clear();
    this.cursor = -1;
    this.path = '/';
    this.history = [];
    this.historyIndex = -1;
    this.summary = null;

    this.root.dataset.connected = 'false';
    this.el.proto.textContent = 'OFF';
    this.el.title.textContent = 'Not connected';
    this.el.title.title = '';
    this.el.usage.textContent = '';
    this.el.tally.textContent = '—';

    this.renderCrumbs();
    this.render();
    this.syncToolbar();
  }

  async go(path, replaceHistory = false) {
    if (!this.connected) return;
    const target = P.normalize(path);

    const token = ++this.loadToken;
    this.setLoading(true);

    try {
      const { listing } = await channel.list(this.channel, target);
      if (token !== this.loadToken) return;

      if (!replaceHistory && this.path !== listing.path) {
        this.history = this.history.slice(0, this.historyIndex + 1);
        this.history.push(this.path);
        this.historyIndex = this.history.length - 1;
      }

      this.applyListing(listing);
    } catch (err) {
      if (token !== this.loadToken) return;
      // A request from a restored/stale tab can outlive its session descriptor.
      // The disconnected pane already explains how to reconnect; a toast on
      // first paint only makes a normal state look like an application error.
      if (err.status === 410) {
        this.disconnect();
        return;
      }
      toastError(err);
      if (err.status === 419) this.app.disconnectPane(this, true);
    } finally {
      if (token === this.loadToken) this.setLoading(false);
    }
  }

  applyListing(listing, resetHistory = false) {
    this.path = listing.path;
    this.entries = (listing.entries || []).map((entry) => ({
      ...entry,
      name: entry.name ?? '',
      size: Number.isFinite(Number(entry.size)) ? Number(entry.size) : 0,
      mtime: Number.isFinite(Number(entry.mtime)) && Number(entry.mtime) > 0 ? Number(entry.mtime) : null,
      modeText: entry.modeText ?? null,
      rwx: entry.rwx ?? null,
      target: entry.target ?? null,
    }));
    this.capabilities = listing.capabilities || [];
    this.protocol = listing.protocol || this.protocol;
    this.summary = listing.summary;

    if (resetHistory) {
      this.history = [];
      this.historyIndex = -1;
    }

    this.selection.clear();
    this.cursor = this.entries.length ? 0 : -1;
    this.anchor = this.cursor;

    this.sortEntries();
    this.renderCrumbs();
    this.render();
    this.syncToolbar();
    this.el.listing.scrollTop = 0;
    this.app.onNavigate(this);
  }

  async reload({ keepScroll = true, keepSelection = true } = {}) {
    if (!this.connected) return;
    const scroll = this.el.listing.scrollTop;
    const names = keepSelection ? new Set(this.selected().map((e) => e.name)) : new Set();
    const cursorName = this.entries[this.cursor]?.name;

    const token = ++this.loadToken;
    this.setLoading(true);

    try {
      const { listing } = await channel.list(this.channel, this.path);
      if (token !== this.loadToken) return;

      this.path = listing.path;
      this.entries = (listing.entries || []).map((entry) => ({
        ...entry,
        name: entry.name ?? '',
        size: Number.isFinite(Number(entry.size)) ? Number(entry.size) : 0,
        mtime: Number.isFinite(Number(entry.mtime)) && Number(entry.mtime) > 0 ? Number(entry.mtime) : null,
        modeText: entry.modeText ?? null,
        rwx: entry.rwx ?? null,
        target: entry.target ?? null,
      }));
      this.capabilities = listing.capabilities || [];
      this.summary = listing.summary;
      this.sortEntries();

      this.selection.clear();
      this.entries.forEach((entry, i) => {
        if (names.has(entry.name)) this.selection.add(i);
        if (entry.name === cursorName) this.cursor = i;
      });
      if (this.cursor >= this.entries.length) this.cursor = this.entries.length - 1;

      this.renderCrumbs();
      this.render();
      this.syncToolbar();
      if (keepScroll) this.el.listing.scrollTop = scroll;
      this.refreshUsage();
      this.app.onNavigate(this);
    } catch (err) {
      if (token !== this.loadToken) return;
      if (err.status === 410) {
        this.disconnect();
        return;
      }
      toastError(err);
    } finally {
      if (token === this.loadToken) this.setLoading(false);
    }
  }

  /**
   * Navigation loading. Routed through the same counter as file actions so a
   * folder load and a rename read as one indicator rather than two competing
   * ones stacked on the same pane.
   */
  setLoading(on) {
    this.loading = on;
    if (on) {
      this.releaseLoading?.();
      this.releaseLoading = this.busy();
    } else {
      this.releaseLoading?.();
      this.releaseLoading = null;
    }
  }

  async refreshUsage() {
    if (!this.connected) return;
    try {
      const { usage } = await channel.usage(this.channel, this.path);
      this.renderUsage(usage);
    } catch {
      this.renderUsage(null);
    }
  }

  back() {
    if (this.historyIndex < 0) return;
    const target = this.history[this.historyIndex];
    this.forwardStack = this.forwardStack || [];
    this.history[this.historyIndex] = this.path;
    this.historyIndex -= 1;
    this.goSilently(target, +1);
  }

  forward() {
    const next = this.history[this.historyIndex + 1];
    if (next === undefined) return;
    this.history[this.historyIndex + 1] = this.path;
    this.historyIndex += 1;
    this.goSilently(next, -1);
  }

  async goSilently(path, _direction) {
    const token = ++this.loadToken;
    this.setLoading(true);
    try {
      const { listing } = await channel.list(this.channel, path);
      if (token !== this.loadToken) return;
      this.applyListing(listing);
    } catch (err) {
      if (token !== this.loadToken) return;
      if (err.status === 410) {
        this.disconnect();
        return;
      }
      toastError(err);
    } finally {
      if (token === this.loadToken) this.setLoading(false);
    }
  }

  up() {
    if (!this.connected || this.path === '/') return;
    const from = P.basename(this.path);
    const parent = P.parent(this.path);
    this.go(parent).then(() => {
      // Land the cursor on the folder we just left; that is where the eye is.
      const index = this.entries.findIndex((e) => e.name === from);
      if (index >= 0) {
        this.selectOnly(index);
        this.paintSelection();
        this.scrollToCursor();
      }
    });
  }

  open(entry) {
    if (!entry) return;
    if (entry.dir) this.go(entry.path);
    else this.app.openFile(this, entry);
  }

  editPath() {
    const bar = this.el.crumbs;
    const input = el('input', {
      class: 'crumbs__input',
      type: 'text',
      value: this.path,
      spellcheck: 'false',
      'aria-label': 'Path',
    });

    const restore = () => {
      this.renderCrumbs();
    };

    input.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        const target = input.value.trim();
        restore();
        if (target) this.go(target);
      } else if (e.key === 'Escape') {
        e.preventDefault();
        e.stopPropagation();
        restore();
      }
    });
    input.addEventListener('blur', restore);

    bar.replaceChildren(input);
    input.focus();
    input.select();
  }

  /* --------------------------------------------------------------- sorting */

  sortBy(key) {
    if (this.sortKey === key) this.sortDir *= -1;
    else {
      this.sortKey = key;
      this.sortDir = 1;
    }
    const cursorName = this.entries[this.cursor]?.name;
    const names = new Set(this.selected().map((e) => e.name));

    this.sortEntries();
    this.render();

    this.selection.clear();
    this.entries.forEach((entry, i) => {
      if (names.has(entry.name)) this.selection.add(i);
      if (entry.name === cursorName) this.cursor = i;
    });
    this.paintSelection();
  }

  sortEntries() {
    const cmp = SORTS[this.sortKey] || SORTS.name;
    const dir = this.sortDir;

    this.entries.sort((a, b) => {
      if (this.dirsFirst && a.dir !== b.dir) return a.dir ? -1 : 1;
      const primary = cmp(a, b) * dir;
      return primary !== 0 ? primary : compareNames(a.name, b.name);
    });
  }

  visibleEntries() {
    return this.app.showHidden ? this.entries : this.entries.filter((e) => !e.name.startsWith('.'));
  }

  /* -------------------------------------------------------------- painting */

  renderCrumbs() {
    const bar = this.el.crumbs;
    bar.replaceChildren();

    if (!this.connected) {
      bar.append(el('span', { class: 'crumb', text: '—' }));
      return;
    }

    const segments = P.segments(this.path);
    segments.forEach((seg, i) => {
      if (i > 0) bar.append(el('span', { class: 'crumb__sep', text: '/', 'aria-hidden': 'true' }));
      bar.append(
        el('button', {
          class: 'crumb',
          type: 'button',
          'data-path': seg.path,
          text: seg.name === '/' ? (this.isHost ? 'host' : 'root') : seg.name,
          title: seg.path,
        }),
      );
    });

    bar.scrollLeft = bar.scrollWidth;
  }

  render() {
    const list = this.el.listing;
    list.replaceChildren();

    if (!this.connected) {
      list.append(this.renderDisconnected());
      return;
    }

    const rows = this.visibleEntries();
    const hasMode = this.entries.some((e) => e.modeText !== null);
    this.root.dataset.cols = hasMode ? '4' : '3';

    const grid = el('div', { class: 'listing__grid', role: 'rowgroup' });

    grid.append(el(
      'div',
      { class: 'listing__head', role: 'row' },
      this.columnHead('name', 'Name'),
      this.columnHead('size', 'Size', true),
      this.columnHead('mtime', 'Modified', false, 'mtime'),
      hasMode ? this.columnHead('mode', 'Perms', true, 'mode') : null,
    ));

    if (this.path !== '/') {
      grid.append(this.upRow(hasMode));
    }

    const frag = document.createDocumentFragment();
    for (const entry of rows) {
      frag.append(this.renderRow(entry, this.entries.indexOf(entry), hasMode));
    }
    grid.append(frag);

    list.append(grid);

    if (rows.length === 0) {
      list.append(this.renderEmpty());
    }

    this.paintSelection();
  }

  columnHead(key, label, numeric = false, extraClass = '') {
    const sorted = this.sortKey === key;
    return el(
      'button',
      {
        class: `col-head${numeric ? ' col-head--num' : ''}${extraClass ? ` col-head--${extraClass}` : ''}`,
        type: 'button',
        'data-sort': key,
        role: 'columnheader',
        'aria-sort': sorted ? (this.sortDir === 1 ? 'ascending' : 'descending') : 'none',
      },
      el('span', { text: label }),
      iconEl('arrow-up', 11, 'col-head__arrow'),
    );
  }

  upRow(hasMode) {
    const row = el('div', { class: 'row row--up', 'data-index': '-1', role: 'row', 'data-dir': 'true' });
    const cells = [
      el(
        'div',
        { class: 'cell', role: 'gridcell' },
        el('span', { class: 'cell__name' }, iconEl('folder-up', 15, 'cell__icon'), el('span', { class: 'cell__label', text: '..' })),
      ),
      el('div', { class: 'cell cell--num', role: 'gridcell', text: '' }),
      el('div', { class: 'cell cell--num cell--mtime', role: 'gridcell', text: '' }),
      hasMode ? el('div', { class: 'cell cell--mode', role: 'gridcell', text: '' }) : null,
    ].filter(Boolean);
    row.append(...cells);
    return row;
  }

  renderRow(entry, index, hasMode) {
    const row = el('div', {
      class: 'row',
      role: 'row',
      'data-index': String(index),
      'data-dir': entry.dir ? 'true' : 'false',
      'data-hidden-file': entry.name.startsWith('.') ? 'true' : 'false',
      'aria-selected': 'false',
      draggable: 'true',
    });

    const iconName = entry.link ? 'link' : iconFor(entry.dir ? 'dir' : entry.kind);
    const iconClass = `cell__icon cell__icon--${entry.dir ? 'dir' : entry.kind}`;

    const cells = [
      el(
        'div',
        { class: 'cell', role: 'gridcell', title: entry.link && entry.target ? `${entry.name} → ${entry.target}` : entry.name },
        el(
          'span',
          { class: 'cell__name' },
          iconEl(iconName, 15, iconClass),
          el('span', { class: 'cell__label', text: entry.name }),
          entry.link ? el('span', { class: 'cell__link', text: '→' }) : null,
        ),
      ),
      el('div', {
        class: 'cell cell--num',
        role: 'gridcell',
        text: entry.dir ? '—' : bytes(entry.size),
        title: entry.dir ? '' : `${entry.size.toLocaleString()} bytes`,
      }),
      el('div', {
        class: 'cell cell--num cell--mtime',
        role: 'gridcell',
        text: entry.mtime ? when(entry.mtime) : '—',
        title: entry.mtime ? fullDate(entry.mtime) : '',
      }),
      hasMode
        ? el('div', {
            class: 'cell cell--mode',
            role: 'gridcell',
            text: entry.modeText ? entry.modeText.slice(-3) : '—',
            title: entry.rwx || '',
          })
        : null,
    ].filter(Boolean);
    row.append(...cells);

    return row;
  }

  renderEmpty() {
    const hiddenCount = this.entries.length - this.visibleEntries().length;

    return el(
      'div',
      { class: 'pane__state' },
      iconEl('folder', 34),
      el('h3', { text: hiddenCount > 0 ? 'Only hidden files here' : 'This folder is empty' }),
      el('p', {
        text:
          hiddenCount > 0
            ? `${hiddenCount} hidden ${hiddenCount === 1 ? 'item is' : 'items are'} filtered out. Press Ctrl+H to show them.`
            : 'Drop files here to upload, or press F7 to make a folder.',
      }),
    );
  }

  renderDisconnected() {
    if (this.isHost) {
      // The host filesystem being off does not mean this pane is useless: the
      // operator's own machine is still one gesture away.
      return el(
        'div',
        { class: 'pane__state' },
        iconEl('server', 34),
        el('h3', { text: 'The host filesystem is switched off' }),
        el('p', {
          text: 'Set host_enabled to true in config.php to browse the machine Hexgate runs on, or open a folder from this computer.',
        }),
        el('button', {
          class: 'btn btn--primary',
          type: 'button',
          html: `${icon('folder', 15)}<span>Open a folder from this computer</span>`,
          onclick: () => this.app.setHostSource(this, 'computer'),
        }),
      );
    }

    return el(
      'div',
      { class: 'pane__state' },
      iconEl('plug', 34),
      el('h3', { text: 'No server connected' }),
      el('p', { text: 'Open an SFTP, FTP, FTPS or WebDAV connection to see its files beside the host.' }),
      el('button', {
        class: 'btn btn--primary',
        type: 'button',
        html: `${icon('plug', 15)}<span>Connect a server</span>`,
        onclick: () => this.app.openConnect(this),
      }),
    );
  }

  renderTally() {
    if (!this.connected || !this.summary) {
      this.el.tally.textContent = '—';
      return;
    }

    const picked = this.selected();
    if (picked.length > 0) {
      const size = picked.reduce((sum, e) => sum + (e.dir ? 0 : e.size), 0);
      this.el.tally.replaceChildren(
        el('strong', { text: String(picked.length) }),
        document.createTextNode(` selected · ${bytes(size)}`),
      );
      return;
    }

    const { dirs, files, bytes: total } = this.summary;
    const parts = [];
    if (dirs) parts.push(`${dirs} folder${dirs === 1 ? '' : 's'}`);
    parts.push(`${files} file${files === 1 ? '' : 's'}`);

    this.el.tally.replaceChildren(
      document.createTextNode(parts.join(' · ')),
      files ? document.createTextNode(` · ${bytes(total)}`) : document.createTextNode(''),
    );
  }

  renderUsage(usage) {
    const box = this.el.usage;
    if (!usage || !usage.total) {
      box.replaceChildren();
      return;
    }

    const usedRatio = 1 - usage.free / usage.total;
    box.replaceChildren(
      el('span', { text: `${bytes(usage.free)} free` }),
      el(
        'span',
        { class: 'gauge', title: `${Math.round(usedRatio * 100)}% of ${bytes(usage.total)} used` },
        el('span', {
          class: 'gauge__fill',
          style: `--fill:${Math.min(1, Math.max(0, usedRatio)).toFixed(4)}`,
          'data-full': usedRatio > 0.92 ? 'true' : 'false',
        }),
      ),
    );
  }

  syncToolbar() {
    const set = (act, enabled) => {
      this.root.querySelectorAll(`[data-act="${act}"]`).forEach((b) => {
        b.disabled = !enabled;
      });
    };

    const on = this.connected;
    set('back', this.historyIndex >= 0);
    set('forward', this.history[this.historyIndex + 1] !== undefined);
    set('up', on && this.path !== '/');
    set('refresh', on);
    set('new-folder', on);
    set('upload', on);
    set('pane-disconnect', on && !this.isHost);
    this.root.querySelectorAll('[data-act="pane-connect"]').forEach((b) => {
      b.hidden = this.isHost;
    });
  }
}
