import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chipLines, normalizeContext, pickLine } from '../src/lib/context.js';

test('normalizeContext fills in everything the UI reads', () => {
  const c = normalizeContext({ lines: [{ id: '2', title: 'Support line' }], lockdown: { active: true, allowed: ['+1500555'] } });
  assert.equal(c.lines[0].id, 2);
  assert.deepEqual(c.lines[0].numbers, []);
  assert.deepEqual(c.blockers, []);
  assert.deepEqual(c.sharedWith, { count: 0, visible: [] });
  assert.equal(c.lockdown.allowedCount, 1);
  assert.equal(c.maxChars, 460);
  assert.equal(c.canFilter, true);
  assert.equal(c.recipient, null);
  assert.equal(normalizeContext({ canFilter: false }).canFilter, false);
  assert.equal(normalizeContext({ lockdown: { allowed: [], allowedCount: 3 } }).lockdown.allowedCount, 3);
  assert.equal(c.viewer.contactId, null);
  assert.deepEqual(normalizeContext({ viewer: { contactId: '7', displayName: 'A' } }).viewer, { contactId: 7, displayName: 'A' });
});

test('chips only for lines with numbers, and none when filtering is unavailable', () => {
  const lines = [
    { id: 1, title: 'Main line', numbers: ['+15005550006'] },
    { id: 2, title: 'Service', numbers: [] },
  ];
  assert.deepEqual(chipLines({ canFilter: true, lines }).map((l) => l.id), [1]);
  assert.deepEqual(chipLines({ canFilter: false, lines }), []);
});

test('pickLine prefers a remembered line, then the default, then the first', () => {
  const ctx = { lines: [{ id: 1 }, { id: 2, isDefault: true }, { id: 3 }] };
  assert.equal(pickLine(ctx, 3), 3);
  assert.equal(pickLine(ctx, 9), 2);
  assert.equal(pickLine(ctx, null), 2);
  assert.equal(pickLine({ lines: [{ id: 4 }, { id: 5 }] }, null), 4);
  assert.equal(pickLine({ lines: [] }, null), null);
});
