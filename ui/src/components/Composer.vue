<script setup>
import { ref, computed, watch, nextTick, onMounted } from 'vue';
import { UNKNOWN } from '../lib/colors.js';
import { smsInfo } from '../lib/segments.js';
import { dateLabel, prettyNumber } from '../lib/format.js';
import S, { uiLocale } from '../strings.js';

const props = defineProps({
  context: { type: Object, required: true },
  lineId: { type: [Number, null], default: null },
  draft: { type: String, default: '' },
  sending: { type: Boolean, default: false },
  colors: { type: Map, default: () => new Map() },
});
const emit = defineEmits(['send', 'update:lineId', 'update:draft']);

const ta = ref(null);
const max = computed(() => props.context.maxChars || 460);
// Counted as the server counts: code points of the trimmed text.
const info = computed(() => smsInfo(props.draft.trim()));
const over = computed(() => info.value.chars > max.value);
const canSend = computed(() => props.context.canSms && info.value.chars > 0 && !over.value && !props.sending);
const lineColor = computed(() => props.colors.get(props.lineId) || UNKNOWN);
const lockdown = computed(() => props.context.lockdown);
const counterText = computed(() => {
  let s = S.counter(info.value.chars, max.value);
  if (info.value.segments > 0) {
    s += ' · ' + S.segments(info.value.segments);
    if (info.value.encoding === 'ucs2') s += ' ' + S.unicodeHint();
  }
  return s;
});

function noMobileText() {
  const phones = props.context.allPhones;
  if (!phones.length) return S.blockNoPhone();
  const list = phones.map((p) => `${p.phone} (${[p.type, p.location].filter(Boolean).join(', ')})`).join('; ');
  return S.blockNoMobile(list);
}
function optedOutText() {
  const o = props.context.optOut;
  if (!o || !o.at) return S.blockOptedOut();
  const keyword = String(o.keyword || '').toUpperCase();
  const date = dateLabel(o.at, uiLocale());
  return o.lineTitle ? S.blockOptedOutVia(keyword, date, o.lineTitle) : S.blockOptedOutOn(keyword, date);
}
function blockerText(code) {
  switch (code) {
    case 'no_mobile': return noMobileText();
    case 'do_not_sms': return S.blockDoNotSms();
    case 'deceased': return S.blockDeceased();
    case 'no_permission': return S.blockNoPermission();
    case 'no_provider': return S.blockNoProvider();
    case 'deleted': return S.blockDeleted();
    case 'not_allowed':
      return props.context.recipient ? S.blockNotAllowed(prettyNumber(props.context.recipient)) : S.blockNotAllowedNoNumber();
    case 'locked_down': return S.blockLockedDown(lockdown.value.environment);
    case 'opted_out': return optedOutText();
    default: return S.blockOther(code);
  }
}
const blockers = computed(() => props.context.blockers.map((code) => ({ code, text: blockerText(code) })));

// Shown whenever an allowed-recipients list is configured, in any environment.
const allowedText = computed(() => {
  const l = lockdown.value;
  if (!l.allowedCount) return '';
  if (l.allowed.length) {
    const list = l.allowed.join(', ');
    return l.active ? S.lockdownList(l.environment, list) : S.allowedList(list);
  }
  return l.active ? S.lockdownCount(l.environment, l.allowedCount) : S.allowedCount(l.allowedCount);
});

const shared = computed(() => props.context.sharedWith);
function contactUrl(cid) {
  return window.CRM.url('civicrm/contact/view', { reset: 1, cid });
}

function autogrow() {
  const el = ta.value;
  if (!el) return;
  el.style.height = 'auto';
  el.style.height = Math.min(el.scrollHeight, 160) + 'px';
}
watch(() => props.draft, () => nextTick(autogrow));
onMounted(() => nextTick(autogrow));

function onInput(e) {
  emit('update:draft', e.target.value);
}
function onKey(e) {
  // Enter that confirms an input-method candidate (CJK and similar) is not a send.
  if (e.isComposing || e.keyCode === 229) return;
  if (e.key === 'Enter' && !e.shiftKey) {
    e.preventDefault();
    submit();
  }
}
function submit() {
  if (!canSend.value) return;
  emit('send', props.draft.trim());
}
// Moves focus to the text box; false when it is disabled.
function focus() {
  const el = ta.value;
  if (!el || el.disabled) return false;
  el.focus();
  return true;
}
defineExpose({ focus });
</script>

<template>
  <div class="sc-composer">
    <div v-if="!context.canSms" class="sc-blocked">
      <strong>{{ S.cantText() }}</strong>
      <ul><li v-for="b in blockers" :key="b.code">{{ b.text }}</li></ul>
    </div>
    <div v-if="context.sendMode === 'test'" class="sc-blocked sc-soft">{{ S.testBanner() }}</div>
    <div v-if="allowedText" class="sc-blocked sc-soft">{{ allowedText }}</div>
    <div v-if="shared.count > 0" class="sc-blocked sc-soft">
      {{ S.sharedWith(shared.count) }}
      <template v-for="(c, i) in shared.visible" :key="c.id"><template v-if="i > 0">, </template><a :href="contactUrl(c.id)">{{ c.displayName }}</a></template>
    </div>
    <div class="sc-compose-row" :class="{ disabled: !context.canSms }">
      <label v-if="context.lines.length > 1" class="sc-line-wrap" :title="S.sendFrom()">
        <span class="sc-dot" :style="{ background: lineColor }" aria-hidden="true"></span>
        <select class="sc-line" :value="lineId" :aria-label="S.sendFrom()" @change="$emit('update:lineId', Number($event.target.value))">
          <option v-for="l in context.lines" :key="l.id" :value="l.id">{{ l.title }}</option>
        </select>
      </label>
      <textarea ref="ta" :value="draft" rows="1" class="sc-input" :placeholder="S.textMessage()" :aria-label="S.textMessage()" :disabled="!context.canSms" :maxlength="max * 2 + 50" @input="onInput" @keydown="onKey"></textarea>
      <button type="button" class="sc-send" :disabled="!canSend" :title="S.sendTitle()" @click="submit">{{ S.send() }}</button>
    </div>
    <div class="sc-counter" :class="{ warn: max - info.chars < 40, over }">{{ counterText }}</div>
  </div>
</template>
