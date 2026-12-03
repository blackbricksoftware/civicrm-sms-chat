import { maxModified, maxRealId } from './messages.js';

export const POLL_MS = 5000;
export const POLL_MAX_MS = 120000;

// Delay before the next poll after `failures` consecutive failed polls:
// 5 s normally, doubling per failure up to 2 minutes.
export function backoffDelay(failures, base = POLL_MS, max = POLL_MAX_MS) {
  const n = Math.max(0, Math.trunc(failures) || 0);
  return Math.min(max, base * 2 ** Math.min(n, 30));
}

// The poll cursor is the highest id among rows the server returned for the
// current view (first page, polls, filter reload). It is advanced only from
// those rows, never from a send result: a reply stored just before a sent
// message has a lower id and must still be fetched.
export function advanceCursor(cursor, returnedRows) {
  return Math.max(cursor, maxRealId(returnedRows));
}

// Parameters for the next poll: rows newer than the cursor, plus rows already
// held that changed since the latest 'modified' among them (delivery status,
// late commits).
export function pollParams(cursor, heldRows) {
  return { sinceId: cursor, changedSince: maxModified(heldRows) };
}
