// Message length the way the server counts it (Unicode code points), plus an
// estimate of the SMS segments a carrier bills. A message that fits the GSM-7
// alphabet takes 160 characters in one segment and 153 per segment when split
// (the extension characters count twice). Anything else is sent as UCS-2:
// 70 UTF-16 code units in one segment, 67 per segment when split.

const GSM_BASIC = new Set(
  '@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?'
  + '¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà',
);
const GSM_EXTENDED = new Set('\f^{}\\[~]|€');

export function countChars(text) {
  return [...String(text ?? '')].length;
}

export function smsInfo(text) {
  const s = String(text ?? '');
  const chars = countChars(s);
  if (!chars) return { chars: 0, encoding: 'gsm7', segments: 0 };
  let septets = 0;
  let gsm = true;
  for (const ch of s) {
    if (GSM_BASIC.has(ch)) septets += 1;
    else if (GSM_EXTENDED.has(ch)) septets += 2;
    else {
      gsm = false;
      break;
    }
  }
  if (gsm) {
    return { chars, encoding: 'gsm7', segments: septets <= 160 ? 1 : Math.ceil(septets / 153) };
  }
  const units = s.length;
  return { chars, encoding: 'ucs2', segments: units <= 70 ? 1 : Math.ceil(units / 67) };
}
