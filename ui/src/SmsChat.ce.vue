<script setup>
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';
import { loadInitial, getContext, getMessages, sendMessage, describeError } from './api.js';
import { lineColors } from './lib/colors.js';
import { chipLines, pickLine } from './lib/context.js';
import { createClock, dayKey, msUntilNextDay, prettyNumber } from './lib/format.js';
import { rememberedLine, rememberLine } from './lib/lineStore.js';
import {
  isRealId, mergeRows, matchSentRow, moveToEnd, newClientRef, oldestRealRow, prependOlder, reconcileSent, sendFailure,
} from './lib/messages.js';
import { POLL_MS, advanceCursor, backoffDelay, pollParams } from './lib/poll.js';
import LineFilter from './components/LineFilter.vue';
import MessageList from './components/MessageList.vue';
import Composer from './components/Composer.vue';
import S from './strings.js';

const props = defineProps({ contactId: { type: Number, required: true } });

const PAGE = 50;

function webStorage(name) {
  try {
    const s = window[name];
    s.getItem('smschat');
    return s;
  }
  catch (e) {
    return null;
  }
}
const storage = webStorage('localStorage');
const session = webStorage('sessionStorage');

const phase = ref('loading'); // loading | ready | fatal (initial load only)
const fatalError = ref('');
const context = ref(null);
const messages = ref([]);
const hasMore = ref(false);
const loadingMore = ref(false);
const reloading = ref(false);
const viewLoaded = ref(false);
// Inline notice in the thread for a failed history page or filter load:
// { text, retry, dismiss|null }.
const notice = ref(null);
// Set when the session or access is gone: polling stops for good.
const stopNotice = ref('');
const lineFilter = ref('all');
const lineId = ref(null);
const sending = ref(false);
const visible = ref(true);
const today = ref('');
const liveText = ref('');
const app = ref(null);
const thread = ref(null);
const composer = ref(null);

// The unsent draft lives here and in sessionStorage, so it survives anything
// that re-renders the chat, including a reload of the tab.
const draftKey = `smschat.draft.${props.contactId}`;
const draft = ref((session && session.getItem(draftKey)) || '');
watch(draft, (v) => {
  try {
    if (!session) return;
    if (v) session.setItem(draftKey, v);
    else session.removeItem(draftKey);
  }
  catch (e) {
    // Storage full or disabled: the draft stays in memory.
  }
});

const colors = computed(() => lineColors(context.value ? context.value.lines : []));
const chips = computed(() => (context.value ? chipLines(context.value) : []));
const showFilter = computed(() => chips.value.length > 0 && context.value.lines.length > 1);
const lineParam = computed(() => (lineFilter.value === 'all' ? null : lineFilter.value));
const headerNumber = computed(() => (context.value.recipient ? prettyNumber(context.value.recipient) : S.noMobileHeader()));

// Times for optimistic messages and day labels come from the server's clock.
let clock = createClock(null, 0);
const serverNow = () => clock(performance.now());
let dayTimer = null;
function syncToday() {
  today.value = dayKey(serverNow());
  clearTimeout(dayTimer);
  dayTimer = setTimeout(syncToday, msUntilNextDay(serverNow()) + 1000);
}

let liveTimer = null;
function announce(text) {
  liveText.value = '';
  clearTimeout(liveTimer);
  liveTimer = setTimeout(() => { liveText.value = text; }, 100);
}

function applyContext(ctx) {
  context.value = ctx;
  clock = createClock(ctx.now, performance.now());
  syncToday();
  if (!ctx.lines.some((l) => l.id === lineId.value)) {
    lineId.value = pickLine(ctx, rememberedLine(storage, props.contactId, ctx.lines.map((l) => l.id)));
  }
  const f = lineFilter.value;
  if (f !== 'all' && (!showFilter.value || (f !== 0 && !chips.value.some((l) => l.id === f)))) {
    lineFilter.value = 'all';
  }
}

// Only an explicit choice in the picker is remembered.
function onLineChange(id) {
  lineId.value = id;
  rememberLine(storage, props.contactId, id);
}

// Polling. Each fetch belongs to a view (the line filter); switching the
// filter bumps `view`, and results for an earlier view are discarded.
// `pollCursor` is the highest id among the rows the server returned for this
// view in its first page or a poll. A sent message's id never moves it, so a
// reply stored just before that message is still fetched.
let view = 0;
let pollCursor = 0;
let pollTimer = null;
let pollInFlight = false;
let failures = 0;
let unmounted = false;

// Whether the chat is rendered: a contact tab that is not selected stays in
// the page with display:none. Without checkVisibility, an element under a
// display:none ancestor has no layout boxes.
function rendered() {
  const el = app.value;
  if (!el) return false;
  return typeof el.checkVisibility === 'function' ? el.checkVisibility() : el.getClientRects().length > 0;
}
function clearPoll() {
  clearTimeout(pollTimer);
  pollTimer = null;
}
// Polls run in sequence: the next is scheduled when one settles. Nothing is
// scheduled while the browser tab is hidden (visibilitychange resumes it).
function schedulePoll(delay = POLL_MS) {
  clearPoll();
  if (unmounted || stopNotice.value || phase.value !== 'ready' || document.visibilityState !== 'visible') return;
  pollTimer = setTimeout(runPoll, delay);
}
function stopAll() {
  stopNotice.value = S.sessionEnded();
  clearPoll();
}

function applyUpdates(res, firstPage) {
  const before = messages.value;
  const { list, added } = mergeRows(before, res.rows, { hasMore: hasMore.value });
  pollCursor = advanceCursor(pollCursor, res.rows);
  if (firstPage && !before.length && res.hasMore) hasMore.value = true;
  // An optimistic message whose outcome was unknown is settled by a row this
  // poll put into the thread that matches it (see matchSentRow).
  let next = list;
  const used = new Set();
  for (const tmp of list.filter((m) => m.state === 'unclear')) {
    const row = matchSentRow(added, tmp, used);
    if (row) {
      used.add(row.id);
      next = reconcileSent(next, tmp.id, row);
    }
  }
  if (next !== before) messages.value = next;
  const inbound = added.filter((m) => m.direction === 'in');
  if (inbound.length === 1) announce(S.newInbound(inbound[0].kind === 'empty' ? S.emptyBody() : inbound[0].body));
  else if (inbound.length > 1) announce(S.newMessages(inbound.length));
}

async function fetchUpdates() {
  const v = view;
  const firstPage = !pollCursor;
  const res = await getMessages(props.contactId, { ...pollParams(pollCursor, messages.value), lineId: lineParam.value });
  if (v !== view || unmounted) return;
  applyUpdates(res, firstPage);
}

async function runPoll() {
  clearPoll();
  if (unmounted || stopNotice.value || phase.value !== 'ready' || document.visibilityState !== 'visible' || pollInFlight) return;
  // The observer reports changes promptly; this check covers a late or
  // missed report. While hidden, only this check repeats, with no request.
  const shownNow = rendered();
  if (shownNow !== visible.value) {
    setVisible(shownNow);
    return;
  }
  if (!shownNow || !viewLoaded.value || reloading.value || sending.value) {
    schedulePoll();
    return;
  }
  pollInFlight = true;
  let delay = POLL_MS;
  try {
    await fetchUpdates();
    failures = 0;
  }
  catch (e) {
    if (describeError(e).kind === 'auth') {
      stopAll();
      return;
    }
    failures += 1;
    delay = backoffDelay(failures);
  }
  finally {
    pollInFlight = false;
  }
  schedulePoll(delay);
}

async function load() {
  phase.value = 'loading';
  fatalError.value = '';
  const v = ++view;
  viewLoaded.value = false;
  try {
    const { context: ctx, page } = await loadInitial(props.contactId, PAGE);
    if (unmounted || v !== view) return;
    applyContext(ctx);
    messages.value = page.rows;
    hasMore.value = page.hasMore;
    pollCursor = advanceCursor(0, page.rows);
    viewLoaded.value = true;
    failures = 0;
    phase.value = 'ready';
    schedulePoll();
  }
  catch (e) {
    if (unmounted || v !== view) return;
    fatalError.value = describeError(e).message;
    phase.value = 'fatal';
  }
}

let ctxInFlight = false;
let ctxAgain = false;
async function refreshContext() {
  if (unmounted || phase.value !== 'ready' || stopNotice.value) return;
  if (ctxInFlight) {
    ctxAgain = true;
    return;
  }
  ctxInFlight = true;
  try {
    const ctx = await getContext(props.contactId);
    if (!unmounted) applyContext(ctx);
  }
  catch (e) {
    if (describeError(e).kind === 'auth') stopAll();
  }
  finally {
    ctxInFlight = false;
    if (ctxAgain) {
      ctxAgain = false;
      refreshContext();
    }
  }
}

// A filter change is a fresh view of the thread: its newest page, loaded
// under the new filter. Optimistic messages stay on screen.
async function reloadView() {
  const v = ++view;
  viewLoaded.value = false;
  reloading.value = true;
  loadingMore.value = false;
  notice.value = null;
  messages.value = messages.value.filter((m) => !isRealId(m.id));
  hasMore.value = false;
  pollCursor = 0;
  try {
    const page = await getMessages(props.contactId, { limit: PAGE, lineId: lineParam.value });
    if (v !== view || unmounted) return;
    messages.value = mergeRows(page.rows, messages.value.filter((m) => !isRealId(m.id))).list;
    hasMore.value = page.hasMore;
    pollCursor = advanceCursor(0, page.rows);
    viewLoaded.value = true;
  }
  catch (e) {
    if (v !== view || unmounted) return;
    const err = describeError(e);
    if (err.kind === 'auth') {
      stopAll();
      return;
    }
    // Dismissing a failed filter goes back to the whole thread.
    const dismiss = lineFilter.value === 'all' ? null : () => { lineFilter.value = 'all'; };
    notice.value = { text: S.viewFailed(err.message), retry: reloadView, dismiss };
  }
  finally {
    if (v === view) reloading.value = false;
  }
}
watch(lineFilter, reloadView);

async function loadMore() {
  if (loadingMore.value || reloading.value || !hasMore.value || notice.value) return;
  const oldest = oldestRealRow(messages.value);
  if (!oldest) return;
  const v = view;
  loadingMore.value = true;
  try {
    const page = await getMessages(props.contactId, { before: { id: oldest.id, at: oldest.at }, limit: PAGE, lineId: lineParam.value });
    if (v !== view || unmounted) return;
    hasMore.value = page.hasMore;
    messages.value = prependOlder(messages.value, page.rows);
  }
  catch (e) {
    if (v !== view || unmounted) return;
    const err = describeError(e);
    if (err.kind === 'auth') {
      stopAll();
      return;
    }
    notice.value = { text: S.historyFailed(err.message), retry: loadMore, dismiss: () => {} };
  }
  finally {
    if (v === view) loadingMore.value = false;
  }
}

function onNoticeRetry() {
  const n = notice.value;
  notice.value = null;
  if (n && n.retry) n.retry();
}
function onNoticeDismiss() {
  const n = notice.value;
  notice.value = null;
  if (n && n.dismiss) n.dismiss();
}

// Sending. Each optimistic message carries its own idempotency key
// (clientRef) and line, both reused on Retry, so a retry of a message that
// did go out returns the stored message instead of sending it again.
let tmpSeq = 0;
function findMessage(id) {
  return messages.value.find((m) => m.id === id) || null;
}
function patchMessage(id, patch) {
  messages.value = messages.value.map((m) => (m.id === id ? { ...m, ...patch } : m));
}

function onSend(text) {
  if (sending.value) return;
  const ctx = context.value;
  const line = ctx.lines.find((l) => l.id === lineId.value) || null;
  tmpSeq += 1;
  const tmp = {
    id: `tmp-${tmpSeq}`,
    seq: tmpSeq,
    clientRef: newClientRef(),
    providerId: lineId.value,
    direction: 'out',
    kind: 'message',
    body: text,
    line: line && line.numbers.length ? line.numbers[0] : null,
    lineId: line ? line.id : null,
    lineTitle: line ? line.title : null,
    peer: ctx.recipient,
    at: serverNow(),
    sid: null,
    senderContactId: ctx.viewer.contactId ?? null,
    senderName: ctx.viewer.displayName || S.you(),
    status: null,
    undelivered: false,
    error: null,
    modified: null,
    state: 'pending',
    note: '',
    checking: false,
  };
  messages.value = [...messages.value, tmp];
  draft.value = '';
  deliver(tmp);
}

// The Retry button goes away once clicked: focus moves to the text box, or
// to the message itself when the text box is disabled.
// The server stored nothing for a 'failed' message, so sending it again makes
// a new message: it moves to the end of the thread with the current time. An
// 'unclear' one stays where it is, since its retry can return the message
// stored the first time.
function onRetry(m) {
  if (sending.value) return;
  const tmp = findMessage(m.id);
  if (!tmp || (tmp.state !== 'failed' && tmp.state !== 'unclear')) return;
  if (tmp.state === 'failed') {
    tmpSeq += 1;
    messages.value = moveToEnd(messages.value, tmp.id, { at: serverNow(), seq: tmpSeq });
  }
  deliver(tmp);
  nextTick(() => {
    if (!(composer.value && composer.value.focus()) && thread.value) thread.value.focusMessage(m.id);
  });
}

async function deliver(tmp) {
  sending.value = true;
  patchMessage(tmp.id, { state: 'pending', note: '', checking: false });
  try {
    const row = await sendMessage(props.contactId, tmp.providerId, tmp.body, tmp.clientRef);
    if (unmounted) return;
    messages.value = reconcileSent(messages.value, tmp.id, row);
    announce(S.sentAnnounce());
  }
  catch (e) {
    if (unmounted) return;
    const outcome = sendFailure(describeError(e));
    patchMessage(tmp.id, { state: outcome.state, note: outcome.note, checking: outcome.check });
    if (outcome.stop) {
      stopAll();
    }
    else if (!outcome.check) {
      announce(S.notSentAnnounce(outcome.note));
    }
    else {
      // Still in progress, or no usable answer: check the thread once before
      // offering Retry. A matching new outbound row settles it.
      try {
        if (viewLoaded.value) await fetchUpdates();
      }
      catch (e2) {
        if (describeError(e2).kind === 'auth') stopAll();
      }
      if (unmounted) return;
      if (findMessage(tmp.id)) {
        patchMessage(tmp.id, { checking: false });
        announce(S.maybeSentAnnounce());
      }
      else {
        announce(S.sentAnnounce());
      }
    }
  }
  finally {
    sending.value = false;
  }
}

// Visibility: polling pauses while the chat is not rendered or the browser
// tab is hidden; on return it polls at once and refreshes the context.
let observer = null;
function onShown() {
  if (phase.value !== 'ready' || stopNotice.value) return;
  syncToday();
  refreshContext();
  runPoll();
}
function setVisible(v) {
  if (v === visible.value) return;
  visible.value = v;
  if (v) onShown();
  else schedulePoll();
}
function onDocVisibility() {
  if (document.visibilityState !== 'visible') {
    clearPoll();
    return;
  }
  const shownNow = rendered();
  if (shownNow !== visible.value) setVisible(shownNow);
  else if (shownNow) onShown();
  else schedulePoll();
}

// Edits on the same page (phones, Do not SMS, the contact record) can change
// the header and the composer's blockers.
const eventNs = `.smschat${Math.random().toString(36).slice(2, 10)}`;

function reloadPage() {
  window.location.reload();
}

onMounted(() => {
  if (typeof IntersectionObserver === 'function' && app.value) {
    // Intersection changes include the switch to and from display:none.
    observer = new IntersectionObserver(() => setVisible(rendered()));
    observer.observe(app.value);
  }
  document.addEventListener('visibilitychange', onDocVisibility);
  if (window.CRM && window.CRM.$) {
    window.CRM.$(document).on(`crmFormSuccess${eventNs} crmPopupFormSuccess${eventNs}`, () => refreshContext());
  }
  load();
});

onBeforeUnmount(() => {
  unmounted = true;
  clearPoll();
  clearTimeout(dayTimer);
  clearTimeout(liveTimer);
  if (observer) observer.disconnect();
  document.removeEventListener('visibilitychange', onDocVisibility);
  if (window.CRM && window.CRM.$) window.CRM.$(document).off(eventNs);
});
</script>

<template>
  <div ref="app" class="sc-app">
    <div class="sc-sr-only" role="status" aria-live="polite">{{ liveText }}</div>
    <div v-if="phase === 'loading'" class="sc-loading">{{ S.loading() }}</div>
    <div v-else-if="phase === 'fatal'" class="sc-error" role="alert">{{ fatalError }} <button type="button" class="sc-link" @click="load">{{ S.retry() }}</button></div>
    <template v-else>
      <header class="sc-header">
        <div class="sc-who">
          <div class="sc-name">{{ context.contact.displayName }}</div>
          <div class="sc-number">{{ headerNumber }}</div>
        </div>
        <LineFilter v-if="showFilter" v-model="lineFilter" :lines="chips" :colors="colors" />
      </header>
      <div v-if="stopNotice" class="sc-stop" role="alert">{{ stopNotice }} <button type="button" class="sc-link" @click="reloadPage">{{ S.reloadPage() }}</button></div>
      <MessageList
        ref="thread"
        :key="String(lineFilter)"
        :messages="messages"
        :has-more="hasMore"
        :loading-more="loadingMore"
        :reloading="reloading"
        :loaded="viewLoaded"
        :colors="colors"
        :visible="visible"
        :today="today"
        :filtered="lineFilter !== 'all'"
        :notice="notice"
        :busy="sending"
        @load-more="loadMore"
        @retry="onRetry"
        @notice-retry="onNoticeRetry"
        @notice-dismiss="onNoticeDismiss"
      />
      <Composer ref="composer" v-model:draft="draft" :context="context" :line-id="lineId" :sending="sending" :colors="colors" @update:lineId="onLineChange" @send="onSend" />
    </template>
  </div>
</template>

<style>
:host { display: block; color-scheme: light; }
button, select, textarea { font: inherit; }
.sc-app { display: flex; flex-direction: column; height: min(70vh, 720px); min-height: 420px; font: 14px/1.4 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #1f2933; background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; overflow: hidden; position: relative; }
.sc-sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
.sc-loading, .sc-error, .sc-empty { padding: 24px; color: #6b7280; text-align: center; }
.sc-error { color: #b42318; }
.sc-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 14px; border-bottom: 1px solid #eceff3; background: #f9fafb; flex-wrap: wrap; }
.sc-name { font-weight: 600; font-size: 15px; }
.sc-number { color: #5d6675; font-size: 12px; }
.sc-filter { display: flex; gap: 6px; flex-wrap: wrap; }
.sc-chip { border: 1px solid #d0d5dd; background: #fff; border-radius: 999px; padding: 3px 10px; font-size: 12px; cursor: pointer; color: #344054; }
.sc-chip.active { background: #3c4043; border-color: #3c4043; color: #fff; }
.sc-chip-line { --c: #5f6b6d; display: inline-flex; align-items: center; gap: 6px; }
.sc-chip-line.active { background: var(--c); border-color: var(--c); color: #fff; }
.sc-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: var(--c, #5f6b6d); flex: none; }
.sc-chip-line.active .sc-dot { background: #fff; }
.sc-line-wrap { display: inline-flex; align-items: center; gap: 6px; }
.sc-stop { background: #fef3f2; border-bottom: 1px solid #fecdca; color: #b42318; padding: 8px 14px; font-size: 13px; }
.sc-stop .sc-link { color: #b42318; text-decoration: underline; }
.sc-thread { flex: 1; overflow-y: auto; padding: 12px 14px; display: flex; flex-direction: column; gap: 2px; background: #fff; }
.sc-notice { align-self: stretch; display: flex; flex-wrap: wrap; gap: 10px; align-items: baseline; background: #fffaeb; border: 1px solid #fedf89; color: #93370d; border-radius: 6px; padding: 8px 12px; margin-bottom: 8px; font-size: 13px; }
.sc-notice .sc-link { color: #93370d; text-decoration: underline; }
.sc-day { align-self: center; margin: 12px 0 6px; font-size: 11px; color: #4d5562; background: #f2f4f7; padding: 2px 10px; border-radius: 999px; }
.sc-row { display: flex; margin: 1px 0; border-radius: 12px; }
.sc-row:focus { outline: none; }
.sc-row:focus-visible { outline: 2px solid #3c4043; outline-offset: 2px; }
.sc-row.in { justify-content: flex-start; }
.sc-row.out { justify-content: flex-end; }
.sc-bubble-wrap { max-width: min(78%, 560px); display: flex; flex-direction: column; }
.sc-row.out .sc-bubble-wrap { align-items: flex-end; }
.sc-sender { font-size: 11px; color: #6b7280; margin: 6px 6px 2px; }
.sc-bubble { padding: 8px 12px; border-radius: 18px; white-space: pre-wrap; word-break: break-word; }
/* Line color coding, one rule for every message: outbound bubbles take the
   line color; inbound keep a readable neutral fill tinted with the line color
   and a darker band on the left. Messages with no line attribution use the
   same treatment in gray (--c falls back to the Unknown color), so inbound
   and outbound always pair up visually and nothing collides with the palette. */
.sc-row.in .sc-bubble { background: color-mix(in srgb, var(--c, #5f6b6d) 12%, #f1f3f4); border-left: 3px solid var(--c, #5f6b6d); color: #1f2933; border-bottom-left-radius: 6px; }
.sc-row.out .sc-bubble { background: var(--c, #5f6b6d); color: #fff; border-bottom-right-radius: 6px; }
.sc-row.tapback .sc-bubble { background: transparent; border: 1px dashed #d0d5dd; color: #5d6675; font-size: 12px; padding: 4px 10px; }
.sc-placeholder { font-style: italic; opacity: .9; }
.sc-row.pending .sc-bubble { opacity: .6; }
.sc-row.unclear .sc-bubble { opacity: .75; }
.sc-row.failed .sc-bubble { background: #fee4e2; color: #b42318; }
.sc-meta { font-size: 10.5px; color: #667085; margin: 2px 6px 4px; }
.sc-failed { color: #b42318; }
.sc-new-wrap { position: sticky; bottom: 8px; align-self: center; margin-top: 8px; z-index: 1; }
.sc-new { background: #3c4043; color: #fff; border: 0; border-radius: 999px; padding: 6px 14px; font-size: 12px; cursor: pointer; box-shadow: 0 2px 8px rgba(0,0,0,.2); }
.sc-composer { border-top: 1px solid #eceff3; padding: 8px 12px 6px; background: #f9fafb; }
.sc-blocked { background: #fffaeb; border: 1px solid #fedf89; color: #93370d; border-radius: 6px; padding: 8px 12px; margin-bottom: 8px; font-size: 13px; }
.sc-blocked ul { margin: 4px 0 0 18px; padding: 0; }
.sc-blocked.sc-soft { background: #eff8ff; border-color: #b2ddff; color: #175cd3; }
.sc-blocked a { color: inherit; text-decoration: underline; }
.sc-compose-row { display: flex; gap: 8px; align-items: flex-end; }
.sc-compose-row.disabled { opacity: .55; }
.sc-line { font-size: 12px; padding: 6px 8px; border: 1px solid #d0d5dd; border-radius: 8px; background: #fff; color: #1f2933; max-width: 200px; }
.sc-line option { background: #fff; color: #1f2933; }
.sc-input { flex: 1; resize: none; border: 1px solid #d0d5dd; border-radius: 18px; padding: 8px 14px; min-height: 38px; max-height: 160px; background: #fff; color: #1f2933; }
.sc-input::placeholder { color: #6b7280; }
.sc-input:focus { outline: 2px solid #3c4043; outline-offset: -1px; }
.sc-send { border: 0; background: #3c4043; color: #fff; border-radius: 999px; padding: 8px 16px; font-weight: 600; cursor: pointer; }
.sc-send:disabled { background: #c4c7cc; color: #fff; cursor: default; }
.sc-counter { text-align: right; font-size: 11px; color: #667085; margin-top: 4px; }
.sc-counter.warn { color: #b54708; }
.sc-counter.over { color: #b42318; font-weight: 600; }
.sc-link { background: none; border: 0; color: #3c4043; cursor: pointer; padding: 0; }
.sc-link:disabled { opacity: .5; cursor: default; }
.sc-more { background: transparent; }
</style>
