<script setup>
import { computed } from 'vue';
const props = defineProps({ status: String });
const styles = {
    active: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20', pending: 'bg-sky-50 text-sky-700 ring-sky-600/20',
    inactive: 'bg-slate-100 text-slate-600 ring-slate-500/20', locked: 'bg-red-50 text-red-700 ring-red-600/20',
    suspended: 'bg-amber-50 text-amber-700 ring-amber-600/20', expired: 'bg-orange-50 text-orange-700 ring-orange-600/20',
    archived: 'bg-slate-100 text-slate-500 ring-slate-400/20', open: 'bg-red-50 text-red-700 ring-red-600/20',
    acknowledged: 'bg-amber-50 text-amber-700 ring-amber-600/20', resolved: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
    success: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20', denied: 'bg-red-50 text-red-700 ring-red-600/20', failed: 'bg-red-50 text-red-700 ring-red-600/20',
    allow: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20', deny: 'bg-red-50 text-red-700 ring-red-600/20',
    high: 'bg-red-50 text-red-700 ring-red-600/20', critical: 'bg-red-100 text-red-800 ring-red-600/30', medium: 'bg-amber-50 text-amber-700 ring-amber-600/20', low: 'bg-slate-100 text-slate-600 ring-slate-500/20',
};
const cls = computed(() => styles[props.status] || 'bg-slate-100 text-slate-600 ring-slate-500/20');
</script>

<template>
    <!-- Text is always shown alongside colour (WCAG: not colour alone). -->
    <span class="chip ring-1 ring-inset capitalize" :class="cls"><span class="size-1.5 rounded-full bg-current" aria-hidden="true" />{{ (status || '').replace('_', ' ') }}</span>
</template>
