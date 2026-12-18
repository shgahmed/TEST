<script setup>
import { ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { LogOut, MonitorSmartphone } from 'lucide-vue-next';
import PageHeader from '../../../Components/PageHeader.vue';
import EmptyState from '../../../Components/EmptyState.vue';
import { command } from '../../../lib/command.js';
import { dateTime, relative } from '../../../lib/format.js';

const props = defineProps({ sessions: Array, page: Object });
const busy = ref(false);
async function revoke(id) {
    if (id === 'others' && !window.confirm('Sign out all your other sessions?')) return;
    busy.value = true; await command('post', '/iam/commands/profile/sessions/revoke', { id }); busy.value = false;
}
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="My sessions" subtitle="Devices currently signed in to your account.">
        <button v-if="page.actions.revoke && sessions.length > 1" class="btn-secondary text-red-700" :disabled="busy" @click="revoke('others')"><LogOut class="size-4" /> Sign out other sessions</button>
    </PageHeader>
    <div class="card overflow-x-auto">
        <EmptyState v-if="!sessions.length" :icon="MonitorSmartphone" title="No sessions" />
        <table v-else class="w-full"><thead><tr><th class="th">Device</th><th class="th">IP</th><th class="th">Signed in</th><th class="th">Last activity</th><th class="th"></th></tr></thead>
            <tbody><tr v-for="s in sessions" :key="s.id" class="border-t border-slate-100">
                <td class="td">{{ s.device || 'Unknown device' }}<span v-if="s.current" class="chip ml-2 bg-emerald-50 text-emerald-700">this device</span></td>
                <td class="td font-mono text-xs">{{ s.ip }}</td><td class="td">{{ dateTime(s.authenticated_at) }}</td><td class="td">{{ relative(s.last_seen_at) }}</td>
                <td class="td text-right"><button v-if="page.actions.revoke && !s.current" class="btn-ghost btn-sm text-red-700" :disabled="busy" @click="revoke(s.id)">Sign out</button></td>
            </tr></tbody>
        </table>
    </div>
</template>
