<script setup>
import { reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { Search, Download, ChevronDown, ChevronRight, ScrollText } from 'lucide-vue-next';
import Pagination from './Pagination.vue';
import RangeFilter from './RangeFilter.vue';
import DiffView from './DiffView.vue';
import EmptyState from './EmptyState.vue';
import { command } from '../lib/command.js';
import { dateTime, humanize } from '../lib/format.js';

/** Shared, read-only audit log viewer used by Audit Logs and Permission History. */
const props = defineProps({ url: String, exportUrl: String, canExport: Boolean, filters: Object, logs: Object, options: Object });
const f = reactive({ q: '', module: '', action: '', outcome: '', range: '7d', from: '', to: '', ...props.filters });
function apply() {
    const params = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '' && v != null));
    router.get(props.url, params, { preserveState: true, preserveScroll: true, only: ['logs', 'filters'] });
}
const open = ref({});
const exporting = ref(false);
async function exportCsv() {
    exporting.value = true;
    await command('post', props.exportUrl, { ...f });
    exporting.value = false;
}
const outcome = { success: 'bg-emerald-50 text-emerald-700', denied: 'bg-red-50 text-red-700', failed: 'bg-amber-50 text-amber-800' };
</script>

<template>
    <div class="card mb-4 flex flex-wrap items-end gap-3 p-4">
        <div class="relative min-w-56 flex-1"><Search class="absolute top-3 left-3 size-4 text-slate-400" /><input v-model="f.q" class="input pl-9" placeholder="Actor, subject, event or correlation id" aria-label="Search audit" @keyup.enter="apply" /></div>
        <select v-model="f.module" class="input w-40" aria-label="Module"><option value="">All modules</option><option v-for="m in options.modules" :key="m">{{ m }}</option></select>
        <select v-model="f.action" class="input w-40" aria-label="Action"><option value="">All actions</option><option v-for="a in options.actions" :key="a">{{ a }}</option></select>
        <select v-model="f.outcome" class="input w-36" aria-label="Outcome"><option value="">All outcomes</option><option value="success">Success</option><option value="denied">Denied</option><option value="failed">Failed</option></select>
        <RangeFilter v-model="f" @change="apply" />
        <button class="btn-secondary" @click="apply">Apply</button>
        <button v-if="canExport" class="btn-secondary" :disabled="exporting" @click="exportCsv"><Download class="size-4" /> Export CSV</button>
    </div>
    <div class="card overflow-x-auto">
        <EmptyState v-if="!logs.data.length" :icon="ScrollText" title="No audit records for these filters" />
        <table v-else class="w-full">
            <thead><tr><th class="th w-8"></th><th class="th">When</th><th class="th">Actor</th><th class="th">Event</th><th class="th">Subject</th><th class="th">Outcome</th><th class="th">IP</th></tr></thead>
            <tbody>
                <template v-for="l in logs.data" :key="l.id">
                    <tr class="cursor-pointer border-t border-slate-100 hover:bg-slate-50" @click="open[l.id] = !open[l.id]">
                        <td class="td"><button :aria-expanded="!!open[l.id]" :aria-label="`Details for record ${l.id}`" @click.stop="open[l.id] = !open[l.id]"><component :is="open[l.id] ? ChevronDown : ChevronRight" class="size-4 text-slate-400" /></button></td>
                        <td class="td whitespace-nowrap">{{ dateTime(l.created_at) }}</td><td class="td">{{ l.actor_label || 'System' }}</td>
                        <td class="td"><p class="font-medium">{{ humanize(l.event) }}</p><p class="text-xs text-slate-500">{{ l.module }} › {{ l.page }}</p></td>
                        <td class="td">{{ l.subject_label || '—' }}</td><td class="td"><span class="chip" :class="outcome[l.outcome]">{{ l.outcome }}</span></td><td class="td font-mono text-xs">{{ l.ip_address || '—' }}</td>
                    </tr>
                    <tr v-if="open[l.id]" class="bg-slate-50"><td></td><td colspan="6" class="px-4 py-3 text-sm">
                        <p v-if="l.reason" class="mb-2"><span class="text-slate-500">Reason:</span> {{ l.reason }}</p>
                        <DiffView v-if="l.before || l.after" :before="l.before" :after="l.after" />
                        <p class="mt-2 text-xs text-slate-500">Record #{{ l.id }} · correlation {{ l.correlation_id }} · {{ l.device || 'unknown device' }}</p>
                    </td></tr>
                </template>
            </tbody>
        </table>
        <Pagination :meta="logs.meta" :only="['logs']" />
    </div>
</template>
