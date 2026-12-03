<script setup>
import { computed } from 'vue';
import { timeLabel, prettyNumber } from '../lib/format.js';
import S, { uiLocale } from '../strings.js';

const props = defineProps({
  m: { type: Object, required: true },
  showSender: { type: Boolean, default: true },
  color: { type: String, default: '' },
  busy: { type: Boolean, default: false },
});
defineEmits(['retry']);

// e.g. inbound  "5:20 PM · from (500) 555-0006 · Support line"
//      outbound "5:20 PM · Support line · to (500) 555-0006"
// The contact-side number matters: contacts carry several mobiles and change
// them over time, so each bubble names the number it travelled to or from.
const meta = computed(() => {
  const m = props.m;
  const bits = [timeLabel(m.at, uiLocale())];
  const line = m.lineTitle || (m.line ? prettyNumber(m.line) : '');
  const peer = m.peer ? prettyNumber(m.peer) : '';
  if (m.direction === 'in') {
    if (peer) bits.push(S.from(peer));
    if (line) bits.push(line);
  }
  else {
    if (line) bits.push(line);
    if (peer) bits.push(S.to(peer));
  }
  return bits.join(' · ');
});

const isTest = computed(() => typeof props.m.sid === 'string' && props.m.sid.startsWith('TEST-'));
const undelivered = computed(() => !props.m.state && !!props.m.undelivered);
const rowState = computed(() => props.m.state || (undelivered.value ? 'failed' : ''));
</script>

<template>
  <div class="sc-row" :class="[m.direction, m.kind, rowState]" :style="{ '--c': color }" :data-mid="m.id" tabindex="-1">
    <div class="sc-bubble-wrap">
      <div v-if="showSender && m.senderName" class="sc-sender">{{ m.senderName }}</div>
      <div class="sc-bubble">
        <em v-if="m.kind === 'empty'" class="sc-text sc-placeholder">{{ S.emptyBody() }}</em>
        <span v-else class="sc-text">{{ m.body }}</span>
      </div>
      <div class="sc-meta">
        <span v-if="m.state === 'pending'">{{ S.sending() }}</span>
        <span v-else-if="m.state === 'failed'" class="sc-failed">{{ S.notSent(m.note) }} <button type="button" class="sc-link" :disabled="busy" @click="$emit('retry', m)">{{ S.retry() }}</button></span>
        <span v-else-if="m.state === 'unclear' && m.checking" class="sc-failed">{{ S.checking() }}</span>
        <span v-else-if="m.state === 'unclear'" class="sc-failed">{{ S.maybeSent() }} <button type="button" class="sc-link" :disabled="busy" @click="$emit('retry', m)">{{ S.retry() }}</button></span>
        <template v-else>
          <span>{{ meta }}</span>
          <span v-if="undelivered" class="sc-failed"> · {{ m.error ? S.notDeliveredReason(m.error) : S.notDelivered() }}</span>
          <span v-else-if="isTest"> · {{ S.testMode() }}</span>
        </template>
      </div>
    </div>
  </div>
</template>
