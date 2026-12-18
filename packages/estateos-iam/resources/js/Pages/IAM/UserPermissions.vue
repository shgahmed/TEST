<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus, Search, XCircle } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import Modal from '../../Components/Modal.vue';
import ConfirmDialog from '../../Components/ConfirmDialog.vue';
import ScopePicker from '../../Components/ScopePicker.vue';
import EmptyState from '../../Components/EmptyState.vue';
import TypeBadge from '../../Components/TypeBadge.vue';
import { command } from '../../lib/command.js';
import { date } from '../../lib/format.js';

const props = defineProps({ membership: Object, grants: Array, effective: Array, users: Array, catalog: Array, options: Object, page: Object });
const canEdit = computed(() => props.page.actions.configure && props.membership && !props.membership.self);
const pick = ref(props.membership?.id || '');
const userQ = ref('');
const userOptions = computed(() => props.users.filter((u) => !userQ.value || (u.name + u.email).toLowerCase().includes(userQ.value.toLowerCase())).slice(0, 100));
function load() { if (pick.value) router.get('/iam/user-permissions', { user: pick.value }); }

const effQ = ref('');
const effRows = computed(() => props.effective.filter((e) => !effQ.value || e.key.includes(effQ.value.toLowerCase())));

const busy = ref(false);
const errors = ref({});
const open = ref(false);
const form = ref({});
function start() { errors.value = {}; form.value = { key: '', effect: 'allow', scope: [], expires_at: '', reason: '' }; open.value = true; }
async function grant() {
    busy.value = true; errors.value = {};
    const f = form.value;
    const res = await command('post', '/iam/commands/user-permissions/configure', {
        operation: 'grant', membership_id: props.membership.id, key: f.key, effect: f.effect, reason: f.reason,
        expires_at: f.expires_at || null, scope: f.scope.length ? f.scope.map((s) => ({ type: s.type, id: s.id, include_descendants: s.include_descendants !== false })) : null,
    });
    busy.value = false;
    if (res.ok) open.value = false; else errors.value = res.errors;
}
const revoking = ref(null);
async function revoke(payload) {
    busy.value = true; errors.value = {};
    const res = await command('post', '/iam/commands/user-permissions/configure', { operation: 'revoke', grant_id: revoking.value.id, ...payload });
    busy.value = false;
    if (res.ok) revoking.value = null; else errors.value = res.errors;
}
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="User permissions" subtitle="Time-bound exceptions for one user, plus an explanation of their effective access.">
        <button v-if="canEdit" class="btn-primary" @click="start"><Plus class="size-4" /> Add exception</button>
    </PageHeader>
    <div class="card mb-6 flex flex-wrap items-end gap-3 p-4">
        <div class="min-w-60 flex-1"><label class="label" for="up-q">Find user</label><input id="up-q" v-model="userQ" class="input" placeholder="Name or email" /></div>
        <select v-model="pick" class="input max-w-md flex-1" aria-label="User"><option value="" disabled>Select a user</option><option v-for="u in userOptions" :key="u.id" :value="u.id">{{ u.name }} — {{ u.email }}</option></select>
        <button class="btn-secondary" :disabled="!pick" @click="load">Load</button>
    </div>

    <EmptyState v-if="!membership" title="Select a user" message="Choose a user to see their direct grants and explain their effective permissions." />
    <template v-else>
        <div class="mb-4 flex items-center gap-3"><Link :href="`/iam/users/${membership.id}`" class="text-lg font-semibold hover:text-brand">{{ membership.name }}</Link><TypeBadge :type="membership.user_type" /><span class="text-sm text-slate-500">{{ membership.email }}</span>
            <span v-if="membership.self" class="chip bg-slate-100 text-slate-600">You cannot change your own exceptions</span></div>
        <div class="card mb-6 overflow-x-auto">
            <h2 class="border-b border-slate-100 px-5 py-3 font-semibold">Direct grants</h2>
            <EmptyState v-if="!grants.length" title="No exceptions" />
            <table v-else class="w-full"><thead><tr><th class="th">Permission</th><th class="th">Effect</th><th class="th">Scope</th><th class="th">Expires</th><th class="th">Reason</th><th class="th"></th></tr></thead>
                <tbody><tr v-for="g in grants" :key="g.id" class="border-t border-slate-100" :class="g.revoked_at ? 'opacity-50' : ''">
                    <td class="td font-mono text-xs">{{ g.key }}</td><td class="td"><span class="chip" :class="g.effect === 'deny' ? 'bg-red-50 text-red-700' : 'bg-emerald-50 text-emerald-700'">{{ g.effect }}</span></td>
                    <td class="td">{{ g.scope.map((s) => s.label).join(', ') }}</td><td class="td">{{ g.revoked_at ? 'revoked' : g.expires_at ? date(g.expires_at) : '—' }}</td><td class="td text-slate-500">{{ g.reason }}</td>
                    <td class="td text-right"><button v-if="canEdit && !g.revoked_at" class="btn-ghost btn-sm text-red-700" :aria-label="`Revoke ${g.key}`" @click="errors = {}; revoking = g"><XCircle class="size-4" /></button></td>
                </tr></tbody>
            </table>
        </div>
        <div class="card overflow-x-auto">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-3"><h2 class="font-semibold">Effective permissions ({{ effective.length }})</h2>
                <div class="relative"><Search class="absolute top-3 left-3 size-4 text-slate-400" /><input v-model="effQ" class="input w-64 pl-9" placeholder="Filter keys" aria-label="Filter effective permissions" /></div></div>
            <table class="w-full"><thead><tr><th class="th">Permission</th><th class="th">Result</th><th class="th">Why</th></tr></thead>
                <tbody><tr v-for="e in effRows" :key="e.key" class="border-t border-slate-100"><td class="td font-mono text-xs">{{ e.key }}</td>
                    <td class="td"><span class="chip" :class="e.result === 'denied' ? 'bg-red-50 text-red-700' : 'bg-emerald-50 text-emerald-700'">{{ e.result }}</span><span v-if="e.conditional" class="chip ml-1 bg-amber-50 text-amber-700">conditional</span></td>
                    <td class="td text-sm text-slate-600">{{ e.reason }}</td></tr></tbody>
            </table>
        </div>
    </template>

    <Modal :open="open" title="Add permission exception" size="lg" @close="open = false">
        <div class="space-y-4">
            <div><label class="label" for="g-key">Permission *</label><select id="g-key" v-model="form.key" class="input"><option value="" disabled>Select</option><option v-for="p in catalog" :key="p.key" :value="p.key">{{ p.key }} — {{ p.label }}</option></select></div>
            <div class="flex gap-4 text-sm"><label class="flex items-center gap-2"><input v-model="form.effect" type="radio" value="allow" /> Allow</label><label class="flex items-center gap-2"><input v-model="form.effect" type="radio" value="deny" /> Deny (overrides roles)</label></div>
            <div><span class="label">Scope (empty = entire organization)</span><ScopePicker v-model="form.scope" :options="options.scope" /></div>
            <div class="grid grid-cols-2 gap-4"><div><label class="label" for="g-exp">Expires</label><input id="g-exp" v-model="form.expires_at" type="datetime-local" class="input" /></div><div><label class="label" for="g-r">Reason *</label><input id="g-r" v-model="form.reason" class="input" /></div></div>
            <p v-for="(m, k) in errors" :key="k" class="text-sm text-red-600" role="alert">{{ m }}</p>
        </div>
        <template #footer><button class="btn-secondary" @click="open = false">Cancel</button><button class="btn-primary" :disabled="busy || !form.key || form.reason?.trim().length < 3" @click="grant">Save exception</button></template>
    </Modal>
    <ConfirmDialog :open="!!revoking" :title="`Revoke ${revoking?.key}`" danger confirm-label="Revoke" :busy="busy" :errors="errors" @close="revoking = null" @confirm="revoke" />
</template>
