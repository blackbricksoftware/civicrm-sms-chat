import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';

// A stand-in for CiviCRM's page globals. api.js reads window.CRM only when a
// call is made.
globalThis.ts = (text, params = {}) => text.replace(/%(\d+)/g, (_, k) => String(params[k] ?? ''));
globalThis.document = {};
const ajaxErrorHandlers = [];
let api4 = null;
globalThis.window = {
  CRM: {
    api4: (...args) => api4(...args),
    $: () => ({ on: (events, fn) => { ajaxErrorHandlers.push(fn); } }),
  },
};

const { ApiError, describeError, getContext, getMessages, loadInitial, sendMessage } = await import('../src/api.js');

// What CRM.api4 resolves with: the rows, with the response metadata as
// properties.
const result = (rows, meta = {}) => Object.assign(rows.slice(), { count: rows.length, countFetched: rows.length, ...meta });
// CRM.api4 turns an error item of a batch into an empty array carrying the
// error fields.
const errorItem = (body) => Object.assign([], body);
// CRM.api4 turns a 200 response that is not JSON into an empty array.
const notApi = () => [];

function failWith(status, url, body) {
  return () => {
    for (const h of ajaxErrorHandlers) h({}, { status }, { url, data: 'params=%7B%7D' });
    return Promise.reject(body);
  };
}

async function rejection(promise) {
  try {
    await promise;
  }
  catch (e) {
    return e;
  }
  assert.fail('expected a rejection');
}

const CTX = { contact: { displayName: 'A' }, lines: [{ id: '1', title: 'Main line', numbers: ['+15005550006'] }], now: '2026-01-01 10:00:00' };
const ROW = { id: '12', direction: 'out', body: 'Hi', at: '2026-01-01 10:00:00', lineId: '1', senderContactId: '7' };

beforeEach(() => {
  api4 = () => Promise.reject(new Error('no response set'));
});

test('loadInitial returns the context and the first page of a batch', async () => {
  let calls = null;
  api4 = (c) => {
    calls = c;
    return Promise.resolve({ context: result([CTX]), messages: result([ROW], { countMatched: 2 }) });
  };
  const { context, page } = await loadInitial(5, 50);
  assert.deepEqual(Object.keys(calls), ['context', 'messages']);
  assert.deepEqual(calls.messages, ['SmsChat', 'getMessages', { contactId: 5, limit: 50 }]);
  assert.equal(context.lines[0].id, 1);
  assert.equal(page.rows[0].id, 12);
  assert.equal(page.rows[0].senderContactId, 7);
  assert.equal(page.hasMore, true);
});

test('loadInitial rejects with the error of a failed batch item', async () => {
  api4 = () => Promise.resolve({
    context: errorItem({ error_code: 0, error_message: 'Contact not found', error_id: 'x', status: 500 }),
    messages: result([]),
  });
  const e = await rejection(loadInitial(5, 50));
  assert.ok(e instanceof ApiError);
  assert.deepEqual(describeError(e), { kind: 'error', message: 'Contact not found' });
});

test('a batch response that is not an API response is no usable answer', async () => {
  api4 = () => Promise.resolve('<html>Log in</html>');
  assert.equal(describeError(await rejection(loadInitial(5, 50))).kind, 'unclear');
  api4 = () => Promise.resolve({ context: notApi(), messages: notApi() });
  assert.equal(describeError(await rejection(loadInitial(5, 50))).kind, 'unclear');
});

test('a rejection with no body and HTTP 403 ends the session', async () => {
  api4 = failWith(403, '/civicrm/ajax/api4/SmsChat/getMessages', undefined);
  const e = await rejection(getMessages(5, { sinceId: 12 }));
  assert.equal(e.httpStatus, 403);
  assert.deepEqual(describeError(e), { kind: 'auth', message: 'Your session has ended or your access has changed. Reload the page to continue.' });
});

test('the HTTP status of another request is not used', async () => {
  api4 = failWith(403, '/civicrm/ajax/rest', undefined);
  const e = await rejection(getMessages(5, {}));
  assert.equal(e.httpStatus, 0);
  assert.deepEqual(describeError(e), { kind: 'unclear', message: 'No usable response from the server.' });
});

test('sendMessage returns the stored message', async () => {
  let args = null;
  api4 = (...a) => {
    args = a;
    return Promise.resolve(result([ROW]));
  };
  const row = await sendMessage(5, 1, 'Hi', 'ref-1');
  assert.deepEqual(args, ['SmsChat', 'send', { contactId: 5, providerId: 1, text: 'Hi', clientRef: 'ref-1' }]);
  assert.equal(row.id, 12);
});

test('a send that resolves with no API response is unclear, not sent', async () => {
  api4 = () => Promise.resolve(notApi());
  const e = await rejection(sendMessage(5, 1, 'Hi', 'ref-1'));
  assert.deepEqual(describeError(e), { kind: 'unclear', message: 'No usable response from the server.' });
  // An API response without the stored message is treated the same way.
  api4 = () => Promise.resolve(result([]));
  assert.equal(describeError(await rejection(sendMessage(5, 1, 'Hi', 'ref-1'))).kind, 'unclear');
});

test('a send refusal keeps its message; a send in progress is recognised', async () => {
  api4 = failWith(500, '/civicrm/ajax/api4/SmsChat/send', { error_code: 0, error_message: 'This contact cannot be texted: the contact is set to "Do not SMS".', error_id: 'x', status: 500 });
  assert.deepEqual(describeError(await rejection(sendMessage(5, 1, 'Hi', 'r'))), { kind: 'error', message: 'This contact cannot be texted: the contact is set to "Do not SMS".' });
  api4 = failWith(500, '/civicrm/ajax/api4/SmsChat/send', { error_code: 'in_progress', error_message: 'This message is already being sent.', status: 500 });
  assert.equal(describeError(await rejection(sendMessage(5, 1, 'Hi', 'r'))).kind, 'in_progress');
});

test('getMessages that resolves with no API response rejects', async () => {
  api4 = () => Promise.resolve(notApi());
  assert.equal(describeError(await rejection(getMessages(5, { sinceId: 3 }))).kind, 'unclear');
});

test('getMessages reads hasMore from countMatched', async () => {
  api4 = () => Promise.resolve(result([ROW], { countMatched: 2 }));
  assert.equal((await getMessages(5, {})).hasMore, true);
  api4 = () => Promise.resolve(result([ROW], { countMatched: 1 }));
  assert.equal((await getMessages(5, {})).hasMore, false);
  api4 = () => Promise.resolve(result([ROW]));
  assert.equal((await getMessages(5, {})).hasMore, false);
});

test('getMessages sends only the parameters in use', async () => {
  let params = null;
  api4 = (e, a, p) => {
    params = p;
    return Promise.resolve(result([]));
  };
  await getMessages(5, { before: { id: 9, at: '2026-01-01 10:00:00' }, limit: 50, lineId: 'all' });
  assert.deepEqual(params, { contactId: 5, beforeId: 9, beforeAt: '2026-01-01 10:00:00', limit: 50 });
  await getMessages(5, { sinceId: 3, lineId: 0, changedSince: '2026-01-01 10:00:00' });
  assert.deepEqual(params, { contactId: 5, sinceId: 3, lineId: 0, changedSince: '2026-01-01 10:00:00' });
});

test('getContext with no row or no API response rejects', async () => {
  api4 = () => Promise.resolve(result([CTX]));
  assert.equal((await getContext(5)).lines[0].id, 1);
  api4 = () => Promise.resolve(notApi());
  assert.equal(describeError(await rejection(getContext(5))).kind, 'unclear');
  api4 = () => Promise.resolve(result([]));
  assert.equal(describeError(await rejection(getContext(5))).kind, 'unclear');
});
