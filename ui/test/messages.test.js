import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  compareRows, isRealId, matchSentRow, maxModified, maxRealId, mergeRows, moveToEnd, newClientRef, normalizeRow,
  oldestRealRow, prependOlder, reconcileSent, sendFailure,
} from '../src/lib/messages.js';

const row = (id, at, extra = {}) => ({ id, at, direction: 'in', body: `m${id}`, modified: at, ...extra });
const ids = (list) => list.map((m) => m.id);

test('normalizeRow turns numeric string ids into numbers', () => {
  const r = normalizeRow({ id: '42', lineId: '3', senderContactId: '7', at: '2026-01-01 10:00:00' });
  assert.equal(r.id, 42);
  assert.equal(r.lineId, 3);
  assert.equal(r.senderContactId, 7);
  assert.equal(normalizeRow({ id: 5, lineId: null }).lineId, null);
});

test('compareRows orders by time, then numeric id', () => {
  const a = row(999, '2026-01-01 10:00:00');
  const b = row(1000, '2026-01-01 10:00:00');
  assert.ok(compareRows(a, b) < 0, '999 sorts before 1000 at the same time');
  assert.ok(compareRows(row(5, '2026-01-01 09:00:00'), row(1, '2026-01-01 10:00:00')) < 0);
});

test('compareRows puts optimistic rows after stored rows at the same time, in send order', () => {
  const stored = row(10, '2026-01-01 10:00:00');
  const t1 = { id: 'tmp-1', seq: 1, at: '2026-01-01 10:00:00' };
  const t2 = { id: 'tmp-2', seq: 2, at: '2026-01-01 10:00:00' };
  assert.ok(compareRows(stored, t1) < 0);
  assert.ok(compareRows(t1, t2) < 0);
  assert.equal(isRealId('tmp-1'), false);
});

test('mergeRows inserts new rows in order and replaces held rows in place', () => {
  const list = [row(1, '2026-01-01 10:00:00'), row(3, '2026-01-01 10:02:00')];
  const { list: out, added, changed } = mergeRows(list, [
    row(2, '2026-01-01 10:01:00'),
    { ...row(3, '2026-01-01 10:02:00'), undelivered: true, error: 'Carrier rejected' },
    row(4, '2026-01-01 10:03:00'),
  ]);
  assert.deepEqual(ids(out), [1, 2, 3, 4]);
  assert.deepEqual(ids(added), [2, 4]);
  assert.equal(out[2].undelivered, true);
  assert.equal(changed, true);
});

test('mergeRows returns the same list when nothing changed', () => {
  const list = [row(1, '2026-01-01 10:00:00')];
  const res = mergeRows(list, [row(1, '2026-01-01 10:00:00')]);
  assert.equal(res.list, list);
  assert.equal(res.changed, false);
});

test('mergeRows does not re-sort existing rows', () => {
  // A replaced optimistic bubble can sit slightly out of time order.
  const list = [row(5, '2026-01-01 10:00:07'), row(4, '2026-01-01 10:00:06')];
  const { list: out } = mergeRows(list, [row(6, '2026-01-01 10:00:08')]);
  assert.deepEqual(ids(out), [5, 4, 6]);
});

test('mergeRows inserts a late-committed row with a lower id at its place', () => {
  const list = [row(990, '2026-01-01 10:00:00'), row(1001, '2026-01-01 10:00:05', { direction: 'out' })];
  const { list: out } = mergeRows(list, [row(1000, '2026-01-01 10:00:04')]);
  assert.deepEqual(ids(out), [990, 1000, 1001]);
});

test('mergeRows leaves out rows older than the held window while history remains', () => {
  const list = [row(50, '2026-01-02 10:00:00'), row(51, '2026-01-02 11:00:00')];
  const old = row(60, '2025-06-01 10:00:00'); // backdated import with a new id
  const fresh = row(61, '2026-01-02 12:00:00');
  const withHistory = mergeRows(list, [old, fresh], { hasMore: true });
  assert.deepEqual(ids(withHistory.list), [50, 51, 61]);
  const complete = mergeRows(list, [old, fresh], { hasMore: false });
  assert.deepEqual(ids(complete.list), [60, 50, 51, 61]);
});

test('mergeRows keeps optimistic rows after polled rows from before them', () => {
  const tmp = { id: 'tmp-1', seq: 1, at: '2026-01-01 10:00:10', state: 'pending' };
  const list = [row(1, '2026-01-01 10:00:00'), tmp];
  const { list: out } = mergeRows(list, [row(2, '2026-01-01 10:00:05')]);
  assert.deepEqual(ids(out), [1, 2, 'tmp-1']);
});

test('prependOlder skips rows already held', () => {
  const list = [row(10, '2026-01-02 10:00:00')];
  const out = prependOlder(list, [row(8, '2026-01-01 10:00:00'), row(10, '2026-01-02 10:00:00')]);
  assert.deepEqual(ids(out), [8, 10]);
  assert.equal(prependOlder(list, []), list);
});

test('oldestRealRow ignores optimistic rows', () => {
  const list = [{ id: 'tmp-1', seq: 1, at: '2025-01-01 00:00:00' }, row(9, '2026-01-01 10:00:00'), row(3, '2026-01-01 09:00:00')];
  assert.equal(oldestRealRow(list).id, 3);
  assert.equal(oldestRealRow([]), null);
});

test('maxRealId and maxModified', () => {
  const list = [row(3, '2026-01-01 10:00:00'), { id: 'tmp-1', at: 'x' }, row(7, '2026-01-01 09:00:00', { modified: null })];
  assert.equal(maxRealId(list), 7);
  assert.equal(maxModified(list), '2026-01-01 10:00:00');
  assert.equal(maxModified([{ id: 1, modified: null }]), null);
});

test('reconcileSent replaces the optimistic row in place and drops a polled copy', () => {
  const tmp = { id: 'tmp-1', seq: 1, at: '2026-01-01 10:00:05', state: 'pending' };
  const polled = row(1001, '2026-01-01 10:00:06', { direction: 'out', lineId: null });
  const list = [row(990, '2026-01-01 10:00:00'), tmp, row(1000, '2026-01-01 10:00:06'), polled];
  const dto = row(1001, '2026-01-01 10:00:06', { direction: 'out', lineId: 2 });
  const out = reconcileSent(list, 'tmp-1', dto);
  assert.deepEqual(ids(out), [990, 1001, 1000]);
  assert.equal(out[1].lineId, 2, 'the server copy wins over the polled one');
});

test('reconcileSent without the optimistic row only refreshes an existing copy', () => {
  const list = [row(5, '2026-01-01 10:00:00')];
  assert.deepEqual(reconcileSent(list, 'tmp-9', row(6, '2026-01-01 10:01:00')), list);
  const out = reconcileSent(list, 'tmp-9', { ...row(5, '2026-01-01 10:00:00'), body: 'new' });
  assert.equal(out[0].body, 'new');
});

test('a failed message sent again moves after messages that came in since, and is stored there', () => {
  const failed = { id: 'tmp-1', seq: 1, at: '2026-01-01 10:00:00', direction: 'out', body: 'first attempt', state: 'failed' };
  let list = [row(1, '2026-01-01 09:00:00'), failed];
  list = mergeRows(list, [row(2, '2026-01-01 10:10:00')]).list;
  assert.deepEqual(ids(list), [1, 'tmp-1', 2]);
  // Retry: the server stored nothing, so this is a new message, sent now.
  list = moveToEnd(list, 'tmp-1', { at: '2026-01-01 10:20:00', seq: 2 });
  assert.deepEqual(ids(list), [1, 2, 'tmp-1']);
  assert.equal(list[2].at, '2026-01-01 10:20:00');
  assert.equal(list[2].body, 'first attempt');
  list = reconcileSent(list, 'tmp-1', row(3, '2026-01-01 10:20:01', { direction: 'out', body: 'first attempt' }));
  assert.deepEqual(ids(list), [1, 2, 3]);
});

test('moveToEnd leaves the list alone when the message is not in it', () => {
  const list = [row(1, '2026-01-01 09:00:00')];
  assert.equal(moveToEnd(list, 'tmp-9', { at: 'x' }), list);
});

test('reconcileSent moves the stored row past rows dated before it', () => {
  // A retry left in place that the server stored as a new message.
  const tmp = { id: 'tmp-1', seq: 1, at: '2026-01-01 10:00:00', state: 'pending' };
  const list = [row(1, '2026-01-01 09:00:00'), tmp, row(2, '2026-01-01 10:10:00'), row(4, '2026-01-01 10:30:00')];
  assert.deepEqual(ids(reconcileSent(list, 'tmp-1', row(3, '2026-01-01 10:20:00', { direction: 'out' }))), [1, 2, 3, 4]);
  // The same retry returning the message stored the first time keeps its place.
  assert.deepEqual(ids(reconcileSent(list, 'tmp-1', row(5, '2026-01-01 10:00:01', { direction: 'out' }))), [1, 5, 2, 4]);
});

test('matchSentRow finds an added outbound row from the same sender with the same text', () => {
  const tmp = { id: 'tmp-1', body: 'See you  at 5\n', senderContactId: 7, at: '2026-01-01 10:00:00' };
  const rows = [
    row(11, '2026-01-01 10:00:00', { direction: 'in', body: 'See you at 5' }),
    row(12, '2026-01-01 10:00:01', { direction: 'out', body: 'See you at 5', senderContactId: 7 }),
    row(13, '2026-01-01 10:00:02', { direction: 'out', body: 'See you at 5', senderContactId: 7 }),
  ];
  assert.equal(matchSentRow(rows, tmp, new Set()).id, 12);
  assert.equal(matchSentRow(rows, tmp, new Set([12])).id, 13);
  assert.equal(matchSentRow(rows, tmp, new Set([12, 13])), null);
  assert.equal(matchSentRow(rows, { ...tmp, id: 'tmp-2', body: 'other' }, new Set()), null);
});

test('matchSentRow ignores another sender\'s row with the same text', () => {
  const tmp = { id: 'tmp-1', body: 'Ok', senderContactId: 7, at: '2026-01-01 10:00:00' };
  const other = row(20, '2026-01-01 10:00:03', { direction: 'out', body: 'Ok', senderContactId: 8 });
  assert.equal(matchSentRow([other], tmp, new Set()), null);
  const unknownSender = row(21, '2026-01-01 10:00:03', { direction: 'out', body: 'Ok', senderContactId: null });
  assert.equal(matchSentRow([unknownSender], tmp, new Set()), null);
});

test('matchSentRow ignores a row dated well before the optimistic message', () => {
  const tmp = { id: 'tmp-1', body: 'Ok', senderContactId: 7, at: '2026-01-01 10:00:00' };
  const old = row(30, '2025-12-01 09:00:00', { direction: 'out', body: 'Ok', senderContactId: 7 });
  assert.equal(matchSentRow([old], tmp, new Set()), null);
  // Within the slack: the server's clock and the estimate of it differ a little.
  const close = row(31, '2026-01-01 09:59:00', { direction: 'out', body: 'Ok', senderContactId: 7 });
  assert.equal(matchSentRow([close], tmp, new Set()).id, 31);
  const outside = row(32, '2026-01-01 09:57:59', { direction: 'out', body: 'Ok', senderContactId: 7 });
  assert.equal(matchSentRow([outside], tmp, new Set()), null);
});

test('a row mergeRows skipped is not among the added rows matchSentRow sees', () => {
  // An old outbound row that was just edited comes back in a poll while
  // older history remains; mergeRows leaves it out, so it settles nothing.
  const tmp = { id: 'tmp-1', seq: 1, body: 'Ok', senderContactId: 7, at: '2026-01-02 12:00:00', state: 'unclear' };
  const list = [row(50, '2026-01-02 10:00:00'), tmp];
  const editedOld = row(10, '2026-01-01 09:00:00', { direction: 'out', body: 'Ok', senderContactId: 7 });
  const skipped = mergeRows(list, [editedOld], { hasMore: true });
  assert.deepEqual(skipped.added, []);
  assert.equal(matchSentRow(skipped.added, tmp, new Set()), null);
  // The stored copy of the optimistic message is added and matched.
  const fresh = row(60, '2026-01-02 12:00:01', { direction: 'out', body: 'Ok', senderContactId: 7 });
  const res = mergeRows(list, [fresh], { hasMore: true });
  assert.equal(matchSentRow(res.added, tmp, new Set()).id, 60);
});

test('sendFailure maps an error to the optimistic message state', () => {
  assert.deepEqual(sendFailure({ kind: 'error', message: 'Refused' }), { state: 'failed', note: 'Refused', stop: false, check: false });
  assert.deepEqual(sendFailure({ kind: 'auth', message: 'Session ended' }), { state: 'failed', note: 'Session ended', stop: true, check: false });
  assert.deepEqual(sendFailure({ kind: 'unclear', message: 'No answer' }), { state: 'unclear', note: 'No answer', stop: false, check: true });
  assert.deepEqual(sendFailure({ kind: 'in_progress', message: 'Busy' }), { state: 'unclear', note: 'Busy', stop: false, check: true });
});

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

test('newClientRef uses crypto.randomUUID when available', () => {
  assert.equal(newClientRef({ randomUUID: () => 'fixed' }), 'fixed');
  assert.match(newClientRef(), UUID);
});

test('newClientRef builds a v4 UUID without randomUUID (insecure context)', () => {
  const ref = newClientRef({ getRandomValues: (b) => b.fill(0xff) });
  assert.match(ref, UUID);
  assert.match(newClientRef({ randomUUID: () => { throw new Error('insecure'); }, getRandomValues: (b) => b.fill(1) }), UUID);
  assert.match(newClientRef(null), UUID);
  assert.ok(ref.length <= 64);
});
