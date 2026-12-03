// The send line each contact was last texted from, as chosen by the user.
// One localStorage key holds a map of contactId -> { id, at } (at: ms since
// the epoch), trimmed to the most recently used entries. Only an explicit
// choice in the line picker is stored, so a contact with no stored choice
// follows whatever the default line is at the time.

export const LINE_STORE_KEY = 'smschat.lines.v2';
export const LINE_STORE_MAX = 200;
// Per-contact keys written by releases before 1.0.0.
const LEGACY_KEY = /^smschat\.line\.\d+$/;

function read(storage) {
  try {
    const map = JSON.parse(storage.getItem(LINE_STORE_KEY) || '{}');
    return map && typeof map === 'object' && !Array.isArray(map) ? map : {};
  }
  catch (e) {
    return {};
  }
}

// The remembered line for a contact, if it is still one of lineIds.
export function rememberedLine(storage, contactId, lineIds) {
  if (!storage) return null;
  const entry = read(storage)[String(contactId)];
  const id = entry ? Number(entry.id) : NaN;
  return lineIds.includes(id) ? id : null;
}

export function rememberLine(storage, contactId, lineId, now = Date.now()) {
  if (!storage) return;
  const map = read(storage);
  map[String(contactId)] = { id: Number(lineId), at: now };
  const keys = Object.keys(map);
  if (keys.length > LINE_STORE_MAX) {
    keys
      .sort((a, b) => (Number(map[b].at) || 0) - (Number(map[a].at) || 0))
      .slice(LINE_STORE_MAX)
      .forEach((k) => delete map[k]);
  }
  try {
    storage.setItem(LINE_STORE_KEY, JSON.stringify(map));
  }
  catch (e) {
    // Storage full or disabled: the default line applies next time.
  }
}

export function removeLegacyKeys(storage) {
  if (!storage) return;
  try {
    const old = [];
    for (let i = 0; i < storage.length; i++) {
      const k = storage.key(i);
      if (k && LEGACY_KEY.test(k)) old.push(k);
    }
    old.forEach((k) => storage.removeItem(k));
  }
  catch (e) {
    // Storage unavailable.
  }
}
