<script setup>
import { computed, ref, watch, nextTick, onMounted } from 'vue';
import Bubble from './Bubble.vue';
import { UNKNOWN } from '../lib/colors.js';
import { dayLabel } from '../lib/format.js';
import { dayGroups, threadScroll } from '../lib/thread.js';
import S, { uiLocale } from '../strings.js';

const props = defineProps({
  messages: { type: Array, default: () => [] },
  hasMore: { type: Boolean, default: false },
  loadingMore: { type: Boolean, default: false },
  reloading: { type: Boolean, default: false },
  // The current view's first page has arrived.
  loaded: { type: Boolean, default: true },
  colors: { type: Map, default: () => new Map() },
  // Whether the chat is on screen (a hidden tab panel is display:none).
  visible: { type: Boolean, default: true },
  // Today's date on the server clock, 'YYYY-MM-DD'.
  today: { type: String, default: '' },
  filtered: { type: Boolean, default: false },
  // { text, dismiss } for a failed history page or filter load.
  notice: { type: Object, default: null },
  busy: { type: Boolean, default: false },
});
const emit = defineEmits(['load-more', 'retry', 'notice-retry', 'notice-dismiss']);

const scroller = ref(null);
const unseen = ref(0);

const groups = computed(() => {
  const labels = { today: S.today(), yesterday: S.yesterday() };
  const locale = uiLocale();
  return dayGroups(props.messages, (at) => dayLabel(at, props.today, labels, locale));
});

const scroll = threadScroll({
  el: () => scroller.value,
  canPage: () => props.hasMore && !props.loadingMore && !props.reloading && !props.notice,
  loadMore: () => emit('load-more'),
  setUnseen: (n) => { unseen.value = n; },
});

function focusMessage(id) {
  const el = scroller.value;
  if (!el || id === undefined || id === null) return;
  const target = Array.from(el.querySelectorAll('[data-mid]')).find((n) => n.dataset.mid === String(id));
  if (target) target.focus();
}

let focusAfterLoad = false;
function onLoadOlderClick() {
  focusAfterLoad = true;
  emit('load-more');
}

watch(() => props.messages, async (list) => {
  const step = scroll.update(list);
  await nextTick();
  step.apply();
  if (step.prepended && focusAfterLoad) {
    focusAfterLoad = false;
    // The newest of the older messages, just above where the reader was.
    const i = list.findIndex((m) => m.id === step.firstBefore);
    if (i > 0) focusMessage(list[i - 1].id);
  }
});

watch(() => props.visible, async (v) => {
  if (!v) return;
  await nextTick();
  scroll.restore();
});

// A failed load is announced by the notice; focus stays where it is.
watch(() => props.notice, (n) => {
  if (n) focusAfterLoad = false;
});

defineExpose({ focusMessage });

onMounted(() => {
  scroll.track(props.messages);
  nextTick(() => {
    scroll.toBottom();
    scroll.autoPage();
  });
});
</script>

<template>
  <div class="sc-thread" ref="scroller" @scroll="scroll.onScroll()">
    <div v-if="notice" class="sc-notice" role="alert">
      <span>{{ notice.text }}</span>
      <button type="button" class="sc-link" @click="emit('notice-retry')">{{ S.retry() }}</button>
      <button v-if="notice.dismiss" type="button" class="sc-link" @click="emit('notice-dismiss')">{{ S.dismiss() }}</button>
    </div>
    <div v-else-if="loadingMore" class="sc-day">{{ S.loadingOlder() }}</div>
    <div v-else-if="hasMore" class="sc-day sc-more"><button type="button" class="sc-link" @click="onLoadOlderClick">{{ S.loadOlder() }}</button></div>
    <template v-for="g in groups" :key="g.key">
      <div class="sc-day"><span>{{ g.label }}</span></div>
      <Bubble v-for="it in g.items" :key="it.m.id" :m="it.m" :show-sender="it.showSender" :busy="busy" :color="(it.m.lineId && colors.get(it.m.lineId)) || UNKNOWN" @retry="emit('retry', $event)" />
    </template>
    <div v-if="reloading" class="sc-empty">{{ S.loadingView() }}</div>
    <div v-else-if="loaded && !messages.length && !notice" class="sc-empty">{{ filtered ? S.emptyLine() : S.emptyAll() }}</div>
    <div v-if="unseen" class="sc-new-wrap">
      <button type="button" class="sc-new" @click="scroll.toBottom(true)"><span aria-hidden="true">↓ </span>{{ S.newMessages(unseen) }}</button>
    </div>
  </div>
</template>
