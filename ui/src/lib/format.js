// Message times ('at') and the server clock ('now') are the site's wall-clock
// time as 'YYYY-MM-DD HH:MM:SS'. They are parsed into, and formatted from,
// browser-local Date values without any zone conversion, so the time shown is
// the time the site recorded.

const pad = (n) => String(n).padStart(2, '0');

export function parseAt(at) {
  const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/.exec(String(at ?? ''));
  if (!m) return new Date(NaN);
  return new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0));
}

export function formatAt(d) {
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

// The calendar day of a timestamp, 'YYYY-MM-DD'.
export function dayKey(at) {
  return String(at ?? '').slice(0, 10);
}

export function addDays(key, n) {
  const [y, m, d] = key.split('-').map(Number);
  return formatAt(new Date(y, m - 1, d + n)).slice(0, 10);
}

// labels: { today, yesterday } (already translated).
export function dayLabel(at, todayKey, labels, locale) {
  const k = dayKey(at);
  if (todayKey) {
    if (k === todayKey) return labels.today;
    if (k === addDays(todayKey, -1)) return labels.yesterday;
  }
  const opts = { weekday: 'short', month: 'short', day: 'numeric' };
  if (!todayKey || k.slice(0, 4) !== todayKey.slice(0, 4)) opts.year = 'numeric';
  return parseAt(at).toLocaleDateString(locale, opts);
}

export function timeLabel(at, locale) {
  return parseAt(at).toLocaleTimeString(locale, { hour: 'numeric', minute: '2-digit' });
}

export function dateLabel(at, locale) {
  return parseAt(at).toLocaleDateString(locale, { year: 'numeric', month: 'short', day: 'numeric' });
}

// Only a North American number (+1 and ten more digits) is reformatted;
// anything else is shown as given.
export function prettyNumber(n) {
  if (!n) return '';
  const m = /^\+1(\d{3})(\d{3})(\d{4})$/.exec(String(n));
  return m ? `(${m[1]}) ${m[2]}-${m[3]}` : String(n);
}

// CiviCRM's locale ('en_US', 'fr_CA', 'sr_Latn_RS') as a BCP-47 tag for Intl.
export function localeTag(lcMessages) {
  if (!lcMessages) return undefined;
  try {
    return Intl.getCanonicalLocales(String(lcMessages).replace(/_/g, '-'))[0];
  }
  catch (e) {
    return undefined;
  }
}

// A clock that follows the server: its 'now' at the moment the context
// arrived, plus the time elapsed since (startMs/currentMs from a monotonic
// source such as performance.now()). Falls back to the browser's clock when
// the server time is missing or unreadable.
export function createClock(serverNow, startMs) {
  const base = parseAt(serverNow).getTime();
  return (currentMs) => {
    if (Number.isNaN(base)) return formatAt(new Date());
    return formatAt(new Date(base + Math.max(0, currentMs - startMs)));
  };
}

// Milliseconds from a wall-clock time until the next calendar day starts.
export function msUntilNextDay(at) {
  const d = parseAt(at);
  if (Number.isNaN(d.getTime())) return 60 * 60 * 1000;
  const next = new Date(d.getFullYear(), d.getMonth(), d.getDate() + 1);
  return Math.max(1000, next.getTime() - d.getTime());
}
