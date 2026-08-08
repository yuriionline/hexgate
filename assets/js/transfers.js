/**
 * The transfer dock: uploads from this browser, and server-side copies between
 * two channels.
 *
 * Two kinds of job land here and they are genuinely different:
 *   - `upload` runs in the browser, so XHR reports real byte progress.
 *   - `transfer` runs on the server, so a poller reads counters the worker
 *     writes to a temp file.
 * Both render as the same row, because the operator does not care which.
 */

import { $, el, bytes, rate, duration, uid, P } from './util.js';
import { icon, iconEl } from './icons.js';
import { api, upload as postUpload } from './api.js';
import { toast, toastError, status } from './ui.js';

export class Transfers {
  constructor(app) {
    this.app = app;
    this.jobs = new Map();
    this.dock = $('#dock');
    this.list = $('#dock-list');
    this.count = $('#dock-count');

    $('[data-act="toggle-dock"]')?.addEventListener('click', (e) => {
      const collapsed = this.dock.dataset.collapsed === 'true';
      this.dock.dataset.collapsed = collapsed ? 'false' : 'true';
      e.currentTarget.setAttribute('aria-expanded', collapsed ? 'true' : 'false');
      e.currentTarget.style.transform = collapsed ? '' : 'rotate(180deg)';
    });

    $('[data-act="clear-jobs"]')?.addEventListener('click', () => this.clearFinished());
  }

  get running() {
    return Array.from(this.jobs.values()).filter((j) => j.state === 'running').length;
  }

  /* ------------------------------------------------------------- job rows */

  add(job) {
    const id = uid();
    const record = {
      id,
      state: 'running',
      label: job.label,
      detail: job.detail || '',
      done: 0,
      total: job.total || 0,
      started: performance.now(),
      controller: job.controller || null,
      token: job.token || null,
      ...job,
    };

    this.jobs.set(id, record);
    this.dock.hidden = false;
    this.list.prepend(this.renderJob(record));
    this.syncCount();

    return id;
  }

  renderJob(job) {
    const node = el(
      'div',
      { class: 'job', 'data-state': job.state, 'data-job': job.id },
      iconEl(job.kind === 'upload' ? 'upload' : 'transfer', 15, 'job__icon'),
      el(
        'div',
        { class: 'job__body' },
        el('div', { class: 'job__name', text: job.label, title: job.label }),
        el('div', { class: 'job__meta', text: job.detail }),
        el('div', { class: 'job__bar' }, el('div', { class: 'job__fill', style: 'width:0%' })),
      ),
      el('div', { class: 'job__pct', text: '0%' }),
      el('button', {
        class: 'icon-btn',
        type: 'button',
        'aria-label': 'Cancel this transfer',
        title: 'Cancel',
        html: icon('x', 14),
        onclick: () => this.cancel(job.id),
      }),
    );

    job.node = node;
    return node;
  }

  update(id, patch) {
    const job = this.jobs.get(id);
    if (!job || !job.node) return;
    Object.assign(job, patch);

    const { node } = job;
    node.dataset.state = job.state;

    if (patch.label !== undefined) node.querySelector('.job__name').textContent = job.label;
    if (patch.detail !== undefined) node.querySelector('.job__meta').textContent = job.detail;

    const fill = node.querySelector('.job__fill');
    const pct = node.querySelector('.job__pct');

    if (job.total > 0) {
      const ratio = Math.min(1, job.done / job.total);
      fill.style.setProperty('--fill', ratio.toFixed(4));
      fill.removeAttribute('data-indeterminate');
      pct.textContent = `${Math.round(ratio * 100)}%`;
    } else if (job.state === 'running') {
      fill.dataset.indeterminate = 'true';
      pct.textContent = '';
    }

    if (job.state !== 'running') {
      fill.removeAttribute('data-indeterminate');
      fill.style.setProperty('--fill', '1');
      pct.textContent = { done: 'Done', failed: 'Failed', cancelled: 'Stopped' }[job.state] || '';
      const cancelBtn = node.querySelector('.icon-btn');
      cancelBtn.innerHTML = icon('x', 14);
      cancelBtn.setAttribute('aria-label', 'Remove from list');
      cancelBtn.title = 'Remove from list';
      cancelBtn.onclick = () => this.remove(job.id);
    }

    this.syncCount();
  }

  finish(id, state, detail) {
    const job = this.jobs.get(id);
    if (!job) return;
    const seconds = (performance.now() - job.started) / 1000;
    this.update(id, {
      state,
      detail: detail ?? `${job.detail} · ${duration(seconds)}`,
    });
    this.syncCount();
  }

  remove(id) {
    const job = this.jobs.get(id);
    job?.node?.remove();
    this.jobs.delete(id);
    this.syncCount();
    if (this.jobs.size === 0) this.dock.hidden = true;
  }

  clearFinished() {
    for (const [id, job] of this.jobs) {
      if (job.state !== 'running') {
        job.node?.remove();
        this.jobs.delete(id);
      }
    }
    this.syncCount();
    if (this.jobs.size === 0) this.dock.hidden = true;
  }

  syncCount() {
    const running = this.running;
    this.count.textContent = running > 0 ? String(running) : String(this.jobs.size);
    this.count.dataset.idle = running > 0 ? 'false' : 'true';
  }

  async cancel(id) {
    const job = this.jobs.get(id);
    if (!job || job.state !== 'running') {
      this.remove(id);
      return;
    }

    job.controller?.abort();
    if (job.token) {
      try {
        await api.cancel(job.token);
      } catch {
        /* the worker may already be gone; nothing to recover */
      }
    }
    this.finish(id, 'cancelled', 'Cancelled');
  }

  /* -------------------------------------------------------------- uploads */

  /**
   * Upload a list of { file, relativePath } from the browser to a pane.
   */
  async uploadFiles(pane, dir, files, { conflict = 'ask' } = {}) {
    if (files.length === 0) return;

    let resolvedConflict = conflict;

    if (conflict === 'ask') {
      const names = Array.from(
        new Set(files.map((f) => (f.relativePath || f.file.name).split('/')[0])),
      );
      resolvedConflict = await this.app.resolveConflicts(pane, dir, names);
      if (resolvedConflict === null) return;
    }

    const totalBytes = files.reduce((sum, f) => sum + f.file.size, 0);
    const controller = new AbortController();

    const jobId = this.add({
      kind: 'upload',
      label: files.length === 1 ? files[0].file.name : `${files.length} items → ${pane.name}`,
      detail: `0 of ${bytes(totalBytes)}`,
      total: totalBytes,
      controller,
    });

    let sent = 0;
    let failed = 0;
    const failures = [];

    for (const item of files) {
      if (controller.signal.aborted) break;

      const form = new FormData();
      form.append('channel', pane.channel);
      form.append('path', dir);
      form.append('conflict', resolvedConflict);
      form.append('file', item.file, item.file.name);
      if (item.relativePath) form.append('relativePath', item.relativePath);

      const base = sent;

      try {
        await postUpload('upload', form, {
          signal: controller.signal,
          onProgress: (loaded) => {
            const done = base + loaded;
            const elapsed = (performance.now() - this.jobs.get(jobId).started) / 1000;
            this.update(jobId, {
              done,
              detail: `${bytes(done)} of ${bytes(totalBytes)} · ${rate(done / Math.max(elapsed, 0.2))}`,
            });
          },
        });
        sent += item.file.size;
      } catch (err) {
        if (err.cancelled) break;
        failed += 1;
        failures.push(`${item.file.name}: ${err.message}`);
        sent += item.file.size;
      }

      this.update(jobId, { done: sent });
    }

    if (controller.signal.aborted) {
      this.finish(jobId, 'cancelled', 'Cancelled');
    } else if (failed === 0) {
      this.finish(jobId, 'done', `${files.length} uploaded · ${bytes(totalBytes)}`);
      status(`Uploaded ${files.length} item${files.length === 1 ? '' : 's'}.`, 'good');
    } else {
      this.finish(jobId, 'failed', `${failed} of ${files.length} failed`);
      toast(
        `${failed} upload${failed === 1 ? '' : 's'} failed.`,
        failures.slice(0, 3).join(' · '),
        'error',
      );
    }

    pane.reload();
  }

  /* ------------------------------------------------- server-side transfers */

  /**
   * Copy or move items from one pane to another (or within one) entirely on
   * the server.
   */
  async transfer({ from, to, items, targetDir, move = false, conflict = 'ask' }) {
    if (items.length === 0) return;

    let resolvedConflict = conflict;
    if (conflict === 'ask') {
      resolvedConflict = await this.app.resolveConflicts(
        to,
        targetDir,
        items.map((i) => P.basename(i.path)),
      );
      if (resolvedConflict === null) return;
    }

    const token = uid() + uid();
    const controller = new AbortController();
    const verb = move ? 'Moving' : 'Copying';
    const what = items.length === 1 ? P.basename(items[0].path) : `${items.length} items`;
    const label = `${verb} ${what} → ${to.name}`;

    const jobId = this.add({
      kind: 'transfer',
      label,
      detail: 'Measuring…',
      total: 0,
      token,
      controller,
    });

    const poll = setInterval(async () => {
      try {
        const { progress } = await api.progress(token);
        if (!progress) return;

        const job = this.jobs.get(jobId);
        if (!job || job.state !== 'running') return;

        const elapsed = (performance.now() - job.started) / 1000;
        const speed = progress.bytesDone / Math.max(elapsed, 0.3);
        const remaining =
          progress.bytesTotal > progress.bytesDone && speed > 0
            ? duration((progress.bytesTotal - progress.bytesDone) / speed)
            : '';

        this.update(jobId, {
          total: progress.bytesTotal || 0,
          done: progress.bytesDone || 0,
          detail: [
            `${progress.filesDone}/${progress.filesTotal} files`,
            progress.bytesTotal ? `${bytes(progress.bytesDone)} of ${bytes(progress.bytesTotal)}` : '',
            speed > 0 ? rate(speed) : '',
            remaining ? `${remaining} left` : '',
          ]
            .filter(Boolean)
            .join(' · '),
        });
      } catch {
        /* a poll that fails is not worth surfacing; the main call reports */
      }
    }, 700);

    try {
      const result = await api.transfer(
        {
          from: from.channel,
          to: to.channel,
          items: items.map((i) => ({ path: i.path, dir: !!i.dir })),
          path: targetDir,
          move,
          conflict: resolvedConflict,
          token,
        },
        controller.signal,
      );

      clearInterval(poll);

      const skipped = result.skipped || [];
      if (skipped.length > 0) {
        this.finish(jobId, 'failed', `${result.files} done, ${skipped.length} skipped`);
        toast(
          `${skipped.length} item${skipped.length === 1 ? '' : 's'} could not be transferred.`,
          skipped
            .slice(0, 3)
            .map((s) => `${P.basename(s.path)}: ${s.reason}`)
            .join(' · '),
          'warn',
        );
      } else {
        this.finish(jobId, 'done', `${result.files} file${result.files === 1 ? '' : 's'} · ${bytes(result.bytes)}`);
        status(
          `${move ? 'Moved' : 'Copied'} ${result.files} file${result.files === 1 ? '' : 's'} to ${to.name}.`,
          'good',
        );
      }
    } catch (err) {
      clearInterval(poll);
      if (controller.signal.aborted) {
        this.finish(jobId, 'cancelled', 'Cancelled');
      } else {
        this.finish(jobId, 'failed', err.message);
        toastError(err);
      }
    }

    to.reload();
    if (move) from.reload();
  }
}
