import { test } from 'node:test';
import assert from 'node:assert/strict';
import { PALETTE, UNKNOWN, contrastRatio, lineColors } from '../src/lib/colors.js';

test('every line color keeps white text at WCAG AA (4.5:1)', () => {
  for (const c of [...PALETTE, UNKNOWN]) {
    assert.ok(contrastRatio(c, '#ffffff') >= 4.5, `${c}: ${contrastRatio(c, '#ffffff').toFixed(2)}`);
  }
  assert.equal(new Set(PALETTE).size, PALETTE.length);
  assert.ok(!PALETTE.includes(UNKNOWN));
});

test('contrastRatio matches known values', () => {
  assert.equal(contrastRatio('#000000', '#ffffff').toFixed(1), '21.0');
  assert.equal(contrastRatio('#ffffff', '#ffffff').toFixed(1), '1.0');
});

test('colors follow the provider id, not title, order or default', () => {
  const a = lineColors([{ id: 3, title: 'B', isDefault: true }, { id: 1, title: 'A' }]);
  const b = lineColors([{ id: 1, title: 'Renamed', isDefault: true }, { id: 3, title: 'Other' }]);
  assert.equal(a.get(1), b.get(1));
  assert.equal(a.get(3), b.get(3));
  assert.equal(a.get(1), PALETTE[1]);
  assert.equal(a.get(3), PALETTE[3]);
});

test('lines whose ids share a slot still get different colors', () => {
  const n = PALETTE.length;
  const map = lineColors([{ id: 1 }, { id: 1 + n }, { id: 2 }]);
  assert.equal(map.get(1), PALETTE[1]);
  assert.notEqual(map.get(1 + n), map.get(1));
  assert.notEqual(map.get(1 + n), map.get(2));
});

test('adding a line with a higher id does not re-color existing lines', () => {
  const before = lineColors([{ id: 4 }, { id: 9 }]);
  const after = lineColors([{ id: 4 }, { id: 9 }, { id: 12 }]);
  assert.equal(after.get(4), before.get(4));
  assert.equal(after.get(9), before.get(9));
});
