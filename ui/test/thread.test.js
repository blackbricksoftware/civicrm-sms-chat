import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  dayGroups, listChange, listShape, PAGE_ZONE, scrollAction, threadScroll,
} from '../src/lib/thread.js';

const msg = (id, at, extra = {}) => ({ id, at, direction: 'in', senderContactId: null, ...extra });
const label = (at) => `day ${String(at).slice(0, 10)}`;
const keys = (groups) => groups.map((g) => g.key);

test('dayGroups groups by day and shows the sender only where it changes', () => {
  const groups = dayGroups([
    msg(1, '2026-01-01 10:00:00'),
    msg(2, '2026-01-01 10:01:00'),
    msg(3, '2026-01-01 10:02:00', { direction: 'out', senderContactId: 7 }),
    msg(4, '2026-01-02 09:00:00', { direction: 'out', senderContactId: 7 }),
  ], label);
  assert.deepEqual(keys(groups), ['2026-01-01', '2026-01-02']);
  assert.equal(groups[0].label, 'day 2026-01-01');
  assert.deepEqual(groups[0].items.map((it) => it.showSender), [true, false, true]);
  assert.deepEqual(groups[1].items.map((it) => it.showSender), [true]);
});

test('dayGroups keeps the keys of existing groups when older days are loaded above', () => {
  const recent = [msg(10, '2026-01-05 10:00:00'), msg(11, '2026-01-06 10:00:00')];
  const before = keys(dayGroups(recent, label));
  const after = keys(dayGroups([msg(5, '2026-01-03 10:00:00'), msg(6, '2026-01-04 10:00:00'), ...recent], label));
  assert.deepEqual(after.slice(2), before);
});

test('dayGroups gives a day that appears twice a distinct key', () => {
  const groups = dayGroups([
    msg(1, '2026-01-01 10:00:00'),
    msg(2, '2026-01-02 10:00:00'),
    msg(3, '2026-01-01 11:00:00'),
  ], label);
  assert.deepEqual(keys(groups), ['2026-01-01', '2026-01-02', '2026-01-01#1']);
});

const tmp = (n, state = 'pending') => ({ id: `tmp-${n}`, seq: n, at: '2026-01-02 10:00:00', direction: 'out', state });

test('listShape notes the ends of the list and whether any row is stored', () => {
  assert.deepEqual(listShape([]), { count: 0, firstId: null, lastId: null, stored: false });
  assert.deepEqual(listShape([tmp(1)]), { count: 1, firstId: 'tmp-1', lastId: 'tmp-1', stored: false });
  assert.deepEqual(listShape([msg(4, 'a'), tmp(1)]), { count: 2, firstId: 4, lastId: 'tmp-1', stored: true });
});

test('listChange detects older rows put in front of the first stored row', () => {
  const list = [msg(1, 'a'), msg(2, 'b'), msg(3, 'c')];
  assert.deepEqual(listChange(listShape([msg(2, 'b'), msg(3, 'c')]), list), { prepended: true, fresh: false, added: 1, ownSend: false });
});

test('listChange does not treat a new row at the end or in the middle as prepended', () => {
  const prev = listShape([msg(1, 'a'), msg(2, 'b')]);
  assert.equal(listChange(prev, [msg(1, 'a'), msg(2, 'b'), msg(3, 'c')]).prepended, false);
  assert.equal(listChange(prev, [msg(1, 'a'), msg(4, 'b'), msg(2, 'c')]).prepended, false);
});

test('listChange only counts a stored first row for prepending', () => {
  // Optimistic first row, or a fresh view whose earlier first row is gone.
  assert.equal(listChange(listShape([tmp(1)]), [msg(1, 'a'), tmp(1)]).prepended, false);
  assert.equal(listChange(listShape([msg(9, 'z')]), [msg(1, 'a'), msg(2, 'b')]).prepended, false);
  assert.equal(listChange(listShape([]), [msg(1, 'a')]).prepended, false);
});

test('listChange marks the first stored rows of a view as fresh', () => {
  assert.equal(listChange(listShape([]), [msg(1, 'a')]).fresh, true);
  // Optimistic messages stay on screen across a filter change.
  assert.equal(listChange(listShape([tmp(1)]), [msg(1, 'a'), msg(2, 'b'), tmp(1)]).fresh, true);
  assert.equal(listChange(listShape([msg(1, 'a')]), [msg(1, 'a'), msg(2, 'b')]).fresh, false);
  assert.equal(listChange(listShape([]), [tmp(1)]).fresh, false);
});

test('listChange flags a message the user has just sent', () => {
  const list = [msg(1, 'a'), tmp(1)];
  assert.deepEqual(listChange(listShape([msg(1, 'a')]), list), { prepended: false, fresh: false, added: 1, ownSend: true });
  // A message retried where it is changes state without a new last row.
  assert.equal(listChange(listShape([msg(1, 'a'), tmp(1, 'unclear')]), list).ownSend, false);
  // A failed message retried is moved to the end.
  assert.equal(listChange(listShape([tmp(1, 'failed'), msg(1, 'a')]), list).ownSend, true);
  // An optimistic message still being sent when a view's first page arrives.
  assert.equal(listChange(listShape([tmp(1)]), list).ownSend, false);
  // Fewer rows (a filter reload) adds nothing.
  assert.equal(listChange({ ...listShape(list), count: 5 }, list).added, 0);
});

test('scrollAction', () => {
  const c = (o) => ({ prepended: false, fresh: false, added: 0, ownSend: false, ...o });
  assert.equal(scrollAction(c({ prepended: true, added: 50 }), false), 'keep');
  assert.equal(scrollAction(c({ prepended: true, added: 50 }), true), 'keep');
  // A view's first page jumps, even with a message still being sent in it.
  assert.equal(scrollAction(c({ fresh: true, added: 50 }), true), 'jump');
  assert.equal(scrollAction(c({ fresh: true, added: 50, ownSend: true }), false), 'jump');
  assert.equal(scrollAction(c({ added: 1 }), true), 'glide');
  assert.equal(scrollAction(c({ added: 1, ownSend: true }), false), 'glide');
  assert.equal(scrollAction(c({ added: 2 }), false), 'count');
  assert.equal(scrollAction(c({}), false), null);
});

// A stand-in for the scrolling element. Like a browser, an instant scroll
// moves at once and reports one scroll event at the next frame; a smooth
// scroll moves over several frames, and setting scrollTop stops it.
const ROW = 64;
const PAD = 24;
function fakeThread(clientHeight = 400) {
  let top = 0;
  let steps = [];
  let moved = false;
  const el = {
    clientHeight,
    rows: 0,
    get scrollHeight() { return Math.max(this.clientHeight, PAD + this.rows * ROW); },
    get max() { return this.scrollHeight - this.clientHeight; },
    get scrollTop() { return top; },
    set scrollTop(v) {
      steps = [];
      const t = Math.min(Math.max(0, v), this.max);
      if (t !== top) moved = true;
      top = t;
    },
    scrollTo({ top: to, behavior }) {
      steps = [];
      const target = Math.min(Math.max(0, to), this.max);
      if (behavior === 'smooth') {
        const from = top;
        steps = [0.001, 0.003, 0.05, 0.25, 0.6, 0.9, 1].map((f) => Math.round(from + (target - from) * f));
      }
      else if (target !== top) {
        top = target;
        moved = true;
      }
    },
  };
  // One frame: a smooth scroll advances, and a scroll event is reported if
  // the position changed. Returns whether anything is still to come.
  el.frame = (onScroll) => {
    if (steps.length) {
      const next = steps.shift();
      if (next !== top) {
        top = next;
        moved = true;
      }
    }
    if (moved) {
      moved = false;
      onScroll();
    }
    return steps.length > 0;
  };
  return el;
}

// The thread with the state SmsChat.ce.vue gives it. loadMore records the
// request and marks a page as loading, as the component does.
function harness() {
  const el = fakeThread();
  const state = { hasMore: false, loadingMore: false, reloading: false, notice: false, unseen: 0, requests: 0 };
  const scroll = threadScroll({
    el: () => el,
    canPage: () => state.hasMore && !state.loadingMore && !state.reloading && !state.notice,
    loadMore: () => {
      state.requests += 1;
      state.loadingMore = true;
    },
    setUnseen: (n) => { state.unseen = n; },
  });
  const frames = () => {
    for (let i = 0; i < 50 && el.frame(scroll.onScroll); i++);
    el.frame(scroll.onScroll);
  };
  // A list change: measured, rendered (the rows change height), then acted on.
  const render = (list) => {
    const step = scroll.update(list);
    el.rows = list.length;
    step.apply();
    frames();
    return step;
  };
  // The reader scrolls to `top`.
  const userScroll = (top) => {
    el.scrollTop = top;
    frames();
  };
  const atBottom = () => el.scrollTop === el.max;
  return { el, state, scroll, frames, render, userScroll, atBottom };
}

const stored = (from, n) => Array.from({ length: n }, (_, i) => msg(from + i, `2026-01-02 09:${String(i % 60).padStart(2, '0')}:00`));

// A filter change mounts a new thread holding only optimistic messages; the
// view's first page (50 rows, with older history) then arrives.
function freshView() {
  const h = harness();
  const pendingSend = tmp(1);
  h.state.reloading = true;
  h.el.rows = 1;
  h.scroll.track([pendingSend]);
  h.scroll.toBottom();
  h.scroll.autoPage();
  h.frames();
  const page = [...stored(151, 50), pendingSend];
  h.state.reloading = false;
  h.state.hasMore = true;
  const step = h.scroll.update(page);
  h.el.rows = page.length;
  step.apply();
  const topAtOnce = h.el.scrollTop;
  h.frames();
  return { ...h, page, topAtOnce };
}

test('a fresh view with more than one page ends at the newest message without loading history', () => {
  const { el, state, atBottom, topAtOnce } = freshView();
  assert.ok(el.max > 0, 'the thread scrolls');
  assert.equal(topAtOnce, el.max, 'the first page goes straight to the bottom');
  assert.ok(atBottom(), `at the bottom (scrollTop ${el.scrollTop} of ${el.max})`);
  assert.equal(state.requests, 0, 'no history page requested');
  assert.equal(state.unseen, 0);
});

test('scrolling up to the top loads older history, which keeps the rows on screen in place', () => {
  const { el, state, render, userScroll, page } = freshView();
  userScroll(1200);
  assert.equal(state.requests, 0, 'not near the top yet');
  userScroll(PAGE_ZONE - 10);
  assert.equal(state.requests, 1, 'one history page requested');
  // The page arrives: 50 older rows above.
  const top = el.scrollTop;
  state.loadingMore = false;
  const step = render([...stored(101, 50), ...page]);
  assert.equal(step.prepended, true);
  assert.equal(step.firstBefore, 151);
  assert.equal(el.scrollTop, top + 50 * ROW, 'the rows that were on screen stay there');
  assert.equal(state.requests, 1, 'holding the rows in place loads nothing more');
  userScroll(0);
  assert.equal(state.requests, 2, 'scrolling up again loads the next page');
});

test('a new message in a loaded view scrolls smoothly to it when the reader is at the bottom', () => {
  const { el, state, render, atBottom, page } = freshView();
  const calls = [];
  const scrollTo = el.scrollTo;
  el.scrollTo = (o) => {
    calls.push(o.behavior);
    scrollTo.call(el, o);
  };
  render([...page, msg(500, '2026-01-02 11:00:00')]);
  assert.deepEqual(calls, ['smooth']);
  assert.ok(atBottom());
  assert.equal(state.unseen, 0);
  assert.equal(state.requests, 0);
});

test('a new message while the reader is up the thread is counted, not scrolled to', () => {
  const { el, state, render, userScroll, page } = freshView();
  userScroll(1000);
  render([...page, msg(500, '2026-01-02 11:00:00')]);
  assert.equal(el.scrollTop, 1000);
  assert.equal(state.unseen, 1);
  userScroll(el.max);
  assert.equal(state.unseen, 0, 'reaching the bottom clears the count');
});

test('a message sent from near the top scrolls to the bottom without loading history', () => {
  const { state, render, userScroll, atBottom, page } = freshView();
  // The reader is at the top while a failed history page is reported, then
  // dismisses the notice and sends.
  state.notice = true;
  userScroll(0);
  assert.equal(state.requests, 0);
  state.notice = false;
  render([...page, tmp(2)]);
  assert.ok(atBottom());
  assert.equal(state.requests, 0);
});

test('the thread returns to its place when shown again, without loading history', () => {
  const { el, state, scroll, userScroll } = freshView();
  userScroll(PAGE_ZONE + 5);
  // Hidden: the panel has no size and its position resets.
  el.clientHeight = 0;
  el.scrollTop = 0;
  el.frame(scroll.onScroll);
  el.clientHeight = 400;
  scroll.restore();
  el.frame(scroll.onScroll);
  assert.equal(el.scrollTop, PAGE_ZONE + 5);
  assert.equal(state.requests, 0);
});
