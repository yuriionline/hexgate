/**
 * The operator's own computer, as a channel.
 *
 * Every other pane talks to a PHP endpoint over `api.js`. This one talks to the
 * File System Access API in the browser, and deliberately mirrors that same
 * shape — `list`, `read`, `save`, `mkdir` — so the pane, the editor and the
 * transfer dock do not need to know which side they are on.
 *
 * Nothing here touches the network. Files opened from this machine stay on it
 * until the operator drags them to the other pane.
 */

import { P } from './module.php?m=util.js&v=__HEXGATE_V__';

export const LOCAL_CHANNEL = 'browser';

/** Chromium-based browsers only; Firefox and Safari have no directory picker. */
export function localSupported() {
  return typeof window !== 'undefined' && typeof window.showDirectoryPicker === 'function';
}

/**
 * Why the operator cannot use it, in their terms. A secure context is required,
 * which is worth naming separately: it is a deployment fix, not a dead end.
 */
export function localUnsupportedReason() {
  if (typeof window === 'undefined') return null;
  if (!window.isSecureContext) {
    return {
      title: 'Opening your own files needs a secure connection.',
      hint: 'Serve Hexgate over HTTPS, or use http://localhost, and this becomes available.',
    };
  }
  return {
    title: 'This browser cannot browse your computer.',
    hint: 'Chrome, Edge and Opera support it. In Firefox and Safari, use Upload to send files to a server.',
  };
}

/* ------------------------------------------------------------------ kinds */

/* Mirrors src/Support/Mime.php so an entry looks the same on both sides. */
const EDITABLE = new Set([
  'txt', 'md', 'markdown', 'rst', 'log', 'csv', 'tsv', 'json', 'jsonc', 'yml', 'yaml', 'toml',
  'ini', 'env', 'conf', 'cfg', 'xml', 'html', 'htm', 'css', 'scss', 'sass', 'less', 'js', 'mjs',
  'cjs', 'jsx', 'ts', 'tsx', 'php', 'py', 'rb', 'go', 'rs', 'java', 'kt', 'swift', 'c', 'h',
  'cpp', 'hpp', 'cs', 'sh', 'bash', 'zsh', 'ps1', 'sql', 'graphql', 'vue', 'svelte', 'dart',
  'lua', 'pl', 'r', 'tf', 'gitignore', 'dockerfile', 'makefile', 'svg',
]);
const IMAGE = new Set(['png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'bmp', 'ico']);
const AUDIO = new Set(['mp3', 'wav', 'ogg', 'flac', 'm4a', 'aac']);
const VIDEO = new Set(['mp4', 'webm', 'mov', 'mkv', 'avi']);
const ARCHIVE = new Set(['zip', 'gz', 'tgz', 'bz2', 'xz', 'tar', '7z', 'rar']);
const FONT = new Set(['woff', 'woff2', 'ttf', 'otf']);
const BINARY = new Set(['exe', 'dll', 'so', 'bin', 'dmg', 'deb', 'rpm', 'msi', 'app']);
const CONFIG = new Set(['json', 'yml', 'yaml', 'toml', 'ini', 'xml', 'env', 'conf', 'cfg']);
const DOC = new Set(['md', 'txt', 'log', 'rst', 'csv', 'tsv']);

function kindFor(name) {
  const ext = P.ext(name);
  if (IMAGE.has(ext) || ext === 'svg') return 'image';
  if (AUDIO.has(ext)) return 'audio';
  if (VIDEO.has(ext)) return 'video';
  if (ARCHIVE.has(ext)) return 'archive';
  if (FONT.has(ext)) return 'font';
  if (ext === 'pdf') return 'pdf';
  if (BINARY.has(ext)) return 'binary';
  if (CONFIG.has(ext)) return 'config';
  if (DOC.has(ext)) return 'doc';
  if (EDITABLE.has(ext)) return 'code';
  return 'file';
}

function entryFor(name, path, isDir, file = null) {
  const ext = isDir ? '' : P.ext(name);
  return {
    name,
    path,
    dir: isDir,
    size: file ? file.size : 0,
    mtime: file ? Math.floor(file.lastModified / 1000) : null,
    mode: null,
    modeText: null,
    rwx: null,
    owner: null,
    group: null,
    link: false,
    target: null,
    ext,
    kind: isDir ? 'dir' : kindFor(name),
    editable: !isDir && (EDITABLE.has(ext) || ext === ''),
    viewable: !isDir && (IMAGE.has(ext) || AUDIO.has(ext) || VIDEO.has(ext)),
  };
}

/* --------------------------------------------------------------- channel */

export class LocalChannel {
  constructor(rootHandle) {
    this.root = rootHandle;
    this.name = rootHandle.name || 'This computer';
    this.protocol = 'local';
    // Directory handles by normalized path, so navigation does not re-walk the
    // tree from the root on every step.
    this.dirs = new Map([['/', rootHandle]]);
  }

  static async pick() {
    const handle = await window.showDirectoryPicker({ mode: 'readwrite' });
    return new LocalChannel(handle);
  }

  /** Resolve a directory handle, walking and caching as needed. */
  async dirHandle(path) {
    const target = P.normalize(path);
    if (this.dirs.has(target)) return this.dirs.get(target);

    let handle = this.root;
    let walked = '';
    for (const segment of target.split('/').filter(Boolean)) {
      handle = await handle.getDirectoryHandle(segment);
      walked = `${walked}/${segment}`;
      this.dirs.set(walked, handle);
    }
    return handle;
  }

  async fileHandle(path, { create = false } = {}) {
    const parent = await this.dirHandle(P.parent(path));
    return parent.getFileHandle(P.basename(path), { create });
  }

  /** Permission can lapse between sessions; ask again rather than fail opaquely. */
  async ensurePermission() {
    const opts = { mode: 'readwrite' };
    if ((await this.root.queryPermission(opts)) === 'granted') return true;
    return (await this.root.requestPermission(opts)) === 'granted';
  }

  async list(path) {
    const dir = await this.dirHandle(path);
    const base = P.normalize(path);
    const entries = [];

    for await (const [name, handle] of dir.entries()) {
      const childPath = base === '/' ? `/${name}` : `${base}/${name}`;
      if (handle.kind === 'directory') {
        this.dirs.set(childPath, handle);
        entries.push(entryFor(name, childPath, true));
      } else {
        let file = null;
        try {
          file = await handle.getFile();
        } catch {
          // A file that vanished mid-scan should not abort the whole listing.
        }
        entries.push(entryFor(name, childPath, false, file));
      }
    }

    const dirs = entries.filter((e) => e.dir).length;
    const files = entries.length - dirs;

    return {
      path: base,
      entries,
      capabilities: ['move', 'copy'],
      protocol: 'local',
      channel: LOCAL_CHANNEL,
      summary: {
        dirs,
        files,
        bytes: entries.reduce((sum, e) => sum + (e.dir ? 0 : e.size), 0),
      },
    };
  }

  async read(path) {
    const handle = await this.fileHandle(path);
    const file = await handle.getFile();
    return { content: await file.text(), size: file.size, eol: 'lf', truncated: false };
  }

  async getFile(path) {
    const handle = await this.fileHandle(path);
    return handle.getFile();
  }

  async save(path, content) {
    const handle = await this.fileHandle(path, { create: true });
    const writable = await handle.createWritable();
    await writable.write(content);
    await writable.close();
    const file = await handle.getFile();
    return { size: file.size };
  }

  /** Write a Blob or stream from elsewhere (a download from the remote pane). */
  async writeBlob(path, blob) {
    const handle = await this.fileHandle(path, { create: true });
    const writable = await handle.createWritable();
    await writable.write(blob);
    await writable.close();
  }

  async mkdir(dir, name) {
    const parent = await this.dirHandle(dir);
    await parent.getDirectoryHandle(name, { create: true });
  }

  async touch(dir, name) {
    const parent = await this.dirHandle(dir);
    const handle = await parent.getFileHandle(name, { create: true });
    const writable = await handle.createWritable();
    await writable.close();
  }

  async exists(dir, names) {
    const parent = await this.dirHandle(dir);
    const found = [];
    for (const name of names) {
      try {
        await parent.getFileHandle(name);
        found.push(name);
        continue;
      } catch {
        /* not a file; try a directory */
      }
      try {
        await parent.getDirectoryHandle(name);
        found.push(name);
      } catch {
        /* absent */
      }
    }
    return found;
  }

  async remove(items) {
    let deleted = 0;
    const failed = [];

    for (const item of items) {
      try {
        const parent = await this.dirHandle(P.parent(item.path));
        await parent.removeEntry(P.basename(item.path), { recursive: !!item.dir });
        this.forget(item.path);
        deleted += 1;
      } catch (err) {
        failed.push({ path: item.path, reason: err.message });
      }
    }

    return { deleted, failed };
  }

  /**
   * Rename by copy-then-delete. `move()` exists in the spec but is not in every
   * shipping browser, so this takes the path that works everywhere.
   */
  async rename(path, name) {
    const parent = await this.dirHandle(P.parent(path));
    const from = P.basename(path);
    if (from === name) return;

    const handle = await this.entryHandle(parent, from);
    if (handle.kind === 'directory') {
      await this.copyDirectory(handle, parent, name);
      await parent.removeEntry(from, { recursive: true });
    } else {
      const file = await handle.getFile();
      const target = await parent.getFileHandle(name, { create: true });
      const writable = await target.createWritable();
      await writable.write(file);
      await writable.close();
      await parent.removeEntry(from);
    }
    this.forget(path);
  }

  async entryHandle(parent, name) {
    try {
      return await parent.getFileHandle(name);
    } catch {
      return parent.getDirectoryHandle(name);
    }
  }

  async copyDirectory(source, targetParent, name) {
    const target = await targetParent.getDirectoryHandle(name, { create: true });
    for await (const [childName, handle] of source.entries()) {
      if (handle.kind === 'directory') {
        await this.copyDirectory(handle, target, childName);
      } else {
        const file = await handle.getFile();
        const dest = await target.getFileHandle(childName, { create: true });
        const writable = await dest.createWritable();
        await writable.write(file);
        await writable.close();
      }
    }
  }

  /** Drop cached handles at or below a path that just moved or disappeared. */
  forget(path) {
    const prefix = P.normalize(path);
    for (const key of [...this.dirs.keys()]) {
      if (key === prefix || key.startsWith(`${prefix}/`)) this.dirs.delete(key);
    }
  }

  /** Collect files under a path, for sending to the other pane. */
  async collect(path, isDir) {
    if (!isDir) {
      return [{ file: await this.getFile(path), relativePath: '' }];
    }

    const out = [];
    const base = P.basename(path);

    const walk = async (dirPath, prefix) => {
      const dir = await this.dirHandle(dirPath);
      for await (const [name, handle] of dir.entries()) {
        const childPath = `${dirPath}/${name}`.replace('//', '/');
        if (handle.kind === 'directory') {
          await walk(childPath, `${prefix}/${name}`);
        } else {
          out.push({ file: await handle.getFile(), relativePath: `${prefix}/${name}` });
        }
      }
    };

    await walk(P.normalize(path), base);
    return out;
  }
}
