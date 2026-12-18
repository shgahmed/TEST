<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Search, LogOut, MonitorSmartphone } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import Pagination from '../../Components/Pagination.vue';
import ConfirmDialog from '../../Components/ConfirmDialog.vue';
import EmptyState from '../../Components/EmptyState.vue';
import TypeBadge from '../../Components/TypeBadge.vue';
import { command } from '../../lib/command.js';
import { dateTime, relative } from '../../lib/format.js';

const props = defineProps({ filters: Object, sessions: Object, page: Object });
const q = ref(props.filters.q || '');
function search() { router.get('/iam/sessions', { q: q.value }, { preserveState: true, only: ['sessions', 'filters'] }); }
const target = ref(null);
const busy = ref(false);
const errors = ref({});
async function revoke(payload) {
    busy.value = true; errors.value = {};
    const res = await command('post', `/iam/commands/sessions/revoke/${target.value.id}`, payload);
    busy.value = false;
    if (res.ok) target.value = null; else errors.value = res.errors;
}
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Active sessions" :subtitle="`${sessions.meta.total} live session(s) for users in your scope. Session identifiers are stored hashed.`" />
    <div class="card mb-4 flex gap-3 p-4"><div class="relative flex-1"><Search class="absolute top-3 left-3 size-4 text-slate-400" /><input v-model="q" class="input pl-9" placeholder="Search user, email or IP" aria-label="Search sessions" @keyup.enter="search" /></div><button class="btn-secondary" @click="search">Search</button></div>
    <div class="card overflow-x-auto">
        <EmptyState v-if="!sessions.data.length" :icon="MonitorSmartphone" title="No active sessions" />
        <table v-else class="w-full"><thead><tr><th class="th">User</th><th class="th">Device</th><th class="th">IP</th><th class="th">Signed in</th><th class="th">Last activity</th><th class="th"></th></tr></thead>
            <tbody><tr v-for="s in sessions.data" :key="s.id" class="border-t border-slate-100">
                <td class="td"><Link :href="`/iam/users/${s.membership_id}`" class="font-medium hover:text-brand">{{ s.name }}</Link> <TypeBadge :type="s.user_type" /><p class="text-xs text-slate-500">{{ s.email }}</p></td>
                <td class="td">{{ s.device || 'Unknown' }}<span v-if="s.current" class="chip ml-2 bg-emerald-50 text-emerald-700">this session</span></td>
                <td class="td font-mono text-xs">{{ s.ip }}</td><td class="td">{{ dateTime(s.authenticated_at) }}</td><td class="td">{{ relative(s.last_seen_at) }}</td>
                <td class="td text-right"><button v-if="page.actions.revoke && !s.current" class="btn-ghost btn-sm text-red-700" :aria-label="`Revoke session of ${s.name}`" @click="errors = {}; target = s"><LogOut class="size-4" /> Revoke</button></td>
            </tr></tbody>
        </table>
        <Pagination :meta="sessions.meta" :only="['sessions']" />
    </div>
    <ConfirmDialog :open="!!target" :title="`Revoke session of ${target?.name}`" message="The device is signed out on its next request." reason="optional" danger confirm-label="Revoke" :busy="busy" :errors="errors" @close="target = null" @confirm="revoke" />
</template>
