/**
 * The in-place editor. Opens a file from any channel, highlights it, saves it
 * straight back over the wire.
 *
 * CodeMirror 5 is used deliberately: it is a single vendored script with no
 * build step, which is the constraint the whole project runs under.
 */

import { $, el, bytes, P, fullDate } from './module.php?m=util.js&v=__HEXGATE_V__';
import { icon, iconEl } from './module.php?m=icons.js&v=__HEXGATE_V__';
import { api, streamUrl } from './module.php?m=api.js&v=__HEXGATE_V__';
import * as channel from './module.php?m=channel.js&v=__HEXGATE_V__';
import { toast, toastError, status, confirmDialog } from './module.php?m=ui.js&v=__HEXGATE_V__';

const MODE_PATH = 'assets/editor/mode/%N/%N.js';

/** Extensions CodeMirror's meta table misses or gets wrong for our purposes. */
const MODE_OVERRIDE = {
  env: { mode: 'shell', name: 'Shell' },
  conf: { mode: 'nginx', name: 'Config' },
  ini: { mode: 'properties', name: 'INI' },
  toml: { mode: 'toml', name: 'TOML' },
  lock: { mode: 'javascript', name: 'Lockfile' },
  vue: { mode: 'htmlmixed', name: 'Vue' },
  svelte: { mode: 'htmlmixed', name: 'Svelte' },
  blade: { mode: 'php', name: 'Blade' },
  twig: { mode: 'htmlmixed', name: 'Twig' },
  jsonc: { mode: 'application/json', name: 'JSON' },
  log: { mode: null, name: 'Log' },
  htaccess: { mode: 'apache', name: 'Apache' },
  gitignore: { mode: null, name: 'Text' },
};

const BARE_NAME_MODE = {
  dockerfile: { mode: 'dockerfile', name: 'Dockerfile' },
  makefile: { mode: 'cmake', name: 'Makefile' },
  '.htaccess': { mode: 'apache', name: 'Apache' },
  '.env': { mode: 'shell', name: 'Env' },
  '.gitignore': { mode: null, name: 'Text' },
};

function resolveMode(filename) {
  const lower = filename.toLowerCase();

  if (BARE_NAME_MODE[lower]) return BARE_NAME_MODE[lower];

  const ext = P.ext(filename);
  if (ext && MODE_OVERRIDE[ext]) return MODE_OVERRIDE[ext];

  const meta = window.CodeMirror?.findModeByFileName?.(filename);
  if (meta) return { mode: meta.mode, name: meta.name, mime: meta.mime };

  return { mode: null, name: 'Plain text' };
}

export class Editor {
  constructor(app) {
    this.app = app;
    this.node = null;
    this.cm = null;
    this.pane = null;
    this.entry = null;
    this.dirty = false;
    this.original = '';
    this.eol = 'lf';
    this.saving = false;

    if (window.CodeMirror) {
      window.CodeMirror.modeURL = MODE_PATH;
    }
  }

  get open() {
    return this.node !== null;
  }

  /* -------------------------------------------------------------- opening */

  async openFile(pane, entry) {
    if (!entry) return;

    if (this.open) {
      const leave = await this.confirmDiscard();
      if (!leave) return;
      this.destroy();
    }

    // Images and media get a viewer, not an editor.
    if (entry.viewable) {
      this.mountViewer(pane, entry);
      return;
    }

    status(`Opening ${entry.name}…`);
    const dismiss = toast('Opening file', entry.name, 'info', 0);

    try {
      const file = await channel.read(pane.channel, entry.path);
      dismiss();

      if (file.binary) {
        toast(
          `${entry.name} is not a text file.`,
          'It contains bytes that are not valid UTF-8. Download it instead of editing it here.',
          'warn',
        );
        status('Ready.');
        return;
      }

      this.mount(pane, entry, file);
      status(`Editing ${entry.name}`);
    } catch (err) {
      dismiss();
      toastError(err);
    }
  }

  /* ---------------------------------------------------------------- mount */

  mount(pane, entry, file) {
    this.pane = pane;
    this.entry = entry;
    this.original = file.content ?? '';
    this.eol = file.eol || 'lf';
    this.dirty = false;

    const info = resolveMode(entry.name);

    const saveBtn = el('button', {
      class: 'btn btn--primary',
      type: 'button',
      html: `${icon('save', 15)}<span>Save</span>`,
      onclick: () => this.save(),
    });

    const body = el('div', { class: 'editor__body' });

    this.node = el(
      'div',
      { class: 'editor', 'data-dirty': 'false', role: 'dialog', 'aria-modal': 'true', 'aria-label': `Editing ${entry.name}` },
      el(
        'div',
        { class: 'editor__bar' },
        iconEl('edit', 16),
        el(
          'div',
          { class: 'editor__file' },
          el('span', { class: 'editor__name', text: entry.name }),
          el('span', { class: 'editor__dirty', title: 'Unsaved changes' }),
          el('span', { class: 'editor__path', text: P.parent(entry.path), title: entry.path }),
        ),
        el(
          'div',
          { class: 'editor__tools' },
          el('button', {
            class: 'icon-btn',
            type: 'button',
            title: 'Find (Ctrl+F)',
            'aria-label': 'Find in file',
            html: icon('search', 15),
            onclick: () => this.cm?.execCommand('find'),
          }),
          el('button', {
            class: 'icon-btn',
            type: 'button',
            title: 'Toggle word wrap',
            'aria-label': 'Toggle word wrap',
            'aria-pressed': 'false',
            html: icon('sort', 15),
            onclick: (e) => this.toggleWrap(e.currentTarget),
          }),
          saveBtn,
          el('button', {
            class: 'btn',
            type: 'button',
            html: `${icon('x', 15)}<span>Close</span>`,
            onclick: () => this.requestClose(),
          }),
        ),
      ),
      body,
      el(
        'div',
        { class: 'editor__foot' },
        el('span', { class: 'editor__lang', text: info.name }),
        el('span', { class: 'editor__where', text: 'Ln 1, Col 1' }),
        el(
          'div',
          { class: 'editor__foot-right' },
          el('span', { class: 'editor__size', text: bytes(file.size) }),
          el('span', { text: this.eol === 'crlf' ? 'CRLF' : 'LF' }),
          el('span', { text: `${pane.protocol.toUpperCase()} · ${pane.name}` }),
        ),
      ),
    );

    document.body.append(this.node);

    this.cm = window.CodeMirror(body, {
      value: this.original,
      mode: info.mime || info.mode || null,
      theme: 'hexgate',
      lineNumbers: true,
      lineWrapping: false,
      indentUnit: 2,
      tabSize: 4,
      indentWithTabs: false,
      smartIndent: true,
      autoCloseBrackets: true,
      matchBrackets: true,
      styleActiveLine: true,
      foldGutter: true,
      gutters: ['CodeMirror-linenumbers', 'CodeMirror-foldgutter'],
      keyMap: 'sublime',
      extraKeys: {
        'Ctrl-S': () => this.save(),
        'Cmd-S': () => this.save(),
        Esc: () => this.requestClose(),
        'Ctrl-/': 'toggleComment',
        'Cmd-/': 'toggleComment',
        Tab: (cm) => {
          if (cm.somethingSelected()) cm.indentSelection('add');
          else cm.replaceSelection(' '.repeat(cm.getOption('indentUnit')), 'end');
        },
      },
    });

    if (info.mode) {
      window.CodeMirror.autoLoadMode(this.cm, info.mode);
    }

    const where = this.node.querySelector('.editor__where');
    const size = this.node.querySelector('.editor__size');

    this.cm.on('cursorActivity', () => {
      const pos = this.cm.getCursor();
      const sel = this.cm.getSelection();
      where.textContent = sel
        ? `Ln ${pos.line + 1}, Col ${pos.ch + 1} · ${sel.length} selected`
        : `Ln ${pos.line + 1}, Col ${pos.ch + 1}`;
    });

    this.cm.on('change', () => {
      const now = this.cm.getValue();
      this.dirty = now !== this.original;
      this.node.dataset.dirty = this.dirty ? 'true' : 'false';
      saveBtn.disabled = !this.dirty;
      size.textContent = bytes(new Blob([now]).size);
    });

    saveBtn.disabled = true;

    this.onWindowKey = (e) => {
      if (e.key === 'Escape' && !document.querySelector('.CodeMirror-dialog')) {
        e.preventDefault();
        this.requestClose();
      }
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        e.preventDefault();
        this.save();
      }
    };
    window.addEventListener('keydown', this.onWindowKey, true);

    this.beforeUnload = (e) => {
      if (this.dirty) {
        e.preventDefault();
        e.returnValue = '';
      }
    };
    window.addEventListener('beforeunload', this.beforeUnload);

    requestAnimationFrame(() => {
      this.cm.refresh();
      this.cm.focus();
    });
  }

  toggleWrap(button) {
    const on = !this.cm.getOption('lineWrapping');
    this.cm.setOption('lineWrapping', on);
    button.setAttribute('aria-pressed', on ? 'true' : 'false');
  }

  /* ------------------------------------------------------------- viewer */

  mountViewer(pane, entry) {
    this.pane = pane;
    this.entry = entry;
    this.dirty = false;

    // A file on this machine never goes to the server to be previewed; it is
    // read straight into a blob URL, which is revoked when the viewer closes.
    const local = channel.localChannel(pane.channel);
    let url = streamUrl('preview', { channel: pane.channel, path: entry.path });
    if (local) {
      url = '';
      local
        .getFile(entry.path)
        .then((file) => {
          this.blobUrl = URL.createObjectURL(file);
          const node = this.node?.querySelector('img, video, audio');
          if (node) node.src = this.blobUrl;
        })
        .catch((err) => toastError(err));
    }
    const kind = entry.kind;

    let media;
    if (kind === 'image') {
      media = el('img', { src: url, alt: entry.name });
    } else if (kind === 'video') {
      media = el('video', { src: url, controls: true, preload: 'metadata' });
    } else if (kind === 'audio') {
      media = el('audio', { src: url, controls: true, preload: 'metadata' });
    } else {
      media = el('p', { class: 'hint', text: 'No preview available for this file type.' });
    }

    const dims = el('span', { class: 'editor__size', text: bytes(entry.size) });

    if (kind === 'image') {
      media.addEventListener('load', () => {
        dims.textContent = `${media.naturalWidth} × ${media.naturalHeight} · ${bytes(entry.size)}`;
      });
      media.addEventListener('error', () => {
        media.replaceWith(el('p', { class: 'hint', text: 'That image could not be loaded from the server.' }));
      });
    }

    this.node = el(
      'div',
      { class: 'editor', role: 'dialog', 'aria-modal': 'true', 'aria-label': `Viewing ${entry.name}` },
      el(
        'div',
        { class: 'editor__bar' },
        iconEl(kind === 'image' ? 'file-image' : 'file-media', 16),
        el(
          'div',
          { class: 'editor__file' },
          el('span', { class: 'editor__name', text: entry.name }),
          el('span', { class: 'editor__path', text: P.parent(entry.path), title: entry.path }),
        ),
        el(
          'div',
          { class: 'editor__tools' },
          el('button', {
            class: 'btn',
            type: 'button',
            html: `${icon('download', 15)}<span>Download</span>`,
            onclick: () => this.app.downloadEntry(pane, entry),
          }),
          el('button', {
            class: 'btn',
            type: 'button',
            html: `${icon('x', 15)}<span>Close</span>`,
            onclick: () => this.destroy(),
          }),
        ),
      ),
      el('div', { class: 'viewer' }, media),
      el(
        'div',
        { class: 'editor__foot' },
        el('span', { text: entry.kind }),
        el('div', { class: 'editor__foot-right' }, dims, el('span', { text: fullDate(entry.mtime) })),
      ),
    );

    document.body.append(this.node);

    this.onWindowKey = (e) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        this.destroy();
      }
    };
    window.addEventListener('keydown', this.onWindowKey, true);
  }

  /* ---------------------------------------------------------------- save */

  async save() {
    if (!this.cm || this.saving || !this.dirty) return;

    this.saving = true;
    const content = this.cm.getValue();
    const done = this.pane.busy(`Saving ${this.entry.name}…`);

    try {
      const result = await channel.save(this.pane.channel, this.entry.path, content, this.eol);
      this.original = content;
      this.dirty = false;
      this.node.dataset.dirty = 'false';
      this.node.querySelector('.editor__tools .btn--primary').disabled = true;

      toast('Saved', `${this.entry.name} · ${bytes(result.size)}`, 'good', 2600);
      status(`Saved ${this.entry.name}.`, 'good');
      this.pane.reload({ keepScroll: true });
    } catch (err) {
      toastError(err);
    } finally {
      done();
      this.saving = false;
    }
  }

  confirmDiscard() {
    if (!this.dirty) return Promise.resolve(true);
    return confirmDialog({
      title: 'Discard unsaved changes?',
      lede: `<strong>${this.entry.name}</strong> has edits that were never sent to the server.`,
      detail: 'Closing now throws them away. There is no undo once the editor is gone.',
      confirmLabel: 'Discard changes',
      danger: true,
    });
  }

  async requestClose() {
    const ok = await this.confirmDiscard();
    if (ok) this.destroy();
  }

  destroy() {
    if (this.onWindowKey) window.removeEventListener('keydown', this.onWindowKey, true);
    if (this.beforeUnload) window.removeEventListener('beforeunload', this.beforeUnload);

    // A local preview holds an object URL open until it is revoked.
    if (this.blobUrl) {
      URL.revokeObjectURL(this.blobUrl);
      this.blobUrl = null;
    }

    this.node?.remove();
    this.node = null;
    this.cm = null;
    this.entry = null;
    this.dirty = false;
    status('Ready.');

    this.app.activePane?.el.listing.focus();
  }
}
