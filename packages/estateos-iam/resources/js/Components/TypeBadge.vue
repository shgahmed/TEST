<script setup>
import { typeLabels } from '../lib/format.js';
defineProps({ type: String });
const styles = { super_admin: 'bg-amber-50 text-amber-700', admin: 'bg-indigo-50 text-indigo-700', general: 'bg-slate-100 text-slate-700', read_only: 'bg-sky-50 text-sky-700', external: 'bg-fuchsia-50 text-fuchsia-700' };
</script>

<template>
    <span class="chip" :class="styles[type] || 'bg-slate-100 text-slate-700'">{{ typeLabels[type] || type }}</span>
</template>
