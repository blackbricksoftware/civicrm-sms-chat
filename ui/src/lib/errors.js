// Sorts a failed API call into what the UI should do about it.
//
// `err` is what CRM.api4 rejected with: the JSON error body
// ({error_code, error_message, status, ...}), a map of such bodies for a
// batch call whose every call failed, or undefined when the response was not
// JSON (network failure, timeout, an HTML error page). `httpStatus` is the
// HTTP status of that response when known.
//
// kind:
//   auth        the session ended or access was withdrawn: stop and ask for a reload
//   in_progress the same message is still being sent
//   unclear     no usable answer: the request may or may not have taken effect
//   error       a clear refusal or failure, with a message to show
export function classifyError(err, { httpStatus = 0, inProgressText = null } = {}) {
  let e = err;
  if (e && typeof e === 'object' && !(e instanceof Error) && e.error_message === undefined && e.error_code === undefined) {
    const nested = Object.values(e).find((v) => v && typeof v === 'object'
      && (v.error_message !== undefined || v.error_code !== undefined));
    if (nested) e = nested;
  }
  const isBody = e && typeof e === 'object' && !(e instanceof Error);
  const message = isBody && typeof e.error_message === 'string' ? e.error_message : '';
  if (httpStatus === 401 || httpStatus === 403 || (isBody && Number(e.status) === 403)) {
    return { kind: 'auth', message };
  }
  if (!isBody) return { kind: 'unclear', message: '' };
  if (e.error_code === 'in_progress' || (inProgressText && message === inProgressText)) {
    return { kind: 'in_progress', message };
  }
  if (!message) return { kind: 'unclear', message: '' };
  // Core's API4 endpoint hides the details of an unexpected exception from
  // users without 'view debug output': error_code '1', a generic message
  // with an error id, and no error_id field.
  if (String(e.error_code) === '1' && e.error_id === undefined) return { kind: 'unclear', message };
  return { kind: 'error', message };
}
