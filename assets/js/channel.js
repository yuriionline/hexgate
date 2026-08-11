/**
 * One call site for both kinds of channel.
 *
 * A pane may be talking to the PHP endpoint or to the operator's own machine.
 * Everything above this module — panes, the editor, the transfer dock — asks
 * here and does not branch on which it is.
 */

import { api } from './module.php?m=api.js&v=__HEXGATE_V__';
import { LOCAL_CHANNEL } from './module.php?m=local.js&v=__HEXGATE_V__';

/** Channels living in this browser, by id. Only ever one today. */
const locals = new Map();

export function registerLocal(channel) {
  locals.set(LOCAL_CHANNEL, channel);
  return LOCAL_CHANNEL;
}

export function unregisterLocal() {
  locals.delete(LOCAL_CHANNEL);
}

export function isLocal(channelId) {
  return locals.has(channelId);
}

export function localChannel(channelId = LOCAL_CHANNEL) {
  return locals.get(channelId) || null;
}

/* Each of these mirrors the `api` method of the same name. */

export function list(channel, path) {
  const local = locals.get(channel);
  if (!local) return api.list(channel, path);
  return local.list(path).then((listing) => ({ listing }));
}

export function usage(channel, path) {
  const local = locals.get(channel);
  // The browser cannot report the size of a disk it was handed one folder of.
  if (local) return Promise.resolve({ usage: null });
  return api.usage(channel, path);
}

export function read(channel, path) {
  const local = locals.get(channel);
  if (!local) return api.read(channel, path);
  // The server's `read` resolves to the file object itself, not a wrapper.
  return local.read(path);
}

export function save(channel, path, content, eol) {
  const local = locals.get(channel);
  if (!local) return api.save(channel, path, content, eol);
  return local.save(path, content);
}

export function mkdir(channel, path, name) {
  const local = locals.get(channel);
  if (!local) return api.mkdir(channel, path, name);
  return local.mkdir(path, name);
}

export function touch(channel, path, name) {
  const local = locals.get(channel);
  if (!local) return api.touch(channel, path, name);
  return local.touch(path, name);
}

export function rename(channel, path, name) {
  const local = locals.get(channel);
  if (!local) return api.rename(channel, path, name);
  return local.rename(path, name);
}

export function remove(channel, items) {
  const local = locals.get(channel);
  if (!local) return api.remove(channel, items);
  return local.remove(items);
}

export function exists(channel, path, names) {
  const local = locals.get(channel);
  if (!local) return api.exists(channel, path, names);
  // Same key the server uses, so conflict handling reads one shape.
  return local.exists(path, names).then((collisions) => ({ collisions }));
}

export function chmod(channel, items, mode, recursive) {
  const local = locals.get(channel);
  if (!local) return api.chmod(channel, items, mode, recursive);
  // Permissions belong to the operating system, not to a picked folder.
  return Promise.reject(
    Object.assign(new Error('Permissions cannot be changed from the browser.'), {
      hint: 'Your operating system owns the permissions on this machine.',
    }),
  );
}
