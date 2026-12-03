// Line colors. Outbound bubbles and active chips put white text on these, so
// every entry reaches the WCAG AA ratio of 4.5:1 against white (checked in
// test/colors.test.js). Mostly Flat UI colors (flatuicolors.com); the
// "darkened" entries keep the hue of a lighter Flat UI color.
export const PALETTE = [
  '#1f6fa8', // belize hole, darkened
  '#1e7b45', // nephritis, darkened
  '#8e44ad', // wisteria
  '#b04a00', // pumpkin, darkened
  '#0b7a68', // green sea, darkened
  '#c0392b', // pomegranate
  '#0652dd', // merchant marine
  '#9a6700', // orange, darkened
  '#b53471', // magenta purple
  '#006266', // pine glade
  '#6c5ce7', // exodus fruit
  '#833471', // hollyhock
  '#0a6f8a', // mediterranean sea, darkened
  '#d63031', // chi-gong
  '#5758bb', // circumorbital ring
  '#9b59b6', // amethyst
];

// Messages that no current line accounts for.
export const UNKNOWN = '#5f6b6d';

// Colors follow the provider id, so renaming a line or changing the default
// does not re-color anything. Each line prefers PALETTE[id % n]; when two
// lines want the same slot, the higher id takes the next free one.
export function lineColors(lines) {
  const map = new Map();
  const taken = new Set();
  const n = PALETTE.length;
  const sorted = [...(lines || [])].sort((a, b) => Number(a.id) - Number(b.id));
  for (const l of sorted) {
    const id = Math.abs(Math.trunc(Number(l.id))) || 0;
    let slot = id % n;
    for (let i = 0; i < n && taken.has(slot); i++) slot = (slot + 1) % n;
    taken.add(slot);
    map.set(l.id, PALETTE[slot]);
  }
  return map;
}

function luminance(hex) {
  const c = [1, 3, 5]
    .map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
    .map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
}

// WCAG 2 contrast ratio of two '#rrggbb' colors.
export function contrastRatio(a, b) {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
}
