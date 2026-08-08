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
  const response = await fetch(`${ENDPOINT}?action=${encodeURIComponent(action)}`, {
    method: 'POST',
    headers: headers({ 'Content-Type': 'application/json' }),
    body: JSON.stringify(payload),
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

    xhr.send(formData);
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
  connect: (descriptor) => post('connect', descriptor),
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
