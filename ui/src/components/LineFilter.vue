<script setup>
import { UNKNOWN } from '../lib/colors.js';
import S from '../strings.js';

// lines: the lines that get a chip (see chipLines in lib/context.js).
defineProps({
  lines: { type: Array, default: () => [] },
  modelValue: { type: [String, Number], default: 'all' },
  colors: { type: Map, default: () => new Map() },
});
defineEmits(['update:modelValue']);
</script>

<template>
  <div class="sc-filter" role="group" :aria-label="S.filterLabel()">
    <button type="button" class="sc-chip" :class="{ active: modelValue === 'all' }" :aria-pressed="modelValue === 'all' ? 'true' : 'false'" @click="$emit('update:modelValue', 'all')">{{ S.all() }}</button>
    <button v-for="l in lines" :key="l.id" type="button" class="sc-chip sc-chip-line" :class="{ active: modelValue === l.id }" :aria-pressed="modelValue === l.id ? 'true' : 'false'" :style="{ '--c': colors.get(l.id) || UNKNOWN }" :title="l.numbers.join(', ')" @click="$emit('update:modelValue', l.id)"><span class="sc-dot" aria-hidden="true"></span>{{ l.title }}</button>
    <button type="button" class="sc-chip sc-chip-line" :class="{ active: modelValue === 0 }" :aria-pressed="modelValue === 0 ? 'true' : 'false'" :style="{ '--c': UNKNOWN }" :title="S.unknownTitle()" @click="$emit('update:modelValue', 0)"><span class="sc-dot" aria-hidden="true"></span>{{ S.unknown() }}</button>
  </div>
</template>
