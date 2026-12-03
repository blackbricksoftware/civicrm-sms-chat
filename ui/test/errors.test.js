import { test } from 'node:test';
import assert from 'node:assert/strict';
import { classifyError } from '../src/lib/errors.js';

const IN_PROGRESS = 'This message is already being sent.';

test('a response that is not JSON is unclear', () => {
  assert.deepEqual(classifyError(undefined), { kind: 'unclear', message: '' });
  assert.equal(classifyError(new TypeError('x')).kind, 'unclear');
  assert.equal(classifyError({}).kind, 'unclear');
});

test('authorization failures stop the chat', () => {
  assert.equal(classifyError({ error_code: 0, error_message: 'Denied', status: 403 }).kind, 'auth');
  assert.equal(classifyError(undefined, { httpStatus: 403 }).kind, 'auth');
  assert.equal(classifyError(undefined, { httpStatus: 401 }).kind, 'auth');
});

test('a clear error keeps its message', () => {
  const r = classifyError({ error_code: 0, error_message: 'The SMS provider rejected the message', error_id: 'abc', status: 500 });
  assert.deepEqual(r, { kind: 'error', message: 'The SMS provider rejected the message' });
});

test('core\'s generic error for users without debug output is unclear', () => {
  const r = classifyError({ error_code: '1', error_message: 'Sorry an error occurred and your request was not completed. (Error ID: x)', status: 500 });
  assert.equal(r.kind, 'unclear');
  assert.ok(r.message.startsWith('Sorry'));
});

test('a send still in progress is recognised by code or by message', () => {
  assert.equal(classifyError({ error_code: 'in_progress', error_message: 'x' }).kind, 'in_progress');
  assert.equal(classifyError({ error_code: 0, error_message: IN_PROGRESS, error_id: 'a' }, { inProgressText: IN_PROGRESS }).kind, 'in_progress');
});

test('a batch call that failed entirely reports its first error', () => {
  const r = classifyError({
    context: { error_code: 0, error_message: 'Contact not found', error_id: 'a', status: 500 },
    messages: { error_code: 0, error_message: 'Contact not found', error_id: 'b', status: 500 },
  });
  assert.deepEqual(r, { kind: 'error', message: 'Contact not found' });
  assert.equal(classifyError({ context: { error_message: 'No', status: 403 } }).kind, 'auth');
});
