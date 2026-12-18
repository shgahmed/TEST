<script setup>
import { reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { Search, Download, LogIn } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import Pagination from '../../Components/Pagination.vue';
import RangeFilter from '../../Components/RangeFilter.vue';
import EmptyState from '../../Components/EmptyState.vue';
import { command } from '../../lib/command.js';
import { dateTime, humanize } from '../../lib/format.js';

const props = defineProps({ filters: Object, events: Object, page: Object });
const f = reactive({ q: '', event: '', range: '7d', from: '', to: '', ...props.filters });
const eventTypes = ['login_success', 'login_failed', 'logout', 'mfa_failed'];
function apply() { router.get('/iam/audit/login-history', Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true, only: ['events', 'filters'] }); }
const busy = ref(false);
async function exportCsv() { busy.value = true; await command('post', '/iam/commands/login-history/export', { ...f }); busy.value = false; }
const tone = (e) => (e === 'login_success' ? 'bg-emerald-50 text-emerald-700' : e.includes('failed') ? 'bg-red-50 text-red-700' : 'bg-slate-100 text-slate-600');
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Login history" :subtitle="`${props.events.meta.total} events. Failure reasons are shown to administrators only; users see a generic message.`" />
    <div class="card mb-4 flex flex-wrap items-end gap-3 p-4">
        <div class="relative min-w-56 flex-1"><Search class="absolute top-3 left-3 size-4 text-slate-400" /><input v-model="f.q" class="input pl-9" placeholder="User, email or IP" aria-label="Search" @keyup.enter="apply" /></div>
        <select v-model="f.event" class="input w-44" aria-label="Event"><option value="">All events</option><option v-for="e in eventTypes" :key="e" :value="e">{{ humanize(e) }}</option></select>
        <RangeFilter v-model="f" @change="apply" />
        <button class="btn-secondary" @click="apply">Apply</button>
        <button v-if="page.actions.export" class="btn-secondary" :disabled="busy" @click="exportCsv"><Download class="size-4" /> Export CSV</button>
    </div>
    <div class="card overflow-x-auto">
        <EmptyState v-if="!props.events.data.length" :icon="LogIn" title="No sign-in events" />
        <table v-else class="w-full"><thead><tr><th class="th">When</th><th class="th">User</th><th class="th">Event</th><th class="th">Reason</th><th class="th">IP</th><th class="th">Device</th></tr></thead>
            <tbody><tr v-for="e in props.events.data" :key="e.id" class="border-t border-slate-100">
                <td class="td whitespace-nowrap">{{ dateTime(e.created_at) }}</td><td class="td">{{ e.name || 'Unknown account' }}<p v-if="e.email" class="text-xs text-slate-500">{{ e.email }}</p></td>
                <td class="td"><span class="chip" :class="tone(e.event)">{{ humanize(e.event) }}</span></td><td class="td text-slate-600">{{ e.reason ? humanize(e.reason) : '—' }}</td>
                <td class="td font-mono text-xs">{{ e.ip_address }}</td><td class="td text-xs text-slate-500">{{ e.device || '—' }}</td>
            </tr></tbody>
        </table>
        <Pagination :meta="props.events.meta" :only="['events']" />
    </div>
</template>
