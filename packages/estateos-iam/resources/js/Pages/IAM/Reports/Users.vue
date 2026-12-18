<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Search, Download } from 'lucide-vue-next';
import { command } from '../../../lib/command.js';
import PageHeader from '../../../Components/PageHeader.vue';
import EmptyState from '../../../Components/EmptyState.vue';
import StatusBadge from '../../../Components/StatusBadge.vue';
import TypeBadge from '../../../Components/TypeBadge.vue';

const props = defineProps({ users: Array, selected: Object, rows: Array, page: Object });
const pick = ref(props.selected?.id || '');
const q = ref('');
const keyQ = ref('');
const list = computed(() => props.users.filter((u) => !q.value || (u.name + u.email).toLowerCase().includes(q.value.toLowerCase())).slice(0, 100));
const visible = computed(() => props.rows.filter((r) => !keyQ.value || r.key.includes(keyQ.value.toLowerCase())));
const busy = ref(false);
async function exportCsv() { busy.value = true; await command('post', '/iam/commands/reports/users/export', { user: props.selected.id }); busy.value = false; }
const tone = { allowed: 'bg-emerald-50 text-emerald-700', denied: 'bg-red-50 text-red-700', inactive: 'bg-slate-100 text-slate-600' };
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="User access report" subtitle="Effective permissions for one user, with the role or exception that grants each and the data scope it applies to." />
    <div class="card mb-6 flex flex-wrap items-end gap-3 p-4">
        <div class="min-w-60 flex-1"><label class="label" for="ru-q">Find user</label><input id="ru-q" v-model="q" class="input" placeholder="Name or email" /></div>
        <select v-model="pick" class="input max-w-md flex-1" aria-label="User"><option value="" disabled>Select a user</option><option v-for="u in list" :key="u.id" :value="u.id">{{ u.name }} — {{ u.email }}</option></select>
        <button class="btn-primary" :disabled="!pick" @click="router.get('/iam/reports/users', { user: pick })">Run report</button>
    </div>
    <EmptyState v-if="!selected" title="Select a user to run the report" />
    <template v-else>
        <div class="mb-4 flex flex-wrap items-center gap-3"><Link :href="`/iam/users/${selected.id}`" class="text-lg font-semibold hover:text-brand">{{ selected.name }}</Link><TypeBadge :type="selected.user_type" /><StatusBadge :status="selected.status" />
            <span class="text-sm text-slate-500">{{ rows.filter((r) => r.result === 'allowed').length }} allowed · {{ rows.filter((r) => r.result === 'denied').length }} denied</span>
            <button v-if="page.actions.export" class="btn-secondary btn-sm ml-auto" :disabled="busy" @click="exportCsv"><Download class="size-4" /> Export CSV</button>
            <div class="relative"><Search class="absolute top-3 left-3 size-4 text-slate-400" /><input v-model="keyQ" class="input w-64 pl-9" placeholder="Filter keys" aria-label="Filter permissions" /></div></div>
        <p v-if="selected.status !== 'active'" class="mb-4 rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-800">The account is {{ selected.status }}, so none of these permissions currently apply.</p>
        <div class="card overflow-x-auto">
            <table class="w-full"><thead><tr><th class="th">Permission</th><th class="th">Result</th><th class="th">Granted by</th><th class="th">Scope</th></tr></thead>
                <tbody><tr v-for="r in visible" :key="r.key" class="border-t border-slate-100">
                    <td class="td font-mono text-xs">{{ r.key }}</td><td class="td"><span class="chip" :class="tone[r.result]">{{ r.result }}</span><span v-if="r.conditional" class="chip ml-1 bg-amber-50 text-amber-700">conditional</span></td>
                    <td class="td text-sm">{{ r.sources.join('; ') }}</td><td class="td text-sm">{{ r.scope.join(', ') }}</td>
                </tr></tbody>
            </table>
            <EmptyState v-if="!visible.length" title="No permissions" message="Default deny: this user has no effective permissions." />
        </div>
    </template>
</template>
