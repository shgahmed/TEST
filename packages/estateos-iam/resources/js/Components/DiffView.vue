<script setup>
import { computed } from 'vue';
/** Redacted before/after diff (redaction happens on the server). */
const props = defineProps({ before: [Object, Array, null], after: [Object, Array, null] });
const rows = computed(() => {
    const b = props.before || {}, a = props.after || {};
    const keys = [...new Set([...Object.keys(b), ...Object.keys(a)])];
    const fmt = (v) => (v === undefined || v === null || v === '' ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v));
    return keys.map((k) => ({ key: k, before: fmt(b[k]), after: fmt(a[k]) }));
});
</script>

<template>
    <table v-if="rows.length" class="w-full table-fixed text-xs">
        <thead><tr class="text-left text-slate-500"><th class="w-1/4 py-1 pr-2 font-medium">Field</th><th class="py-1 pr-2 font-medium">Before</th><th class="py-1 font-medium">After</th></tr></thead>
        <tbody class="divide-y divide-slate-100">
            <tr v-for="r in rows" :key="r.key" class="align-top">
                <td class="py-1.5 pr-2 font-mono text-slate-600">{{ r.key }}</td>
                <td class="py-1.5 pr-2 break-words text-red-700">{{ r.before }}</td>
                <td class="py-1.5 break-words text-emerald-700">{{ r.after }}</td>
            </tr>
        </tbody>
    </table>
    <p v-else class="text-xs text-slate-500">No field changes recorded.</p>
</template>
