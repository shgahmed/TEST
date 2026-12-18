<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { UserPlus, Trash2, Grid3x3 } from 'lucide-vue-next';
import PageHeader from '../../../Components/PageHeader.vue';
import StatusBadge from '../../../Components/StatusBadge.vue';
import Modal from '../../../Components/Modal.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import ScopePicker from '../../../Components/ScopePicker.vue';
import EmptyState from '../../../Components/EmptyState.vue';
import { command } from '../../../lib/command.js';
import { date, dateTime, humanize } from '../../../lib/format.js';

const props = defineProps({ role: Object, members: Array, grants: Array, history: Array, options: Object, page: Object });
const can = props.page.actions;
const tab = ref('members');
const grouped = computed(() => {
    const g = {};
    for (const p of props.grants) (g[`${p.module} › ${p.page}`] ||= []).push(p);
    return g;
});

const busy = ref(false);
const errors = ref({});
const assignOpen = ref(false);
const form = ref({ membership_id: '', scope: [], expires_at: '', reason: '' });
const search = ref('');
const candidates = computed(() => props.options.candidates.filter((c) => !search.value || (c.name + c.email).toLowerCase().includes(search.value.toLowerCase())).slice(0, 50));
async function assign() {
    busy.value = true; errors.value = {};
    const res = await command('post', `/iam/commands/roles/detail/assign/${props.role.id}`, {
        membership_id: form.value.membership_id, reason: form.value.reason, expires_at: form.value.expires_at || null,
        scope: form.value.scope.map((s) => ({ type: s.type, id: s.id, include_descendants: s.include_descendants !== false })),
    });
    busy.value = false;
    if (res.ok) { assignOpen.value = false; form.value = { membership_id: '', scope: [], expires_at: '', reason: '' }; } else errors.value = res.errors;
}
const removing = ref(null);
async function unassign(payload) {
    busy.value = true; errors.value = {};
    const res = await command('post', `/iam/commands/roles/detail/unassign/${removing.value.id}`, payload);
    busy.value = false;
    if (res.ok) removing.value = null; else errors.value = res.errors;
}
</script>

<template>
    <Head :title="role.name" />
    <PageHeader :title="role.name" :subtitle="role.description || role.code">
        <Link v-if="!role.self_service" :href="`/iam/permissions?role=${role.id}`" class="btn-secondary"><Grid3x3 class="size-4" /> Permission matrix</Link>
        <button v-if="can.assign && !role.self_service && role.status === 'active'" class="btn-primary" @click="errors = {}; assignOpen = true"><UserPlus class="size-4" /> Assign users</button>
    </PageHeader>
    <div class="mb-4 flex flex-wrap gap-2"><StatusBadge :status="role.status" /><span v-if="role.protected" class="chip bg-slate-100 text-slate-600">System role — permissions cannot be edited</span><span v-if="role.self_service" class="chip bg-sky-50 text-sky-700">Granted automatically to every user for their own profile</span></div>

    <div class="card">
        <div class="flex gap-1 border-b border-slate-200 px-4" role="tablist">
            <button v-for="[id, label] in [['members', `Members (${members.length})`], ['grants', `Permissions (${grants.length})`], ['history', 'History']]" :key="id" role="tab" :aria-selected="tab === id"
                class="border-b-2 px-4 py-3 text-sm font-medium" :class="tab === id ? 'border-brand text-brand' : 'border-transparent text-slate-500'" @click="tab = id">{{ label }}</button>
        </div>
        <div v-if="tab === 'members'" class="overflow-x-auto">
            <EmptyState v-if="!members.length" title="No members in your scope" />
            <table v-else class="w-full"><thead><tr><th class="th">User</th><th class="th">Status</th><th class="th">Data scope</th><th class="th">Validity</th><th class="th"></th></tr></thead>
                <tbody><tr v-for="m in members" :key="m.id" class="border-t border-slate-100">
                    <td class="td"><Link :href="`/iam/users/${m.membership_id}`" class="font-medium hover:text-brand">{{ m.name }}</Link><p class="text-xs text-slate-500">{{ m.email }}</p></td>
                    <td class="td"><StatusBadge :status="m.status" /></td>
                    <td class="td">{{ m.scope.filter((s) => s.ownership_mode !== 'own').map((s) => s.label).join(', ') || 'Own records only' }}</td>
                    <td class="td text-slate-500">{{ date(m.starts_at) }} → {{ m.expires_at ? date(m.expires_at) : '∞' }}</td>
                    <td class="td text-right"><button v-if="can.unassign && !m.self && !role.self_service" class="btn-ghost btn-sm text-red-700" :aria-label="`Remove ${m.name}`" @click="errors = {}; removing = m"><Trash2 class="size-4" /></button></td>
                </tr></tbody>
            </table>
        </div>
        <div v-else-if="tab === 'grants'" class="p-6">
            <EmptyState v-if="!grants.length" title="No permissions granted" message="Default deny: this role grants nothing until permissions are allowed in the matrix." />
            <div v-for="(items, group) in grouped" :key="group" class="mb-5">
                <h3 class="mb-2 text-sm font-semibold text-slate-700">{{ group }}</h3>
                <div class="flex flex-wrap gap-2"><span v-for="p in items" :key="p.key" class="chip" :class="p.effect === 'deny' ? 'bg-red-50 text-red-700' : 'bg-emerald-50 text-emerald-700'" :title="p.key">{{ p.effect === 'deny' ? 'Deny: ' : '' }}{{ p.label }}</span></div>
            </div>
        </div>
        <div v-else class="p-6">
            <EmptyState v-if="!history.length" title="No history" />
            <ul v-else class="space-y-2 text-sm"><li v-for="h in history" :key="h.id"><span class="font-medium">{{ h.actor_label || 'System' }}</span> · {{ humanize(h.event) }} <span class="text-slate-500">{{ h.subject_label }}</span><span class="block text-xs text-slate-500">{{ dateTime(h.created_at) }}<span v-if="h.reason"> · {{ h.reason }}</span></span></li></ul>
        </div>
    </div>

    <Modal :open="assignOpen" :title="`Assign ${role.name}`" size="lg" @close="assignOpen = false">
        <div class="space-y-4">
            <div><label class="label" for="cand-search">User</label>
                <input id="cand-search" v-model="search" class="input mb-2" placeholder="Search name or email" />
                <select v-model="form.membership_id" class="input" size="6" aria-label="Select user"><option v-for="c in candidates" :key="c.id" :value="c.id">{{ c.name }} — {{ c.email }}</option></select></div>
            <div><span class="label">Data scope</span><ScopePicker v-model="form.scope" :options="options.scope" :error="errors.scope" /></div>
            <div class="grid grid-cols-2 gap-4"><div><label class="label" for="a-exp">Expires (optional)</label><input id="a-exp" v-model="form.expires_at" type="date" class="input" /></div><div><label class="label" for="a-r">Reason *</label><input id="a-r" v-model="form.reason" class="input" /></div></div>
            <p v-for="(m, k) in errors" v-show="k !== 'scope'" :key="k" class="text-sm text-red-600" role="alert">{{ m }}</p>
        </div>
        <template #footer><button class="btn-secondary" @click="assignOpen = false">Cancel</button><button class="btn-primary" :disabled="busy || !form.membership_id || !form.scope.length || form.reason.trim().length < 3" @click="assign">Assign</button></template>
    </Modal>
    <ConfirmDialog :open="!!removing" :title="`Remove ${removing?.name} from ${role.name}`" danger confirm-label="Remove" :busy="busy" :errors="errors" @close="removing = null" @confirm="unassign" />
</template>
