<script setup>
import { computed } from 'vue';
/** Length-based guidance only (no composition rules, per policy). Server is authoritative. */
const props = defineProps({ value: String, min: { type: Number, default: 15 } });
const len = computed(() => (props.value || '').length);
const pct = computed(() => Math.min(100, Math.round((len.value / (props.min + 10)) * 100)));
const tone = computed(() => (len.value < props.min ? 'bg-red-500' : len.value < props.min + 6 ? 'bg-amber-500' : 'bg-emerald-500'));
</script>

<template>
    <div class="mt-2">
        <div class="h-1.5 rounded-full bg-slate-100"><div class="h-1.5 rounded-full transition-all" :class="tone" :style="{ width: pct + '%' }" /></div>
        <p class="mt-1 text-xs text-slate-500">{{ len }} / {{ min }}+ characters. A passphrase of several unrelated words is strong and memorable. No symbols required.</p>
    </div>
</template>
