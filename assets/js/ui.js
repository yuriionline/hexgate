/** Toasts, dialogs and the context menu. */

import { $, el, uid } from './module.php?m=util.js&v=__HEXGATE_V__';
import { icon, iconEl } from './module.php?m=icons.js&v=__HEXGATE_V__';

/* ========================================================================
   Status line
   ======================================================================== */

let statusTimer = null;

export function status(message, tone = '') {
  const node = $('#status-msg');
  if (!node) return;
  node.textContent = message;
  node.dataset.tone = tone;

  clearTimeout(statusTimer);
  if (tone) {
    statusTimer = setTimeout(() => {
      node.dataset.tone = '';
    }, 6000);
  }
}

/* ========================================================================
   Toasts
   ======================================================================== */

const TONE_ICON = { error: 'alert', good: 'check', warn: 'alert', info: 'info' };

export function toast(title, hint = '', tone = 'info', ms = null) {
  const host = $('#toasts');
  if (!host) return () => {};

  const node = el(
    'div',
    { class: 'toast', 'data-tone': tone, role: tone === 'error' ? 'alert' : 'status' },
    iconEl(TONE_ICON[tone] || 'info', 16, 'toast__icon'),
    el('div', {}, el('div', { class: 'toast__title', text: title }), hint ? el('div', { class: 'toast__hint', text: hint }) : null),
    el('button', {
      class: 'icon-btn',
      type: 'button',
      'aria-label': 'Dismiss',
      html: icon('x', 14),
      onclick: () => dismiss(),
    }),
  );

  host.append(node);

  let timer = null;
  const dismiss = () => {
    if (!node.isConnected) return;
    clearTimeout(timer);
    node.dataset.leaving = 'true';
    node.addEventListener('animationend', () => node.remove(), { once: true });
    setTimeout(() => node.remove(), 400);
  };

  const life = ms ?? (tone === 'error' ? 9000 : 4200);
  if (life > 0) timer = setTimeout(dismiss, life);

  // Reading a long error should not be a race against the timer.
  node.addEventListener('mouseenter', () => clearTimeout(timer));
  node.addEventListener('mouseleave', () => {
    if (life > 0) timer = setTimeout(dismiss, 1800);
  });

  return dismiss;
}

export function toastError(err) {
  const title = err?.message || 'Something went wrong.';
  const hint = err?.hint || '';
  toast(title, hint, 'error');
  status(title, 'error');
}

/* ========================================================================
   Dialogs
   ======================================================================== */

let openDialog = null;

/**
 * Show a modal. `build(close)` returns { title, body, footer, wide, onOpen }.
 * Resolves with whatever `close(value)` is called with.
 */
export function dialog(build) {
  return new Promise((resolve) => {
    const previous = document.activeElement;
    const scrim = el('div', { class: 'scrim' });

    const close = (value) => {
      if (!scrim.isConnected) return;
      document.removeEventListener('keydown', onKey, true);
      scrim.remove();
      openDialog = null;
      if (previous && previous.focus) previous.focus();
      resolve(value);
    };

    const spec = build(close);

    const sheet = el('div', {
      class: `sheet${spec.wide ? ' sheet--wide' : ''}${spec.narrow ? ' sheet--narrow' : ''}`,
      role: 'dialog',
      'aria-modal': 'true',
      'aria-label': spec.title,
    });

    const head = el(
      'div',
      { class: 'sheet__head' },
      spec.icon ? iconEl(spec.icon, 18) : null,
      el('h2', { text: spec.title }),
      el('button', {
        class: 'icon-btn',
        type: 'button',
        'aria-label': 'Close',
        html: icon('x', 15),
        onclick: () => close(spec.cancelValue ?? null),
      }),
    );

    const body = el('div', { class: 'sheet__body' });
    if (spec.body) body.append(...[spec.body].flat().filter(Boolean));

    sheet.append(head, body);

    if (spec.footer) {
      sheet.append(el('div', { class: 'sheet__foot' }, ...[spec.footer].flat().filter(Boolean)));
    }

    // A form wrapper gives Enter-to-submit for free.
    if (spec.onSubmit) {
      const form = el('form', { onsubmit: (e) => { e.preventDefault(); spec.onSubmit(); } });
      form.style.display = 'contents';
      form.append(...sheet.childNodes);
      sheet.append(form);
    }

    scrim.append(sheet);
    scrim.addEventListener('mousedown', (e) => {
      if (e.target === scrim) close(spec.cancelValue ?? null);
    });

    const onKey = (e) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        e.preventDefault();
        close(spec.cancelValue ?? null);
      }
      if (e.key === 'Tab') trapFocus(e, sheet);
    };
    document.addEventListener('keydown', onKey, true);

    document.body.append(scrim);
    openDialog = close;

    requestAnimationFrame(() => {
      const target = spec.focus ? sheet.querySelector(spec.focus) : sheet.querySelector('input, select, textarea, button');
      if (target) {
        target.focus();
        if (target.select && spec.selectAll !== false && target.tagName === 'INPUT') target.select();
      }
      spec.onOpen?.(sheet, close);
    });
  });
}

const FOCUSABLE =
  'a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])';

function trapFocus(e, root) {
  const nodes = Array.from(root.querySelectorAll(FOCUSABLE)).filter(
    (n) => n.offsetParent !== null || n === document.activeElement,
  );
  if (nodes.length === 0) return;

  const first = nodes[0];
  const last = nodes[nodes.length - 1];

  if (e.shiftKey && document.activeElement === first) {
    e.preventDefault();
    last.focus();
  } else if (!e.shiftKey && document.activeElement === last) {
    e.preventDefault();
    first.focus();
  }
}

export function closeDialog() {
  openDialog?.(null);
}

export const hasDialog = () => openDialog !== null;

/* ---- ready-made dialogs ------------------------------------------------ */

export function confirmDialog({
  title,
  lede,
  detail,
  confirmLabel = 'Confirm',
  danger = false,
  icon: iconName = 'alert',
  list = null,
}) {
  return dialog((close) => ({
    title,
    icon: iconName,
    narrow: !list,
    cancelValue: false,
    body: [
      lede ? el('p', { class: 'sheet__lede', html: lede }) : null,
      list && list.length
        ? el(
            'ul',
            { class: 'name-list' },
            ...list.slice(0, 60).map((item) =>
              el(
                'li',
                {},
                iconEl(item.dir ? 'folder' : 'file', 13),
                el('span', { text: item.name }),
              ),
            ),
            list.length > 60
              ? el('li', { class: 'name-list__more', text: `and ${list.length - 60} more` })
              : null,
          )
        : null,
      detail ? el('p', { class: 'hint', text: detail }) : null,
    ],
    footer: [
      el('div', { class: 'spacer' }),
      el('button', { class: 'btn', type: 'button', text: 'Cancel', onclick: () => close(false) }),
      el('button', {
        class: `btn ${danger ? 'btn--danger' : 'btn--primary'}`,
        type: 'button',
        text: confirmLabel,
        onclick: () => close(true),
      }),
    ],
    onOpen: (sheet) => {
      sheet.querySelector('.sheet__foot .btn:last-child')?.focus();
    },
  }));
}

export function promptDialog({
  title,
  label,
  value = '',
  placeholder = '',
  confirmLabel = 'Save',
  hint = '',
  icon: iconName = 'rename',
  selectExtension = false,
  validate = null,
}) {
  return dialog((close) => {
    const input = el('input', {
      class: 'input input--mono',
      type: 'text',
      value,
      placeholder,
      spellcheck: 'false',
      autocapitalize: 'off',
      autocomplete: 'off',
      id: 'prompt-input',
    });

    const error = el('div', { class: 'warn', hidden: true }, iconEl('alert', 14), el('span'));

    const submit = () => {
      const text = input.value.trim();
      const problem = validate ? validate(text) : text === '' ? 'A name is required.' : null;
      if (problem) {
        error.hidden = false;
        error.lastElementChild.textContent = problem;
        input.focus();
        return;
      }
      close(text);
    };

    input.addEventListener('input', () => {
      error.hidden = true;
    });

    return {
      title,
      icon: iconName,
      narrow: true,
      onSubmit: submit,
      body: [
        el('div', { class: 'field' }, el('label', { for: 'prompt-input', text: label }), input),
        error,
        hint ? el('p', { class: 'hint', text: hint }) : null,
      ],
      footer: [
        el('div', { class: 'spacer' }),
        el('button', { class: 'btn', type: 'button', text: 'Cancel', onclick: () => close(null) }),
        el('button', { class: 'btn btn--primary', type: 'submit', text: confirmLabel, onclick: submit }),
      ],
      focus: '#prompt-input',
      onOpen: () => {
        input.focus();
        // Selecting only the stem keeps the extension intact on a rename.
        if (selectExtension === false) {
          const dot = value.lastIndexOf('.');
          if (dot > 0) input.setSelectionRange(0, dot);
          else input.select();
        } else {
          input.select();
        }
      },
    };
  });
}

/* ========================================================================
   Context menu
   ======================================================================== */

let activeMenu = null;

export function closeMenu() {
  if (!activeMenu) return;
  activeMenu.remove();
  activeMenu = null;
  document.removeEventListener('mousedown', onOutside, true);
  document.removeEventListener('keydown', onMenuKey, true);
  window.removeEventListener('resize', closeMenu);
  window.removeEventListener('blur', closeMenu);
}

function onOutside(e) {
  if (activeMenu && !activeMenu.contains(e.target)) closeMenu();
}

function onMenuKey(e) {
  if (!activeMenu) return;
  const items = Array.from(activeMenu.querySelectorAll('.menu__item:not(:disabled)'));
  const current = items.findIndex((i) => i.dataset.active === 'true');

  const move = (next) => {
    items.forEach((i) => { i.dataset.active = 'false'; });
    const target = items[(next + items.length) % items.length];
    if (target) {
      target.dataset.active = 'true';
      target.scrollIntoView({ block: 'nearest' });
    }
  };

  if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeMenu(); }
  else if (e.key === 'ArrowDown') { e.preventDefault(); move(current + 1); }
  else if (e.key === 'ArrowUp') { e.preventDefault(); move(current - 1); }
  else if (e.key === 'Home') { e.preventDefault(); move(0); }
  else if (e.key === 'End') { e.preventDefault(); move(items.length - 1); }
  else if (e.key === 'Enter' || e.key === ' ') {
    e.preventDefault();
    items[current]?.click();
  }
}

/**
 * items: [{label, icon, key, run, disabled, danger} | '-' | {label, header:true}]
 */
export function contextMenu(x, y, items) {
  closeMenu();

  const menu = el('div', { class: 'menu', role: 'menu' });

  for (const item of items) {
    if (!item) continue;
    if (item === '-') {
      menu.append(el('div', { class: 'menu__sep', role: 'separator' }));
      continue;
    }
    if (item.header) {
      menu.append(el('div', { class: 'menu__label', text: item.label }));
      continue;
    }

    menu.append(
      el(
        'button',
        {
          class: `menu__item${item.danger ? ' menu__item--danger' : ''}`,
          type: 'button',
          role: 'menuitem',
          disabled: item.disabled || false,
          'data-active': 'false',
          onclick: () => {
            closeMenu();
            item.run?.();
          },
          onmouseenter: (e) => {
            menu.querySelectorAll('.menu__item').forEach((i) => { i.dataset.active = 'false'; });
            e.currentTarget.dataset.active = 'true';
          },
        },
        item.icon ? iconEl(item.icon, 14) : el('span', { style: 'width:14px' }),
        el('span', { text: item.label }),
        item.key ? el('span', { class: 'menu__key', text: item.key }) : null,
      ),
    );
  }

  // Off-screen placement, measured then corrected in one frame.
  menu.style.visibility = 'hidden';
  menu.style.left = '0px';
  menu.style.top = '0px';
  document.body.append(menu);

  const rect = menu.getBoundingClientRect();
  const pad = 8;
  const flipX = x + rect.width + pad > window.innerWidth;
  const flipY = y + rect.height + pad > window.innerHeight;

  const left = flipX ? Math.max(pad, x - rect.width) : x;
  const top = flipY ? Math.max(pad, Math.min(y - rect.height, window.innerHeight - rect.height - pad)) : y;

  menu.style.left = `${left}px`;
  menu.style.top = `${top}px`;
  menu.style.setProperty('--origin', `${flipY ? 'bottom' : 'top'} ${flipX ? 'right' : 'left'}`);
  menu.style.visibility = '';

  activeMenu = menu;
  setTimeout(() => {
    document.addEventListener('mousedown', onOutside, true);
    document.addEventListener('keydown', onMenuKey, true);
    window.addEventListener('resize', closeMenu);
    window.addEventListener('blur', closeMenu);
  }, 0);

  return menu;
}
