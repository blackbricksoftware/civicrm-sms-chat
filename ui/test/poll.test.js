import { test } from 'node:test';
import assert from 'node:assert/strict';
import { advanceCursor, backoffDelay, pollParams, POLL_MS, POLL_MAX_MS } from '../src/lib/poll.js';
import { mergeRows, reconcileSent } from '../src/lib/messages.js';

test('backoffDelay doubles from 5 s and stops at 2 minutes', () => {
  assert.equal(backoffDelay(0), POLL_MS);
  assert.equal(backoffDelay(1), 10000);
  assert.equal(backoffDelay(2), 20000);
  assert.equal(backoffDelay(4), 80000);
  assert.equal(backoffDelay(5), POLL_MAX_MS);
  assert.equal(backoffDelay(500), POLL_MAX_MS);
  assert.equal(backoffDelay(-3), POLL_MS);
});

test('a send result never moves the poll cursor', () => {
  // First page holds 990; a reply (1000) is stored, then a send creates 1001.
  const first = [{ id: 990, at: '2026-01-01 10:00:00', direction: 'in', modified: '2026-01-01 10:00:00' }];
  let cursor = advanceCursor(0, first);
  const tmp = { id: 'tmp-1', seq: 1, at: '2026-01-01 10:00:05', direction: 'out', state: 'pending' };
  let held = reconcileSent([...first, tmp], 'tmp-1', {
    id: 1001, at: '2026-01-01 10:00:05', direction: 'out', modified: '2026-01-01 10:00:06',
  });
  const params = pollParams(cursor, held);
  assert.equal(params.sinceId, 990, 'the poll still asks for everything after 990');
  assert.equal(params.changedSince, '2026-01-01 10:00:06');

  // The poll returns the reply and the sent message.
  const returned = [
    { id: 1000, at: '2026-01-01 10:00:04', direction: 'in', modified: '2026-01-01 10:00:04' },
    { id: 1001, at: '2026-01-01 10:00:05', direction: 'out', modified: '2026-01-01 10:00:06' },
  ];
  held = mergeRows(held, returned).list;
  cursor = advanceCursor(cursor, returned);
  assert.deepEqual(held.map((m) => m.id), [990, 1000, 1001]);
  assert.equal(cursor, 1001);
});

test('advanceCursor never goes backwards', () => {
  assert.equal(advanceCursor(50, [{ id: 10 }, { id: 'tmp-1' }]), 50);
  assert.equal(advanceCursor(50, []), 50);
  assert.equal(advanceCursor(0, [{ id: 7 }, { id: 3 }]), 7);
});

test('pollParams without modified times sends no changedSince', () => {
  assert.deepEqual(pollParams(0, []), { sinceId: 0, changedSince: null });
});
