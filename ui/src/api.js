// Calls go through CRM.api4, CiviCRM's session-authenticated client
// (checkPermissions cannot be turned off from the browser). Results are
// array-like with metadata properties such as count and countMatched; read
// those before copying the rows into a plain array.
import { classifyError } from './lib/errors.js';
import { normalizeRow } from './lib/messages.js';
import { normalizeContext } from './lib/context.js';
import S from './strings.js';

// CRM.api4 rejects with the JSON error body only, which is undefined when the
// response was not JSON (for example the HTML page an expired session gets).
// jQuery's global ajaxError event still carries the HTTP status. It fires
// after the rejection but before any promise reaction runs, so the status is
// in place when a caller's catch reads it.
let lastFailedStatus = 0;
let watching = false;
function watchStatus() {
  const $ = window.CRM && window.CRM.$;
  if (watching || !$) return;
  watching = true;
  $(document).on('ajaxError.smschat', (event, xhr, settings) => {
    const where = String(settings && settings.url) + (settings && typeof settings.data === 'string' ? settings.data : '');
    if (where.includes('SmsChat')) lastFailedStatus = (xhr && xhr.status) || 0;
  });
}

export class ApiError extends Error {
  constructor(body, httpStatus) {
    super('API call failed');
    this.body = body;
    this.httpStatus = httpStatus;
  }
}

// Every successful API4 response carries a numeric count. CRM.api4 posts
// without a dataType, so a 200 response that is not JSON (a login page
// reached by redirect, a proxy or maintenance page) still resolves, as an
// empty array with no metadata. Such a result is treated as no usable answer.
function isApiResult(result) {
  return !!result && typeof result.count === 'number';
}

async function call(...args) {
  watchStatus();
  let result;
  try {
    result = await window.CRM.api4(...args);
  }
  catch (e) {
    const status = lastFailedStatus;
    lastFailedStatus = 0;
    throw new ApiError(e, status);
  }
  // A batch result is checked item by item (check()).
  if (typeof args[0] === 'string' && !isApiResult(result)) throw new ApiError(undefined, 0);
  return result;
}

// In a batch, a failed call comes back as an error body in place of its result.
function check(result) {
  if (result && (result.error_message !== undefined || result.error_code !== undefined)) {
    throw new ApiError({ error_code: result.error_code, error_message: result.error_message, error_id: result.error_id, status: result.status }, 0);
  }
  if (!isApiResult(result)) throw new ApiError(undefined, 0);
  return result;
}

function page(result) {
  const countMatched = Number(result.countMatched);
  const rows = Array.from(result, normalizeRow);
  return { rows, hasMore: Number.isFinite(countMatched) && countMatched > rows.length };
}

function single(result) {
  if (!result || !result[0]) throw new ApiError(undefined, 0);
  return result[0];
}

function messageParams(contactId, { sinceId = 0, before = null, limit = null, lineId = null, changedSince = null } = {}) {
  const params = { contactId };
  if (sinceId) params.sinceId = sinceId;
  if (before) {
    params.beforeId = before.id;
    params.beforeAt = before.at;
  }
  if (limit) params.limit = limit;
  if (lineId !== null && lineId !== 'all') params.lineId = lineId;
  if (changedSince) params.changedSince = changedSince;
  return params;
}

// The first load: context and the newest page in one request.
export async function loadInitial(contactId, limit) {
  const data = await call({
    context: ['SmsChat', 'getContext', { contactId }],
    messages: ['SmsChat', 'getMessages', messageParams(contactId, { limit })],
  });
  const context = normalizeContext(single(check(data && data.context)));
  return { context, page: page(check(data && data.messages)) };
}

export async function getContext(contactId) {
  return normalizeContext(single(await call('SmsChat', 'getContext', { contactId })));
}

export async function getMessages(contactId, opts) {
  return page(await call('SmsChat', 'getMessages', messageParams(contactId, opts)));
}

// The stored message. A successful send always returns it, so a result
// without it rejects like any other response with no usable answer.
export async function sendMessage(contactId, providerId, text, clientRef) {
  return normalizeRow(single(await call('SmsChat', 'send', { contactId, providerId, text, clientRef })));
}

// { kind, message } for display; see lib/errors.js for the kinds.
export function describeError(e) {
  const body = e instanceof ApiError ? e.body : e;
  const httpStatus = e instanceof ApiError ? e.httpStatus : 0;
  const d = classifyError(body, { httpStatus, inProgressText: S.inProgress() });
  if (d.kind === 'auth') return { kind: 'auth', message: S.sessionEnded() };
  return { kind: d.kind, message: d.message || S.noResponse() };
}
