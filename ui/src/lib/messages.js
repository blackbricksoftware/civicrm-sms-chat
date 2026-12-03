// Thread bookkeeping: ordering, merging server rows into the list, and
// reconciling optimistic (not yet stored) messages. Stored messages have a
// numeric id; optimistic ones have a 'tmp-N' id and a numeric 'seq'.
import { parseAt } from './format.js';

function toId(v) {
  if (typeof v === 'number') return v;
  if (typeof v === 'string' && /^\d+$/.test(v)) return Number(v);
  return v;
}

export function normalizeRow(row) {
  return {
    ...row,
    id: toId(row.id),
    lineId: row.lineId === null || row.lineId === undefined ? null : toId(row.lineId),
    senderContactId: row.senderContactId === null || row.senderContactId === undefined ? null : toId(row.senderContactId),
  };
}

export function isRealId(id) {
  return typeof id === 'number' && Number.isFinite(id);
}

// Thread order: by time, then id (numerically). At the same time, stored
// messages come before optimistic ones, which keep the order they were sent.
export function compareRows(a, b) {
  if (a.at !== b.at) return String(a.at) < String(b.at) ? -1 : 1;
  const ra = isRealId(a.id);
  const rb = isRealId(b.id);
  if (ra && rb) return a.id - b.id;
  if (ra !== rb) return ra ? -1 : 1;
  return (a.seq || 0) - (b.seq || 0);
}

export function maxRealId(rows) {
  return rows.reduce((n, m) => (isRealId(m.id) && m.id > n ? m.id : n), 0);
}

// The latest 'modified' value among rows, or null when none has one.
export function maxModified(rows) {
  let max = null;
  for (const m of rows) {
    if (m.modified && (max === null || m.modified > max)) max = m.modified;
  }
  return max;
}

// The earliest stored message: the cursor for loading older history.
export function oldestRealRow(rows) {
  let oldest = null;
  for (const m of rows) {
    if (isRealId(m.id) && (oldest === null || compareRows(m, oldest) < 0)) oldest = m;
  }
  return oldest;
}

function sameRow(a, b) {
  return JSON.stringify(a) === JSON.stringify(b);
}

// Merges server rows into the list by id: a row already held is replaced in
// place (when it changed), a new row is inserted at its position in thread
// order. Existing rows are never re-sorted. While older history exists
// (hasMore), a new row that sorts before the oldest held message is left
// out: loading older history brings it, and inserting it now would leave a
// gap above the rows in between.
export function mergeRows(list, incoming, { hasMore = false } = {}) {
  const out = list.slice();
  const added = [];
  let changed = false;
  const oldest = hasMore ? oldestRealRow(out) : null;
  for (const row of incoming) {
    const i = out.findIndex((m) => m.id === row.id);
    if (i !== -1) {
      if (!sameRow(out[i], row)) {
        out[i] = row;
        changed = true;
      }
      continue;
    }
    if (oldest && compareRows(row, oldest) < 0) continue;
    let at = out.length;
    while (at > 0 && compareRows(out[at - 1], row) > 0) at--;
    out.splice(at, 0, row);
    added.push(row);
    changed = true;
  }
  return { list: changed ? out : list, added, changed };
}

// Prepends a page of older history, skipping rows already held.
export function prependOlder(list, older) {
  const known = new Set(list.map((m) => m.id));
  const fresh = older.filter((m) => !known.has(m.id));
  return fresh.length ? [...fresh, ...list] : list;
}

// Moves a message to the end of the list, with `patch` applied.
export function moveToEnd(list, id, patch = {}) {
  const m = list.find((x) => x.id === id);
  if (!m) return list;
  return [...list.filter((x) => x.id !== id), { ...m, ...patch }];
}

// Puts the stored row where the optimistic message was, dropping any other
// copy of that row (a poll may have brought it first). The row moves down
// past any rows after that place that are dated earlier than it: a message
// stored on a retry is dated when it was sent again. Rows from the same
// second keep their places. When the optimistic message is no longer in the
// list, only an existing copy of the row is refreshed.
export function reconcileSent(list, tmpId, row) {
  if (!list.some((m) => m.id === tmpId)) {
    return list.map((m) => (m.id === row.id ? row : m));
  }
  const out = list.filter((m) => m.id !== row.id);
  let i = out.findIndex((m) => m.id === tmpId);
  out.splice(i, 1);
  while (i < out.length && String(out[i].at) < String(row.at)) i++;
  out.splice(i, 0, row);
  return out;
}

function normalizeBody(s) {
  return String(s ?? '').replace(/\s+/g, ' ').trim();
}

// How far before an optimistic message's own time (server clock) its stored
// row may be dated and still settle it.
export const MATCH_SLACK_SECONDS = 120;

// For an optimistic message whose send outcome is unknown: the first row
// among `added` (rows a poll has just put into the thread) that can be its
// stored copy, or null. That is an outbound row from the same sender with the
// same text, dated no earlier than the optimistic message minus the slack,
// and not already used to settle another message (`excludeIds`).
export function matchSentRow(added, tmp, excludeIds, slackSeconds = MATCH_SLACK_SECONDS) {
  const body = normalizeBody(tmp.body);
  const earliest = parseAt(tmp.at).getTime() - slackSeconds * 1000;
  return added.find((r) => r.direction === 'out'
    && isRealId(r.id)
    && !excludeIds.has(r.id)
    && r.senderContactId === tmp.senderContactId
    && parseAt(r.at).getTime() >= earliest
    && normalizeBody(r.body) === body) || null;
}

// What a failed send attempt means for its optimistic message, from the
// error as describeError() sorts it: a clear refusal is 'failed' with the
// reason; anything else (still in progress, or no usable answer) is
// 'unclear', and the thread is checked once for the stored row before Retry
// is offered. `stop` is set when the session or access is gone.
export function sendFailure(err) {
  if (err.kind === 'auth') return { state: 'failed', note: err.message, stop: true, check: false };
  if (err.kind === 'error') return { state: 'failed', note: err.message, stop: false, check: false };
  return { state: 'unclear', note: err.message, stop: false, check: true };
}

// One idempotency key per optimistic message (reused on Retry).
// crypto.randomUUID needs a secure context; getRandomValues does not.
export function newClientRef(cryptoObj = globalThis.crypto) {
  if (cryptoObj && typeof cryptoObj.randomUUID === 'function') {
    try {
      return cryptoObj.randomUUID();
    }
    catch (e) {
      // Not available here; build one below.
    }
  }
  const b = new Uint8Array(16);
  if (cryptoObj && typeof cryptoObj.getRandomValues === 'function') {
    cryptoObj.getRandomValues(b);
  }
  else {
    for (let i = 0; i < 16; i++) b[i] = Math.floor(Math.random() * 256);
  }
  b[6] = (b[6] & 0x0f) | 0x40;
  b[8] = (b[8] & 0x3f) | 0x80;
  const h = Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}
