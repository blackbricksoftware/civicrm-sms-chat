import { test } from 'node:test';
import assert from 'node:assert/strict';
import { countChars, smsInfo } from '../src/lib/segments.js';

test('countChars counts code points, as the server does', () => {
  assert.equal(countChars('😀👍🏽'), 3);
  assert.equal('😀👍🏽'.length, 6);
  assert.equal(countChars(''), 0);
});

test('GSM-7 text: 160 characters in one segment, 153 per segment after that', () => {
  assert.deepEqual(smsInfo(''), { chars: 0, encoding: 'gsm7', segments: 0 });
  assert.deepEqual(smsInfo('hello'), { chars: 5, encoding: 'gsm7', segments: 1 });
  assert.equal(smsInfo('a'.repeat(160)).segments, 1);
  assert.equal(smsInfo('a'.repeat(161)).segments, 2);
  assert.equal(smsInfo('a'.repeat(306)).segments, 2);
  assert.equal(smsInfo('a'.repeat(307)).segments, 3);
  assert.equal(smsInfo('a'.repeat(460)).segments, 4);
  assert.equal(smsInfo('Café à 5 €, ok?').encoding, 'gsm7');
});

test('GSM-7 extension characters count twice', () => {
  assert.equal(smsInfo('€'.repeat(80)).segments, 1);
  assert.equal(smsInfo('€'.repeat(81)).segments, 2);
  assert.equal(smsInfo('{}'.repeat(40)).segments, 1);
});

test('anything outside GSM-7 is UCS-2: 70 units in one segment, 67 after that', () => {
  const curly = 'It’s here';
  assert.equal(smsInfo(curly).encoding, 'ucs2');
  assert.equal(smsInfo('ł'.repeat(70)).segments, 1);
  assert.equal(smsInfo('ł'.repeat(71)).segments, 2);
  assert.equal(smsInfo('ł'.repeat(134)).segments, 2);
  assert.equal(smsInfo('ł'.repeat(135)).segments, 3);
  // An emoji takes two UTF-16 units but counts as one character.
  const info = smsInfo('😀'.repeat(35));
  assert.equal(info.chars, 35);
  assert.equal(info.segments, 1);
  assert.equal(smsInfo('😀'.repeat(36)).segments, 2);
  assert.equal(smsInfo('a'.repeat(459) + '😀').segments, 7);
});
