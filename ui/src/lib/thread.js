// Thread layout helpers for MessageList: day groups, how the list changed
// between renders, and the thread's scrolling.
import { dayKey } from './format.js';
import { isRealId } from './messages.js';

// Day groups, with the sender label shown only where the direction or the
// sender changes. `label(at)` gives a group's heading. A group's key is its
// day, plus how many earlier groups had the same day (a row out of time
// order can split a day), so loading older history above leaves the keys of
// the groups below unchanged.
export function dayGroups(messages, label) {
  const out = [];
  const seen = new Map();
  let cur = null;
  let prev = null;
  for (const m of messages) {
    const day = dayKey(m.at);
    if (!cur || cur.day !== day) {
      const n = seen.get(day) || 0;
      seen.set(day, n + 1);
      cur = { key: n ? `${day}#${n}` : day, day, label: label(m.at), items: [] };
      out.push(cur);
      prev = null;
    }
    const showSender = !prev || prev.direction !== m.direction || prev.senderContactId !== m.senderContactId;
    cur.items.push({ m, showSender });
    prev = m;
  }
  return out;
}

// What the scrolling remembers of the list between renders.
export function listShape(list) {
  return {
    count: list.length,
    firstId: list.length ? list[0].id : null,
    lastId: list.length ? list[list.length - 1].id : null,
    stored: list.some((m) => isRealId(m.id)),
  };
}

// How the list changed since the last render, where `prev` is listShape() of
// the list then.
//   prepended  older history was put in front of the first row
//   fresh      the first stored rows of a view arrived (none were held)
//   added      how many more rows there are
//   ownSend    the last row is a message the user has just sent, or has just
//              sent again (a retry moved to the end)
export function listChange(prev, list) {
  const firstBefore = prev.firstId;
  // History is paged before the oldest stored message, so only a stored
  // first row can have had older rows put in front of it.
  const prepended = typeof firstBefore === 'number' && list.length > prev.count
    && list[0].id !== firstBefore && list.some((m) => m.id === firstBefore);
  const fresh = !prev.stored && list.some((m) => isRealId(m.id));
  const added = Math.max(0, list.length - prev.count);
  const last = list.length ? list[list.length - 1] : null;
  const ownSend = !!last && last.state === 'pending' && last.id !== prev.lastId;
  return { prepended, fresh, added, ownSend };
}

// What the thread does after the list changed (see listChange), given
// whether the reader was at the bottom:
//   'keep'   hold the rows on screen in place (older history went above)
//   'jump'   go straight to the newest message (a view's first page)
//   'glide'  scroll smoothly to the newest message
//   'count'  add the new rows to the "new messages" button
//   null     nothing
export function scrollAction(change, nearBottom) {
  if (change.prepended) return 'keep';
  if (change.fresh) return 'jump';
  if (nearBottom || change.ownSend) return 'glide';
  if (change.added > 0) return 'count';
  return null;
}

// How close to the top (px) scrolling up loads older history.
export const PAGE_ZONE = 30;
// How close to the bottom (px) counts as at the bottom.
export const BOTTOM_ZONE = 40;

// The thread's scrolling, apart from the component so that it can be driven
// with a stand-in for the scrolling element.
//   el()          the scrolling element, or null
//   canPage()     whether a page of older history may be requested now
//   loadMore()    requests one
//   setUnseen(n)  the count on the "new messages" button
// The component calls track(list) when it mounts, update(list) when the
// list changes and then apply() on the result once the DOM has updated,
// onScroll() on scroll events, and restore() when the thread is shown again.
//
// Older history loads when the reader scrolls up to near the top. Every
// scroll this code makes moves down (to the newest message, holding rows in
// place above added history, back to the last position after the thread was
// hidden), so none of them loads history.
export function threadScroll({ el, canPage, loadMore, setUnseen }) {
  let shape = listShape([]);
  // Scroll state as last seen on screen. A hidden panel reports zero sizes,
  // so this is what is restored when it is shown again.
  let stick = true;
  let lastTop = 0;
  let unseen = 0;

  function shown() {
    const e = el();
    return !!e && e.clientHeight > 0;
  }
  function nearBottom() {
    const e = el();
    if (!e) return true;
    return e.scrollHeight - e.scrollTop - e.clientHeight < BOTTOM_ZONE;
  }
  function setCount(n) {
    unseen = n;
    setUnseen(n);
  }
  function toBottom(smooth = false) {
    const e = el();
    if (!e) return;
    e.scrollTo({ top: e.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
    stick = true;
    setCount(0);
  }
  // A short thread may not be scrollable, which leaves the scroll-up trigger
  // unreachable: keep paging until there is something to scroll or the
  // history runs out. Only when the thread is on screen and has a height.
  function autoPage() {
    const e = el();
    if (!shown() || !canPage()) return;
    if (e.scrollHeight <= e.clientHeight + 4) loadMore();
  }
  function onScroll() {
    if (!shown()) return;
    const top = el().scrollTop;
    const up = top < lastTop;
    lastTop = top;
    stick = nearBottom();
    if (stick && unseen) setCount(0);
    if (up && top < PAGE_ZONE && canPage()) loadMore();
  }
  function track(list) {
    shape = listShape(list);
  }
  // Measures before the DOM changes; apply() acts after it has.
  function update(list) {
    const e = el();
    const onScreen = shown();
    const wasNearBottom = onScreen ? nearBottom() : stick;
    const prevHeight = e ? e.scrollHeight : 0;
    const prevTop = e ? e.scrollTop : 0;
    const firstBefore = shape.firstId;
    const change = listChange(shape, list);
    shape = listShape(list);
    const action = scrollAction(change, wasNearBottom);
    function apply() {
      if (!e) return;
      if (action === 'keep') {
        if (onScreen) {
          e.scrollTop = prevTop + (e.scrollHeight - prevHeight);
          lastTop = e.scrollTop;
        }
      }
      else if (action === 'jump' || action === 'glide') {
        // A message the user has just sent always brings the thread to the
        // bottom.
        if (onScreen) toBottom(action === 'glide');
        else stick = true;
      }
      else if (action === 'count') {
        setCount(unseen + change.added);
      }
      autoPage();
    }
    return { prepended: change.prepended, firstBefore, apply };
  }
  function restore() {
    if (!shown()) return;
    if (stick) toBottom();
    else el().scrollTop = lastTop;
    autoPage();
  }

  return { track, update, onScroll, toBottom, autoPage, restore };
}
