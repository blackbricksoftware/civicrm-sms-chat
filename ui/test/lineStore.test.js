import { test } from 'node:test';
import assert from 'node:assert/strict';
import { LINE_STORE_KEY, LINE_STORE_MAX, rememberLine, rememberedLine, removeLegacyKeys } from '../src/lib/lineStore.js';

function fakeStorage(initial = {}) {
  const data = new Map(Object.entries(initial));
  return {
    get length() { return data.size; },
    key: (i) => Array.from(data.keys())[i] ?? null,
    getItem: (k) => (data.has(k) ? data.get(k) : null),
    setItem: (k, v) => { data.set(k, String(v)); },
    removeItem: (k) => { data.delete(k); },
    data,
  };
}

test('nothing remembered until the user picks a line', () => {
  const s = fakeStorage();
  assert.equal(rememberedLine(s, 12, [1, 2]), null);
  rememberLine(s, 12, 2, 1000);
  assert.equal(rememberedLine(s, 12, [1, 2]), 2);
  assert.equal(rememberedLine(s, 13, [1, 2]), null);
});

test('a remembered line that is no longer a line is ignored', () => {
  const s = fakeStorage();
  rememberLine(s, 12, 5);
  assert.equal(rememberedLine(s, 12, [1, 2]), null);
});

test('the store keeps the most recently used entries', () => {
  const s = fakeStorage();
  for (let i = 1; i <= LINE_STORE_MAX + 5; i++) rememberLine(s, i, 1, i);
  const map = JSON.parse(s.getItem(LINE_STORE_KEY));
  assert.equal(Object.keys(map).length, LINE_STORE_MAX);
  assert.equal(map['1'], undefined);
  assert.equal(map[String(LINE_STORE_MAX + 5)].id, 1);
});

test('unreadable or missing storage is treated as empty', () => {
  const s = fakeStorage({ [LINE_STORE_KEY]: '{broken' });
  assert.equal(rememberedLine(s, 1, [1]), null);
  rememberLine(s, 1, 1, 5);
  assert.equal(rememberedLine(s, 1, [1]), 1);
  assert.equal(rememberedLine(null, 1, [1]), null);
  assert.doesNotThrow(() => rememberLine(null, 1, 1));
  const full = { ...fakeStorage(), setItem: () => { throw new Error('quota'); } };
  assert.doesNotThrow(() => rememberLine(full, 1, 1));
});

test('removeLegacyKeys drops the per-contact keys of earlier releases only', () => {
  const s = fakeStorage({ 'smschat.line.12': '3', 'smschat.line.99': '1', 'smschat.lines.v2': '{}', other: 'x' });
  removeLegacyKeys(s);
  assert.deepEqual(Array.from(s.data.keys()).sort(), ['other', 'smschat.lines.v2']);
});
