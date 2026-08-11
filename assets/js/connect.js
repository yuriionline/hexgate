/** The connect dialog: one sheet, protocol-aware. */

import { el } from './module.php?m=util.js&v=__HEXGATE_V__';
import { icon, iconEl } from './module.php?m=icons.js&v=__HEXGATE_V__';
import { api } from './module.php?m=api.js&v=__HEXGATE_V__';
import { dialog } from './module.php?m=ui.js&v=__HEXGATE_V__';

/* Order here is the order shown in the sheet. */
const PROTOCOLS = {
  ftp: {
    label: 'FTP',
    note: 'Plain, unencrypted',
    port: 21,
    icon: 'server',
    fields: ['host', 'credentials', 'ftpmode'],
  },
  ftps: {
    label: 'FTPS',
    note: 'FTP over TLS',
    port: 21,
    icon: 'shield',
    fields: ['host', 'credentials', 'ftpmode', 'tls'],
  },
  sftp: {
    label: 'SFTP',
    note: 'SSH file transfer',
    port: 22,
    icon: 'terminal',
    fields: ['host', 'credentials', 'key'],
  },
  webdav: {
    label: 'WebDAV',
    note: 'HTTP-based shares',
    port: null,
    icon: 'cloud',
    fields: ['url', 'port', 'credentials', 'tls'],
  },
};

/**
 * The port a WebDAV URL will actually use: an explicit one if the operator
 * typed it, otherwise the scheme's default. Bare hosts are treated as https,
 * which is what the server assumes when no scheme is given.
 */
function portFromUrl(value) {
  const raw = String(value || '').trim();
  if (raw === '') return '';

  const withScheme = /^https?:\/\//i.test(raw) ? raw : `https://${raw}`;
  try {
    const parsed = new URL(withScheme);
    if (parsed.port) return parsed.port;
    return parsed.protocol === 'http:' ? '80' : '443';
  } catch {
    return '';
  }
}

/**
 * Opens the connect sheet. Resolves with { channel, connection, listing } or
 * null when the operator backs out.
 */
export function openConnectDialog({ protocols, onConnected }) {
  const available = Object.keys(PROTOCOLS).filter((p) => protocols.includes(p));
  if (available.length === 0) {
    return Promise.resolve(null);
  }

  // First available, which is the order above: FTP unless it is switched off.
  let current = available[0];

  return dialog((close) => {
    const body = el('div', { style: 'display:grid;gap:var(--s4)' });
    const errorBox = el('div', { class: 'warn', hidden: true }, iconEl('alert', 15), el('span'));

    const submitBtn = el('button', {
      class: 'btn btn--primary',
      type: 'submit',
      html: `${icon('plug', 15)}<span>Connect</span>`,
    });

    // A single object holds the form state so switching protocols keeps what
    // still applies (host, user, password) instead of wiping the form.
    const state = {
      host: '',
      port: '',
      webdavPort: '',
      username: '',
      password: '',
      url: '',
      privateKey: '',
      passphrase: '',
      start: '',
      name: '',
      security: 'explicit',
      passive: true,
      verifyPeer: true,
    };

    const protoRow = el(
      'div',
      { class: 'protos', role: 'group', 'aria-label': 'Protocol' },
      ...available.map((key) =>
        el(
          'button',
          {
            class: 'proto',
            type: 'button',
            'aria-pressed': key === current ? 'true' : 'false',
            'data-proto': key,
            onclick: () => {
              current = key;
              protoRow.querySelectorAll('.proto').forEach((b) => {
                b.setAttribute('aria-pressed', b.dataset.proto === key ? 'true' : 'false');
              });
              paint();
            },
          },
          el('span', { class: 'proto__name', text: PROTOCOLS[key].label }),
          el('span', { class: 'proto__note', text: PROTOCOLS[key].note }),
        ),
      ),
    );

    const fieldsBox = el('div', { style: 'display:grid;gap:var(--s4)' });

    const bind = (input, key, transform = (v) => v) => {
      input.addEventListener('input', () => {
        state[key] = transform(input.type === 'checkbox' ? input.checked : input.value);
      });
      return input;
    };

    function textField(id, label, key, { placeholder = '', type = 'text', mono = false, autocomplete = 'off' } = {}) {
      const input = el('input', {
        class: `input${mono ? ' input--mono' : ''}`,
        id,
        type,
        placeholder,
        value: state[key],
        autocomplete,
        spellcheck: 'false',
      });
      bind(input, key);
      return el('div', { class: 'field' }, el('label', { for: id, text: label }), input);
    }

    function paint() {
      const spec = PROTOCOLS[current];
      fieldsBox.replaceChildren();
      errorBox.hidden = true;

      if (spec.fields.includes('host')) {
        const host = el('input', {
          class: 'input',
          id: 'c-host',
          type: 'text',
          placeholder: 'files.example.com',
          value: state.host,
          autocomplete: 'off',
          spellcheck: 'false',
          required: true,
        });
        bind(host, 'host');

        const port = el('input', {
          class: 'input input--mono',
          id: 'c-port',
          type: 'number',
          min: '1',
          max: '65535',
          placeholder: String(spec.port ?? ''),
          value: state.port,
          autocomplete: 'off',
        });
        bind(port, 'port');

        fieldsBox.append(
          el(
            'div',
            { class: 'grid-host-port' },
            el('div', { class: 'field' }, el('label', { for: 'c-host', text: 'Host' }), host),
            el('div', { class: 'field' }, el('label', { for: 'c-port', text: 'Port' }), port),
          ),
        );
      }

      if (spec.fields.includes('url')) {
        const url = el('input', {
          class: 'input input--mono',
          id: 'c-url',
          type: 'text',
          placeholder: 'https://cloud.example.com/remote.php/dav/files/you',
          value: state.url,
          autocomplete: 'off',
          spellcheck: 'false',
        });
        bind(url, 'url');

        const port = el('input', {
          class: 'input input--mono',
          id: 'c-port',
          type: 'number',
          min: '1',
          max: '65535',
          value: state.webdavPort,
          autocomplete: 'off',
        });
        bind(port, 'webdavPort');

        // The port the connection will actually use, shown as a real number
        // rather than the word "default". Typing a URL fills it in; editing it
        // by hand takes over from there.
        const showPort = () => {
          if (state.webdavPort !== '') return;
          port.value = portFromUrl(state.url);
        };

        url.addEventListener('input', showPort);
        port.addEventListener('input', () => {
          // An emptied field falls back to whatever the URL implies.
          if (port.value === '') showPort();
        });
        showPort();

        fieldsBox.append(
          el(
            'div',
            { class: 'grid-host-port' },
            el('div', { class: 'field' }, el('label', { for: 'c-url', text: 'WebDAV URL' }), url),
            el('div', { class: 'field' }, el('label', { for: 'c-port', text: 'Port' }), port),
          ),
          el('p', {
            class: 'hint',
            text: 'The port follows the URL unless you set it yourself. Nextcloud and ownCloud usually need an app password.',
          }),
        );
      }

      if (spec.fields.includes('credentials')) {
        const user = el('input', {
          class: 'input',
          id: 'c-user',
          type: 'text',
          placeholder: current === 'ftp' ? 'anonymous' : 'username',
          value: state.username,
          autocomplete: 'username',
          spellcheck: 'false',
        });
        bind(user, 'username');

        const pass = el('input', {
          class: 'input',
          id: 'c-pass',
          type: 'password',
          value: state.password,
          autocomplete: 'current-password',
        });
        bind(pass, 'password');

        fieldsBox.append(
          el(
            'div',
            { class: 'grid-2' },
            el('div', { class: 'field' }, el('label', { for: 'c-user', text: 'Username' }), user),
            el('div', { class: 'field' }, el('label', { for: 'c-pass', text: 'Password' }), pass),
          ),
        );
      }

      if (spec.fields.includes('key')) {
        const key = el('textarea', {
          class: 'textarea',
          id: 'c-key',
          placeholder: '-----BEGIN OPENSSH PRIVATE KEY-----',
          spellcheck: 'false',
        });
        key.value = state.privateKey;
        bind(key, 'privateKey');

        const phrase = el('input', {
          class: 'input',
          id: 'c-phrase',
          type: 'password',
          autocomplete: 'off',
          value: state.passphrase,
        });
        bind(phrase, 'passphrase');

        const pasteBtn = el('button', {
          class: 'btn',
          type: 'button',
          html: `${icon('clipboard', 14)}<span>Paste from clipboard</span>`,
          onclick: async () => {
            try {
              const text = await navigator.clipboard.readText();
              key.value = text;
              state.privateKey = text;
            } catch {
              key.focus();
            }
          },
        });

        const loadBtn = el('button', {
          class: 'btn',
          type: 'button',
          html: `${icon('key', 14)}<span>Load key file</span>`,
          onclick: () => {
            const picker = el('input', { type: 'file', accept: '.pem,.key,.ppk,.openssh,*' });
            picker.addEventListener('change', async () => {
              const file = picker.files?.[0];
              if (!file) return;
              const text = await file.text();
              key.value = text;
              state.privateKey = text;
            });
            picker.click();
          },
        });

        fieldsBox.append(
          el(
            'details',
            { class: 'advanced', open: state.privateKey !== '' },
            el('summary', { text: 'Private key' }),
            el(
              'div',
              { class: 'field' },
              el('label', { for: 'c-key', text: 'Key (OpenSSH, PKCS#1 or PKCS#8)' }),
              key,
              el('div', { style: 'display:flex;gap:var(--s2);margin-top:var(--s1)' }, loadBtn, pasteBtn),
            ),
            el('div', { class: 'field' }, el('label', { for: 'c-phrase', text: 'Key passphrase' }), phrase),
            el('p', {
              class: 'hint',
              text: 'The key is held in this browser session only and is never written to disk by Hexgate.',
            }),
          ),
        );
      }

      /* --- advanced block ------------------------------------------------ */
      const advanced = el('details', { class: 'advanced' }, el('summary', { text: 'Advanced' }));

      if (spec.fields.includes('ftpmode')) {
        const passive = el('input', { type: 'checkbox', checked: state.passive });
        passive.addEventListener('change', () => {
          state.passive = passive.checked;
        });
        advanced.append(
          el(
            'div',
            { class: 'field' },
            el('span', { class: 'field-label', text: 'Connection mode' }),
            el('label', { class: 'check' }, passive, el('span', { text: 'Passive mode (recommended behind NAT)' })),
          ),
        );
      }

      if (spec.fields.includes('tls')) {
        if (current === 'ftps') {
          const sec = el(
            'select',
            { class: 'select', id: 'c-sec' },
            el('option', { value: 'explicit', text: 'Explicit (AUTH TLS on port 21)' }),
            el('option', { value: 'implicit', text: 'Implicit (TLS from connect, port 990)' }),
          );
          sec.value = state.security;
          sec.addEventListener('change', () => {
            state.security = sec.value;
          });
          advanced.append(el('div', { class: 'field' }, el('label', { for: 'c-sec', text: 'TLS mode' }), sec));
        }

        const verify = el('input', { type: 'checkbox', checked: state.verifyPeer });
        const warnBox = el('div', { class: 'warn', hidden: state.verifyPeer }, iconEl('alert', 14),
          el('span', { text: 'Without verification, Hexgate cannot tell the real server from an interceptor. Only do this on a network you trust.' }));

        verify.addEventListener('change', () => {
          state.verifyPeer = verify.checked;
          warnBox.hidden = verify.checked;
        });

        advanced.append(
          el(
            'div',
            { class: 'field' },
            el('span', { class: 'field-label', text: 'Certificate' }),
            el('label', { class: 'check' }, verify, el('span', { text: 'Verify the TLS certificate' })),
            warnBox,
          ),
        );
      }

      advanced.append(
        textField('c-start', 'Start folder', 'start', { placeholder: '/', mono: true }),
        textField('c-name', 'Label for this pane', 'name', { placeholder: 'optional' }),
      );

      fieldsBox.append(advanced);

      if (current === 'ftp') {
        fieldsBox.append(
          el(
            'div',
            { class: 'warn warn--caution' },
            iconEl('alert', 15),
            el('span', {
              text: 'Plain FTP sends the password and every byte unencrypted. Prefer SFTP or FTPS where the server offers it.',
            }),
          ),
        );
      }
    }

    paint();
    body.append(protoRow, fieldsBox, errorBox);

    let busy = false;

    const submit = async () => {
      if (busy) return;
      const spec = PROTOCOLS[current];

      if (spec.fields.includes('host') && !state.host.trim()) {
        showError('A host is required.', 'Enter the server name or IP address.');
        return;
      }
      if (spec.fields.includes('url') && !state.url.trim()) {
        showError('A WebDAV URL is required.', 'For example https://cloud.example.com/remote.php/dav/files/you');
        return;
      }
      // For WebDAV the field is authoritative: it shows a real number, and the
      // operator may have accepted it without typing. Read what is displayed.
      const port =
        current === 'webdav'
          ? state.webdavPort || portFromUrl(state.url)
          : state.port;
      if (port && (Number(port) < 1 || Number(port) > 65535)) {
        showError('That port is not valid.', 'Enter a number from 1 to 65535.');
        return;
      }

      busy = true;
      submitBtn.disabled = true;
      submitBtn.innerHTML = `${icon('refresh', 15)}<span>Connecting…</span>`;
      errorBox.hidden = true;

      try {
        const result = await api.connect({
          protocol: current,
          host: state.host.trim(),
          port: port ? Number(port) : spec.port || 0,
          username: state.username,
          password: state.password,
          privateKey: state.privateKey,
          passphrase: state.passphrase,
          url: state.url.trim(),
          security: state.security,
          passive: state.passive,
          verifyPeer: state.verifyPeer,
          start: state.start.trim(),
          name: state.name.trim(),
        });

        close(result);
        onConnected?.(result);
      } catch (err) {
        showError(err.message, err.hint);
      } finally {
        busy = false;
        submitBtn.disabled = false;
        submitBtn.innerHTML = `${icon('plug', 15)}<span>Connect</span>`;
      }
    };

    function showError(message, hint) {
      errorBox.hidden = false;
      errorBox.lastElementChild.replaceChildren(
        el('strong', { text: message, style: 'display:block;font-weight:600' }),
        hint ? el('span', { text: hint, style: 'display:block;margin-top:2px;opacity:.85' }) : null,
      );
      errorBox.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    submitBtn.addEventListener('click', (e) => {
      e.preventDefault();
      submit();
    });

    return {
      title: 'Connect to a server',
      icon: 'plug',
      wide: true,
      onSubmit: submit,
      body,
      footer: [
        el('span', { class: 'hint', text: 'Credentials live in this session only.' }),
        el('div', { class: 'spacer' }),
        el('button', { class: 'btn', type: 'button', text: 'Cancel', onclick: () => close(null) }),
        submitBtn,
      ],
      focus: '#c-host, #c-url',
    };
  });
}
