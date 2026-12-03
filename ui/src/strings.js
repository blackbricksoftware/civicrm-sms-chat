/* global ts */
// Every UI string. Each goes through CiviCRM's global ts() with the
// extension's domain, as a literal first argument: CRM_SmsChat_Page_Chat
// scans the built bundle for ts('...') calls and sends their translations to
// the page. The functions run at render time, after those strings arrived.
import { localeTag } from './lib/format.js';

const S = {
  loading: () => ts('Loading conversation…', { domain: 'sms_chat' }),
  retry: () => ts('Retry', { domain: 'sms_chat' }),
  dismiss: () => ts('Dismiss', { domain: 'sms_chat' }),
  reloadPage: () => ts('Reload the page', { domain: 'sms_chat' }),
  sessionEnded: () => ts('Your session has ended or your access has changed. Reload the page to continue.', { domain: 'sms_chat' }),
  noMobileHeader: () => ts('No mobile number on file', { domain: 'sms_chat' }),
  you: () => ts('You', { domain: 'sms_chat' }),
  noResponse: () => ts('No usable response from the server.', { domain: 'sms_chat' }),
  historyFailed: (msg) => ts('Could not load older messages: %1', { 1: msg, domain: 'sms_chat' }),
  viewFailed: (msg) => ts('Could not load the messages for this filter: %1', { 1: msg, domain: 'sms_chat' }),
  // Must match the server's message for a send that is already in progress.
  inProgress: () => ts('This message is already being sent.', { domain: 'sms_chat' }),

  // Announcements for screen readers.
  newInbound: (body) => ts('New message: %1', { 1: body, domain: 'sms_chat' }),
  newMessages: (n) => ts('%count new message', { plural: '%count new messages', count: n, domain: 'sms_chat' }),
  sentAnnounce: () => ts('Message sent.', { domain: 'sms_chat' }),
  notSentAnnounce: (msg) => ts('Message not sent: %1', { 1: msg, domain: 'sms_chat' }),
  maybeSentAnnounce: () => ts('The message may have been sent.', { domain: 'sms_chat' }),

  // Line filter.
  filterLabel: () => ts('Filter by line', { domain: 'sms_chat' }),
  all: () => ts('All', { domain: 'sms_chat' }),
  unknown: () => ts('Unknown', { domain: 'sms_chat' }),
  unknownTitle: () => ts('Messages not attributed to any current line', { domain: 'sms_chat' }),

  // Thread.
  loadingOlder: () => ts('Loading older messages…', { domain: 'sms_chat' }),
  loadOlder: () => ts('Load older messages', { domain: 'sms_chat' }),
  loadingView: () => ts('Loading…', { domain: 'sms_chat' }),
  emptyLine: () => ts('No text messages with this contact on this line.', { domain: 'sms_chat' }),
  emptyAll: () => ts('No text messages with this contact yet.', { domain: 'sms_chat' }),
  today: () => ts('Today', { domain: 'sms_chat' }),
  yesterday: () => ts('Yesterday', { domain: 'sms_chat' }),

  // Bubbles.
  from: (n) => ts('from %1', { 1: n, domain: 'sms_chat' }),
  to: (n) => ts('to %1', { 1: n, domain: 'sms_chat' }),
  sending: () => ts('Sending…', { domain: 'sms_chat' }),
  notSent: (msg) => ts('Not sent: %1', { 1: msg, domain: 'sms_chat' }),
  checking: () => ts('Checking whether it was sent…', { domain: 'sms_chat' }),
  maybeSent: () => ts('May have been sent. Retry checks for the earlier attempt before sending.', { domain: 'sms_chat' }),
  testMode: () => ts('test mode, not delivered', { domain: 'sms_chat' }),
  notDelivered: () => ts('Not delivered', { domain: 'sms_chat' }),
  notDeliveredReason: (why) => ts('Not delivered: %1', { 1: why, domain: 'sms_chat' }),
  emptyBody: () => ts('No text. A picture or attachment may have been sent; it is not stored in CiviCRM.', { domain: 'sms_chat' }),

  // Composer.
  cantText: () => ts("Can't text this contact.", { domain: 'sms_chat' }),
  blockDoNotSms: () => ts('This contact has "Do not SMS" set.', { domain: 'sms_chat' }),
  blockDeceased: () => ts('This contact is marked deceased.', { domain: 'sms_chat' }),
  blockNoPermission: () => ts('You do not have the "send SMS" permission.', { domain: 'sms_chat' }),
  blockNoProvider: () => ts('No SMS provider is configured (Administer › System Settings › SMS Providers).', { domain: 'sms_chat' }),
  blockDeleted: () => ts('This contact is in the trash.', { domain: 'sms_chat' }),
  blockNotAllowed: (n) => ts('%1 is not on the allowed-recipients list.', { 1: n, domain: 'sms_chat' }),
  blockNotAllowedNoNumber: () => ts('This number is not on the allowed-recipients list.', { domain: 'sms_chat' }),
  blockLockedDown: (env) => ts('Sending is locked down in the "%1" environment and no allowed recipients are configured.', { 1: env, domain: 'sms_chat' }),
  blockOptedOut: () => ts('This contact has opted out of text messages.', { domain: 'sms_chat' }),
  blockOptedOutVia: (kw, date, line) => ts('Replied %1 on %2 via %3. They can reply START to opt back in.', { 1: kw, 2: date, 3: line, domain: 'sms_chat' }),
  blockOptedOutOn: (kw, date) => ts('Replied %1 on %2. They can reply START to opt back in.', { 1: kw, 2: date, domain: 'sms_chat' }),
  blockNoPhone: () => ts('No phone number on file for this contact. Add a phone of type Mobile to enable texting.', { domain: 'sms_chat' }),
  blockNoMobile: (list) => ts('No phone typed "Mobile" on file, only %1. CiviCRM texts Mobile numbers only; change the phone type to Mobile to enable texting.', { 1: list, domain: 'sms_chat' }),
  blockOther: (code) => ts('Blocked (%1).', { 1: code, domain: 'sms_chat' }),
  testBanner: () => ts('Test mode: messages are recorded as activities but never handed to the SMS provider.', { domain: 'sms_chat' }),
  lockdownList: (env, list) => ts('%1 environment: sending is limited to %2.', { 1: env, 2: list, domain: 'sms_chat' }),
  lockdownCount: (env, n) => ts('%1 environment: sending is limited to %count allowed recipient.', { plural: '%1 environment: sending is limited to %count allowed recipients.', count: n, 1: env, domain: 'sms_chat' }),
  allowedList: (list) => ts('Sending is limited to the allowed recipients: %1.', { 1: list, domain: 'sms_chat' }),
  allowedCount: (n) => ts('Sending is limited to %count allowed recipient.', { plural: 'Sending is limited to %count allowed recipients.', count: n, domain: 'sms_chat' }),
  sharedWith: (n) => ts('This number is also on %count other contact; replies may be filed on another record.', { plural: 'This number is also on %count other contacts; replies may be filed on another record.', count: n, domain: 'sms_chat' }),
  sendFrom: () => ts('Send from line', { domain: 'sms_chat' }),
  textMessage: () => ts('Text message', { domain: 'sms_chat' }),
  send: () => ts('Send', { domain: 'sms_chat' }),
  sendTitle: () => ts('Send (Enter)', { domain: 'sms_chat' }),
  counter: (chars, max) => ts('%1 / %2', { 1: chars, 2: max, domain: 'sms_chat' }),
  segments: (n) => ts('%count segment', { plural: '%count segments', count: n, domain: 'sms_chat' }),
  unicodeHint: () => ts('(emoji or special characters)', { domain: 'sms_chat' }),
};

export default S;

// Dates and times follow CiviCRM's language setting, not the browser's.
let locale = null;
export function uiLocale() {
  if (locale === null) {
    const crm = typeof window !== 'undefined' ? window.CRM : null;
    locale = localeTag(crm && crm.config && crm.config.lcMessages) || '';
  }
  return locale || undefined;
}
