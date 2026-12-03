import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  addDays, createClock, dayKey, dayLabel, formatAt, localeTag, msUntilNextDay, parseAt, prettyNumber,
} from '../src/lib/format.js';

test('parseAt and formatAt round-trip the server wall-clock format', () => {
  assert.equal(formatAt(parseAt('2026-03-08 02:30:15')).length, 19);
  assert.equal(formatAt(parseAt('2026-07-04 23:59:59')), '2026-07-04 23:59:59');
  assert.ok(Number.isNaN(parseAt('nonsense').getTime()));
});

test('dayKey and addDays', () => {
  assert.equal(dayKey('2026-07-04 23:59:59'), '2026-07-04');
  assert.equal(addDays('2026-01-01', -1), '2025-12-31');
  assert.equal(addDays('2026-02-28', 1), '2026-03-01');
});

test('dayLabel names today and yesterday on the given clock', () => {
  const labels = { today: 'Today', yesterday: 'Yesterday' };
  assert.equal(dayLabel('2026-07-04 08:00:00', '2026-07-04', labels, 'en-US'), 'Today');
  assert.equal(dayLabel('2026-07-03 23:00:00', '2026-07-04', labels, 'en-US'), 'Yesterday');
  const older = dayLabel('2026-06-01 10:00:00', '2026-07-04', labels, 'en-US');
  assert.ok(older.includes('Jun') && !older.includes('2026'), older);
  assert.ok(dayLabel('2025-06-01 10:00:00', '2026-07-04', labels, 'en-US').includes('2025'));
});

test('prettyNumber reformats only +1 numbers with ten more digits', () => {
  assert.equal(prettyNumber('+15005550006'), '(500) 555-0006');
  assert.equal(prettyNumber('+61491570156'), '+61491570156');
  assert.equal(prettyNumber('+447700900123'), '+447700900123');
  assert.equal(prettyNumber('+1500555000612'), '+1500555000612');
  assert.equal(prettyNumber(null), '');
});

test('localeTag converts CiviCRM locales to BCP-47', () => {
  assert.equal(localeTag('en_US'), 'en-US');
  assert.equal(localeTag('fr_CA'), 'fr-CA');
  assert.equal(localeTag('sr_Latn_RS'), 'sr-Latn-RS');
  assert.equal(localeTag(''), undefined);
  assert.equal(localeTag('not a locale!'), undefined);
});

test('createClock follows the server time plus elapsed time', () => {
  const clock = createClock('2026-07-04 23:59:58', 1000);
  assert.equal(clock(1000), '2026-07-04 23:59:58');
  assert.equal(clock(4000), '2026-07-05 00:00:01');
  assert.equal(clock(500), '2026-07-04 23:59:58', 'never runs backwards');
  assert.match(createClock(null, 0)(0), /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/);
});

test('msUntilNextDay', () => {
  assert.equal(msUntilNextDay('2026-07-04 23:59:00'), 60 * 1000);
  assert.equal(msUntilNextDay('2026-07-04 12:00:00'), 12 * 3600 * 1000);
  assert.equal(msUntilNextDay('bad'), 3600 * 1000);
});
