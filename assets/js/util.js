/** Small shared helpers. No dependencies. */

export const $ = (sel, root = document) => root.querySelector(sel);
export const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

export function el(tag, attrs = {}, ...kids) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === null || v === undefined || v === false) continue;
    if (k === 'class') node.className = v;
    else if (k === 'html') node.innerHTML = v;
    else if (k === 'text') node.textContent = v;
    else if (k.startsWith('on') && typeof v === 'function') node.addEventListener(k.slice(2), v);
    else node.setAttribute(k, v === true ? '' : String(v));
  }
  for (const kid of kids.flat()) {
    if (kid === null || kid === undefined || kid === false) continue;
    node.append(kid instanceof Node ? kid : document.createTextNode(String(kid)));
  }
  return node;
}

const UNITS = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

export function bytes(n) {
  if (!Number.isFinite(n) || n < 0) return '—';
  if (n === 0) return '0 B';
  let i = 0;
  let v = n;
  while (v >= 1024 && i < UNITS.length - 1) {
    v /= 1024;
    i += 1;
  }
  const digits = i === 0 ? 0 : v >= 100 ? 0 : v >= 10 ? 1 : 2;
  return `${v.toFixed(digits)} ${UNITS[i]}`;
}

export function rate(bytesPerSecond) {
  if (!Number.isFinite(bytesPerSecond) || bytesPerSecond <= 0) return '';
  return `${bytes(bytesPerSecond)}/s`;
}

export function duration(seconds) {
  if (!Number.isFinite(seconds) || seconds < 0) return '';
  if (seconds < 60) return `${Math.round(seconds)}s`;
  const m = Math.floor(seconds / 60);
  const s = Math.round(seconds % 60);
  if (m < 60) return `${m}m ${String(s).padStart(2, '0')}s`;
  return `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`;
}

const NOW = () => Date.now() / 1000;

/** "3 minutes ago" for recent stamps, an absolute date beyond a week. */
export function when(ts) {
  if (!ts) return '—';
  const diff = NOW() - ts;
  if (diff < 45) return 'just now';
  if (diff < 5400) return `${Math.round(diff / 60)} min ago`;
  if (diff < 86400) return `${Math.round(diff / 3600)} hr ago`;
  if (diff < 604800) return `${Math.round(diff / 86400)}d ago`;

  const d = new Date(ts * 1000);
  const sameYear = d.getFullYear() === new Date().getFullYear();
  return d.toLocaleDateString(undefined, {
    day: 'numeric',
    month: 'short',
    year: sameYear ? undefined : 'numeric',
  });
}

export function fullDate(ts) {
  if (!ts) return 'unknown';
  return new Date(ts * 1000).toLocaleString(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
  });
}

/* --- path arithmetic, matching src/Support/Path.php --- */

export const P = {
  normalize(path) {
    const out = [];
    for (const seg of String(path).replace(/\\/g, '/').split('/')) {
      if (seg === '' || seg === '.') continue;
      if (seg === '..') out.pop();
      else out.push(seg);
    }
    return `/${out.join('/')}`;
  },
  join(base, ...parts) {
    return P.normalize([base, ...parts].join('/'));
  },
  parent(path) {
    const p = P.normalize(path);
    if (p === '/') return '/';
    const cut = p.lastIndexOf('/');
    return cut === 0 ? '/' : p.slice(0, cut);
  },
  basename(path) {
    const p = P.normalize(path);
    return p === '/' ? '/' : p.slice(p.lastIndexOf('/') + 1);
  },
  ext(path) {
    const name = P.basename(path);
    const dot = name.lastIndexOf('.');
    return dot <= 0 ? '' : name.slice(dot + 1).toLowerCase();
  },
  contains(root, child) {
    const r = P.normalize(root).replace(/\/$/, '');
    const c = P.normalize(child);
    return r === '' || c === r || c.startsWith(`${r}/`);
  },
  /** Split into [{name, path}] for breadcrumbs. */
  segments(path) {
    const p = P.normalize(path);
    const out = [{ name: '/', path: '/' }];
    let cursor = '';
    for (const seg of p.split('/').filter(Boolean)) {
      cursor += `/${seg}`;
      out.push({ name: seg, path: cursor });
    }
    return out;
  },
};

/** Natural sort that keeps `file2` before `file10`. */
const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
export const compareNames = (a, b) => collator.compare(a, b);

export function debounce(fn, ms) {
  let timer;
  return (...args) => {
    clearTimeout(timer);
    timer = setTimeout(() => fn(...args), ms);
  };
}

export function throttle(fn, ms) {
  let last = 0;
  let queued = null;
  return (...args) => {
    const now = performance.now();
    if (now - last >= ms) {
      last = now;
      fn(...args);
    } else if (!queued) {
      queued = setTimeout(() => {
        queued = null;
        last = performance.now();
        fn(...args);
      }, ms - (now - last));
    }
  };
}

export function uid() {
  return Math.random().toString(16).slice(2, 10) + Date.now().toString(16).slice(-6);
}

export function escapeHtml(text) {
  return String(text).replace(
    /[&<>"']/g,
    (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c],
  );
}

/** Octal 755 <-> the nine permission bits. */
export const perms = {
  toBits(octal) {
    const n = parseInt(String(octal), 8) || 0;
    return {
      ur: !!(n & 0o400), uw: !!(n & 0o200), ux: !!(n & 0o100),
      gr: !!(n & 0o040), gw: !!(n & 0o020), gx: !!(n & 0o010),
      or: !!(n & 0o004), ow: !!(n & 0o002), ox: !!(n & 0o001),
      setuid: !!(n & 0o4000), setgid: !!(n & 0o2000), sticky: !!(n & 0o1000),
    };
  },
  fromBits(b) {
    let n = 0;
    if (b.ur) n |= 0o400; if (b.uw) n |= 0o200; if (b.ux) n |= 0o100;
    if (b.gr) n |= 0o040; if (b.gw) n |= 0o020; if (b.gx) n |= 0o010;
    if (b.or) n |= 0o004; if (b.ow) n |= 0o002; if (b.ox) n |= 0o001;
    if (b.setuid) n |= 0o4000; if (b.setgid) n |= 0o2000; if (b.sticky) n |= 0o1000;
    return n.toString(8).padStart(3, '0');
  },
  toRwx(octal) {
    const n = parseInt(String(octal), 8) || 0;
    let out = '';
    for (let shift = 6; shift >= 0; shift -= 3) {
      const bits = (n >> shift) & 7;
      out += (bits & 4 ? 'r' : '-') + (bits & 2 ? 'w' : '-') + (bits & 1 ? 'x' : '-');
    }
    return out;
  },
};

/** Is this platform a Mac? Changes which modifier the shortcut hints show. */
export const IS_MAC = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
export const MOD = IS_MAC ? '\u2318' : 'Ctrl';
export const modKey = (e) => (IS_MAC ? e.metaKey : e.ctrlKey);
