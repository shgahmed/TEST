<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Pencil, X, Info } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import Modal from '../../Components/Modal.vue';
import ConfirmDialog from '../../Components/ConfirmDialog.vue';
import ScopePicker from '../../Components/ScopePicker.vue';
import EmptyState from '../../Components/EmptyState.vue';
import { command } from '../../lib/command.js';
import { date, humanize } from '../../lib/format.js';

const props = defineProps({ users: Array, selected: Object, assignments: Array, options: Object, dimensions: Object, page: Object });
const can = props.page.actions;
const pick = ref(props.selected?.id || '');
const q = ref('');
const list = computed(() => props.users.filter((u) => !q.value || (u.name + u.email).toLowerCase().includes(q.value.toLowerCase())).slice(0, 100));
const readOnly = computed(() => props.selected?.self);

const busy = ref(false);
const errors = ref({});
const editing = ref(null);
const entries = ref([]);
const reason = ref('');
function edit(a) {
    errors.value = {}; reason.value = '';
    entries.value = a.scope.filter((s) => s.ownership_mode !== 'own').map((s) => ({ type: s.type, id: s.id, name: s.label, include_descendants: s.include_descendants }));
    editing.value = a;
}
async function save() {
    busy.value = true; errors.value = {};
    const res = await command('post', `/iam/commands/data-access/assign/${editing.value.id}`, { reason: reason.value, scope: entries.value.map((s) => ({ type: s.type, id: s.id, include_descendants: s.include_descendants !== false })) });
    busy.value = false;
    if (res.ok) editing.value = null; else errors.value = res.errors;
}
const removing = ref(null);
async function revoke(payload) {
    busy.value = true; errors.value = {};
    const res = await command('post', `/iam/commands/data-access/revoke/${removing.value.a.id}`, { type: removing.value.s.type, id: removing.value.s.id, ...payload });
    busy.value = false;
    if (res.ok) removing.value = null; else errors.value = res.errors;
}
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Data access" subtitle="Where each role applies. Access to a parent includes its children unless narrowed. No scope means no data." />
    <div class="mb-4 flex items-start gap-2 rounded-lg bg-slate-50 px-4 py-3 text-sm text-slate-600"><Info class="mt-0.5 size-4 shrink-0" />
        <span>Dimensions provided by this application: <strong>{{ dimensions.supported.map(humanize).join(', ') }}</strong>.
            <template v-if="dimensions.not_provided_by_host.length"> Not provided by the host hierarchy (unavailable): {{ dimensions.not_provided_by_host.map(humanize).join(', ') }}.</template></span></div>

    <div class="card mb-6 flex flex-wrap items-end gap-3 p-4">
        <div class="min-w-60 flex-1"><label class="label" for="da-q">Find user</label><input id="da-q" v-model="q" class="input" placeholder="Name or email" /></div>
        <select v-model="pick" class="input max-w-md flex-1" aria-label="User"><option value="" disabled>Select a user</option><option v-for="u in list" :key="u.id" :value="u.id">{{ u.name }} — {{ u.email }}</option></select>
        <button class="btn-secondary" :disabled="!pick" @click="router.get('/iam/data-access', { user: pick })">Load</button>
    </div>

    <EmptyState v-if="!selected" title="Select a user" message="Pick a user to review and change the data scope of each of their roles." />
    <template v-else>
        <div class="mb-3 flex items-center gap-3"><Link :href="`/iam/users/${selected.id}`" class="text-lg font-semibold hover:text-brand">{{ selected.name }}</Link><span class="text-sm text-slate-500">{{ selected.email }}</span>
            <span v-if="readOnly" class="chip bg-slate-100 text-slate-600">You cannot change your own data access</span></div>
        <EmptyState v-if="!assignments.length" title="No active role assignments" />
        <div v-for="a in assignments" :key="a.id" class="card mb-4 p-5">
            <div class="mb-3 flex items-center justify-between"><div><h3 class="font-semibold">{{ a.role }}</h3><p v-if="a.expires_at" class="text-xs text-slate-500">Expires {{ date(a.expires_at) }}</p></div>
                <button v-if="can.assign && !readOnly" class="btn-secondary btn-sm" @click="edit(a)"><Pencil class="size-4" /> Change scope</button></div>
            <div class="flex flex-wrap gap-2">
                <span v-for="s in a.scope" :key="s.type + s.id" class="chip bg-indigo-50 text-indigo-700">
                    <span class="text-[10px] uppercase opacity-70">{{ s.ownership_mode === 'own' ? 'own' : s.type }}</span> {{ s.label }}<span v-if="s.include_descendants && s.type !== 'organization'" class="opacity-60"> + children</span>
                    <button v-if="can.revoke && !readOnly && a.scope.length > 1" class="ml-1 rounded hover:bg-indigo-100" :aria-label="`Remove ${s.label}`" @click="errors = {}; removing = { a, s }"><X class="size-3" /></button>
                </span>
            </div>
        </div>
    </template>

    <Modal :open="!!editing" :title="`Data scope: ${editing?.role}`" size="lg" @close="editing = null">
        <ScopePicker v-model="entries" :options="options.scope" :error="errors.scope" />
        <label class="label mt-4" for="da-r">Reason *</label><input id="da-r" v-model="reason" class="input" maxlength="500" />
        <p v-for="(m, k) in errors" v-show="k !== 'scope'" :key="k" class="mt-2 text-sm text-red-600" role="alert">{{ m }}</p>
        <template #footer><button class="btn-secondary" @click="editing = null">Cancel</button><button class="btn-primary" :disabled="busy || !entries.length || reason.trim().length < 3" @click="save">Save scope</button></template>
    </Modal>
    <ConfirmDialog :open="!!removing" :title="`Remove ${removing?.s.label} from ${removing?.a.role}`" danger confirm-label="Remove" :busy="busy" :errors="errors" @close="removing = null" @confirm="revoke" />
</template>
