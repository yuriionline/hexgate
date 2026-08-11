/** The single client for api.php. */

const ENDPOINT = 'api.php';

export class ApiError extends Error {
  constructor(message, hint, status) {
    super(message);
    this.name = 'ApiError';
    this.hint = hint || null;
    this.status = status || 0;
  }
}

let csrf = null;

export function setCsrf(token) {
  csrf = token;
}

export function getCsrf() {
  return csrf;
}

function headers(extra = {}) {
  const h = { ...extra };
  if (csrf) h['X-Hexgate-CSRF'] = csrf;
  return h;
}

function payloadHeader(payload) {
  const bytes = new TextEncoder().encode(JSON.stringify(payload));
  let binary = '';
  for (const byte of bytes) binary += String.fromCharCode(byte);
  return btoa(binary).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '');
}

/**
 * A header carries the whole payload when it is small. A file save or a bulk
 * delete is far too big for that, so those fall back to the routing fields
 * alone: `channel` and `path` are what the server cannot work without.
 */
function payloadHeaderFor(payload) {
  const full = payloadHeader(payload);
  if (full.length <= 7000) return full;

  const small = {};
  for (const [key, value] of Object.entries(payload)) {
    if (value === null || value === undefined || typeof value === 'object') continue;
    if (String(value).length <= 512) small[key] = value;
  }

  const compact = payloadHeader(small);
  return compact.length <= 7000 ? compact : '';
}

async function unwrap(response) {
  const text = await response.text();
  let data;

  try {
    data = JSON.parse(text);
  } catch {
    // A PHP fatal, a proxy error page, or an HTML 500 lands here. Show the
    // operator something they can act on rather than "unexpected token <".
    const snippet = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 220);
    throw new ApiError(
      `The server sent back something that is not a Hexgate response (HTTP ${response.status}).`,
      snippet || 'The response body was empty. Check the PHP error log.',
      response.status,
    );
  }

  if (!response.ok || data.ok === false) {
    throw new ApiError(
      data.error || `Request failed with HTTP ${response.status}.`,
      data.hint,
      response.status,
    );
  }

  return data;
}

/** POST JSON. Every mutating call goes through here. */
export async function post(action, payload = {}, options = {}) {
  const query = new URLSearchParams({ action, ...(options.query || {}) });

  // Form encoding, not a raw JSON body. Some shared hosts and WAF modules drop
  // or rewrite `php://input`, which left PHP with an empty payload while the
  // browser had sent every field. $_POST survives that.
  const form = new URLSearchParams();
  for (const [key, value] of Object.entries(payload)) {
    if (value === undefined || value === null) continue;
    form.set(key, typeof value === 'object' ? JSON.stringify(value) : String(value));
  }
  // A JSON copy of the same payload, for any field a proxy mangles in transit.
  form.set('__payload', JSON.stringify(payload));

  // Every action repeats its payload in a header. This host answered the form
  // body with an empty $_POST, which stranded `channel` and made each mutating
  // action fail with "No channel was named for that request." Headers survive
  // that path, and the descriptor is small enough to carry safely.
  const requestHeaders = { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' };
  const encoded = payloadHeaderFor(payload);
  if (encoded) requestHeaders['X-Hexgate-Payload'] = encoded;

  const response = await fetch(`${ENDPOINT}?${query.toString()}`, {
    method: 'POST',
    headers: headers(requestHeaders),
    body: form.toString(),
    signal: options.signal,
    credentials: 'same-origin',
  });

  return unwrap(response);
}

/** POST multipart, with upload progress. Uses XHR because fetch cannot report it. */
export function upload(action, formData, { onProgress, signal } = {}) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', `${ENDPOINT}?action=${encodeURIComponent(action)}`);
    xhr.withCredentials = true;
    if (csrf) xhr.setRequestHeader('X-Hexgate-CSRF', csrf);

    // The file parts stay in the body; only the routing fields repeat in the
    // header, so an upload still knows its channel if $_POST arrives empty.
    const routing = {};
    for (const [key, value] of formData.entries()) {
      if (typeof value === 'string' && value.length <= 512) routing[key] = value;
    }
    const encoded = payloadHeaderFor(routing);
    if (encoded) xhr.setRequestHeader('X-Hexgate-Payload', encoded);

    xhr.upload.addEventListener('progress', (e) => {
      if (onProgress && e.lengthComputable) onProgress(e.loaded, e.total);
    });

    xhr.addEventListener('load', () => {
      let data;
      try {
        data = JSON.parse(xhr.responseText);
      } catch {
        const snippet = xhr.responseText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
        reject(
          new ApiError(
            `The upload got a reply Hexgate could not read (HTTP ${xhr.status}).`,
            snippet.slice(0, 220) ||
              'PHP may have rejected the request size before it reached Hexgate.',
            xhr.status,
          ),
        );
        return;
      }
      if (xhr.status >= 400 || data.ok === false) {
        const err = new ApiError(data.error || 'The upload failed.', data.hint, xhr.status);
        // The server got the request but not the file: this host drops
        // multipart bodies. Say so, so the caller can resend it raw.
        if (/no file arrived/i.test(data.error || '')) err.multipartStripped = true;
        reject(err);
        return;
      }
      resolve(data);
    });

    xhr.addEventListener('error', () =>
      reject(new ApiError('The connection dropped during the upload.', 'Check the network and try again.', 0)),
    );
    xhr.addEventListener('abort', () => {
      const err = new ApiError('Upload cancelled.', null, 0);
      err.cancelled = true;
      reject(err);
    });

    if (signal) {
      if (signal.aborted) xhr.abort();
      else signal.addEventListener('abort', () => xhr.abort(), { once: true });
    }

    xhr.send(formData);
  });
}

/**
 * Send one file as a raw request body, with its metadata in the query string.
 *
 * Multipart is the normal path. Some shared hosts and WAF modules discard the
 * body of a multipart request, which strands the file while the text fields
 * still arrive. A raw body survives that, so it is the fallback.
 */
export function uploadRaw(action, { file, fields = {}, onProgress, signal, body, extra } = {}) {
  return new Promise((resolve, reject) => {
    const query = new URLSearchParams({
      action,
      raw: '1',
      name: file.name,
      size: String((body ?? file).size),
      ...fields,
      ...(extra || {}),
    });

    const xhr = new XMLHttpRequest();
    xhr.open('POST', `${ENDPOINT}?${query.toString()}`);
    xhr.withCredentials = true;
    if (csrf) xhr.setRequestHeader('X-Hexgate-CSRF', csrf);
    // Not multipart: an opaque body PHP will not try to parse into $_POST.
    xhr.setRequestHeader('Content-Type', 'application/octet-stream');

    xhr.upload.addEventListener('progress', (e) => {
      if (onProgress && e.lengthComputable) onProgress(e.loaded, e.total);
    });

    xhr.addEventListener('load', () => {
      let data;
      try {
        data = JSON.parse(xhr.responseText);
      } catch {
        const snippet = xhr.responseText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
        reject(
          new ApiError(
            `The upload got a reply Hexgate could not read (HTTP ${xhr.status}).`,
            snippet.slice(0, 220) || 'The server sent no body.',
            xhr.status,
          ),
        );
        return;
      }
      if (xhr.status >= 400 || data.ok === false) {
        reject(new ApiError(data.error || 'The upload failed.', data.hint, xhr.status));
        return;
      }
      resolve(data);
    });

    xhr.addEventListener('error', () =>
      reject(new ApiError('The connection dropped during the upload.', 'Check the network and try again.', 0)),
    );
    xhr.addEventListener('abort', () => {
      const err = new ApiError('Upload cancelled.', null, 0);
      err.cancelled = true;
      reject(err);
    });

    if (signal) {
      if (signal.aborted) xhr.abort();
      else signal.addEventListener('abort', () => xhr.abort(), { once: true });
    }

    xhr.send(body ?? file);
  });
}

/**
 * Send one file in pieces.
 *
 * A single raw body can still be truncated by a proxy or a request-size limit.
 * Small sequential requests get under those limits; the server stages the
 * pieces and writes the file once the last one lands.
 */
export async function uploadChunked(
  action,
  { file, fields = {}, onProgress, signal, chunkSize = 1024 * 1024 } = {},
) {
  let offset = 0;
  let result = null;
  let size = chunkSize;

  // A zero-byte file still needs one request, or it would never be created.
  do {
    if (signal?.aborted) {
      const err = new ApiError('Upload cancelled.', null, 0);
      err.cancelled = true;
      throw err;
    }

    const end = Math.min(offset + size, file.size);
    const piece = file.slice(offset, end);
    const last = end >= file.size;
    const base = offset;

    try {
      result = await uploadRaw(action, {
        file,
        body: piece,
        fields,
        extra: { offset: String(offset), last: last ? '1' : '0' },
        signal,
        onProgress: (loaded) => onProgress?.(base + loaded),
      });
    } catch (err) {
      // Still truncated: the limit is smaller than this piece. Halve it and
      // retry the same offset rather than giving up on the file.
      const truncated = /part of that file|never reached the server|out of order/i.test(err.message || '');
      if (truncated && size > 16 * 1024) {
        size = Math.floor(size / 4);
        continue;
      }
      throw err;
    }

    offset = end;
  } while (offset < file.size);

  return result;
}

/**
 * Send one file with its bytes in request headers.
 *
 * The last resort. Some hosts discard the request body whatever shape it takes:
 * empty files upload fine, anything with content vanishes. Headers are the one
 * channel still known to work there, because the text fields already arrive
 * that way. Base64 costs a third more on the wire and the pieces are small, so
 * this is slow — but it moves the file.
 */
export async function uploadViaHeaders(
  action,
  { file, fields = {}, onProgress, signal, pieceSize = 24 * 1024 } = {},
) {
  const HEADER_LIMIT = 7000; // conservative: most servers allow 8 KB per header
  let offset = 0;
  let result = null;
  let size = pieceSize;

  do {
    if (signal?.aborted) {
      const err = new ApiError('Upload cancelled.', null, 0);
      err.cancelled = true;
      throw err;
    }

    const end = Math.min(offset + size, file.size);
    const piece = new Uint8Array(await file.slice(offset, end).arrayBuffer());

    let binary = '';
    for (const byte of piece) binary += String.fromCharCode(byte);
    const encoded = btoa(binary).replaceAll('+', '-').replaceAll('/', '_');

    // Split across numbered headers so no single one trips a length limit.
    const headers = {};
    for (let i = 0, at = 0; at < encoded.length; i++, at += HEADER_LIMIT) {
      headers[`X-Hexgate-Chunk${i === 0 ? '' : i}`] = encoded.slice(at, at + HEADER_LIMIT);
    }

    const query = new URLSearchParams({
      action,
      hdr: '1',
      name: file.name,
      size: String(piece.length),
      offset: String(offset),
      last: end >= file.size ? '1' : '0',
      ...fields,
    });

    try {
      result = await sendHeaderPiece(`${ENDPOINT}?${query.toString()}`, headers, signal);
    } catch (err) {
      // Headers too long for this server: use smaller pieces.
      if ((err.status === 431 || err.status === 400 || err.status === 494) && size > 4096) {
        size = Math.floor(size / 2);
        continue;
      }
      throw err;
    }

    offset = end;
    onProgress?.(offset);
  } while (offset < file.size);

  return result;
}

function sendHeaderPiece(url, headers, signal) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', url);
    xhr.withCredentials = true;
    if (csrf) xhr.setRequestHeader('X-Hexgate-CSRF', csrf);
    for (const [name, value] of Object.entries(headers)) xhr.setRequestHeader(name, value);

    xhr.addEventListener('load', () => {
      let data;
      try {
        data = JSON.parse(xhr.responseText);
      } catch {
        reject(
          new ApiError(
            `The upload got a reply Hexgate could not read (HTTP ${xhr.status}).`,
            xhr.responseText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200),
            xhr.status,
          ),
        );
        return;
      }
      if (xhr.status >= 400 || data.ok === false) {
        reject(new ApiError(data.error || 'The upload failed.', data.hint, xhr.status));
        return;
      }
      resolve(data);
    });

    xhr.addEventListener('error', () =>
      reject(new ApiError('The connection dropped during the upload.', 'Check the network and try again.', 0)),
    );
    xhr.addEventListener('abort', () => {
      const err = new ApiError('Upload cancelled.', null, 0);
      err.cancelled = true;
      reject(err);
    });

    if (signal) {
      if (signal.aborted) xhr.abort();
      else signal.addEventListener('abort', () => xhr.abort(), { once: true });
    }

    // No body at all: this host is presumed to discard them.
    xhr.send();
  });
}

/** A GET URL for streaming endpoints the browser fetches itself. */
export function streamUrl(action, params = {}) {
  const query = new URLSearchParams({ action, ...params });
  if (csrf) query.set('csrf', csrf);
  return `${ENDPOINT}?${query.toString()}`;
}

/**
 * Trigger a browser download without leaving the page. A form POST is used for
 * the archive case because the item list can exceed a URL's length.
 */
export function downloadViaForm(action, fields) {
  const form = document.createElement('form');
  form.method = 'POST';
  form.action = `${ENDPOINT}?action=${encodeURIComponent(action)}`;
  form.target = '_blank';
  form.rel = 'noopener';
  form.style.display = 'none';

  const add = (name, value) => {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = name;
    input.value = typeof value === 'string' ? value : JSON.stringify(value);
    form.append(input);
  };

  for (const [key, value] of Object.entries(fields)) add(key, value);
  if (csrf) add('csrf', csrf);

  document.body.append(form);
  form.submit();
  setTimeout(() => form.remove(), 1000);
}

export const api = {
  boot: () => post('boot'),
  unlock: (password) => post('unlock', { password }),
  lock: () => post('lock'),
  // Repeat the protocol in the URL. Some shared-host security modules consume
  // or rewrite JSON fields named "protocol" before PHP sees the request body.
  connect: (descriptor) =>
    post('connect', descriptor, { query: { protocol: descriptor.protocol }, headerFallback: true }),
  disconnect: (channel) => post('disconnect', { channel }),
  list: (channel, path) => post('list', { channel, path }),
  stat: (channel, path) => post('stat', { channel, path }),
  usage: (channel, path) => post('usage', { channel, path }),
  mkdir: (channel, path, name) => post('mkdir', { channel, path, name }),
  touch: (channel, path, name) => post('touch', { channel, path, name }),
  remove: (channel, items) => post('delete', { channel, items }),
  rename: (channel, path, name) => post('rename', { channel, path, name }),
  chmod: (channel, items, mode, recursive) => post('chmod', { channel, items, mode, recursive }),
  read: (channel, path) => post('read', { channel, path }),
  save: (channel, path, content, eol) => post('save', { channel, path, content, eol }),
  exists: (channel, path, names) => post('exists', { channel, path, names }),
  transfer: (payload, signal) => post('transfer', payload, { signal }),
  progress: (token) => post('progress', { token }),
  cancel: (token) => post('cancel', { token }),
};
