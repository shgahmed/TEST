<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus, Copy, Archive, Pencil, GitCompare, Shield, Search } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import StatusBadge from '../../Components/StatusBadge.vue';
import Modal from '../../Components/Modal.vue';
import ConfirmDialog from '../../Components/ConfirmDialog.vue';
import EmptyState from '../../Components/EmptyState.vue';
import { command } from '../../lib/command.js';
import { relative } from '../../lib/format.js';

const props = defineProps({ filters: Object, roles: Array, compare: Object, catalogSize: Number, page: Object });
const can = props.page.actions;
const f = reactive({ q: props.filters.q || '', status: props.filters.status || 'active' });
function apply() { router.get('/iam/roles', f, { preserveState: true, preserveScroll: true, only: ['roles', 'filters'] }); }

const busy = ref(false);
const errors = ref({});
const editor = ref(null); // { mode: create|edit|clone, role, name, code, description, status, reason }
function open(mode, role = null) {
    errors.value = {};
    editor.value = { mode, role, name: mode === 'clone' ? `${role.name} (copy)` : role?.name || '', code: '', description: role?.description || '', status: role?.status || 'active', reason: '' };
}
async function save() {
    const e = editor.value;
    busy.value = true; errors.value = {};
    let res;
    if (e.mode === 'create') res = await command('post', '/iam/commands/roles/create', { name: e.name, code: e.code || null, description: e.description || null });
    else if (e.mode === 'clone') res = await command('post', `/iam/commands/roles/clone/${e.role.id}`, { name: e.name, code: e.code || null });
    else res = await command('patch', `/iam/commands/roles/edit/${e.role.id}`, { name: e.name, description: e.description || null, status: e.status, version: e.role.version, reason: e.reason || null });
    busy.value = false;
    if (res.ok) editor.value = null; else errors.value = res.errors;
}
const archiving = ref(null);
async function archive(payload) {
    busy.value = true; errors.value = {};
    const res = await command('post', `/iam/commands/roles/archive/${archiving.value.id}`, payload);
    busy.value = false;
    if (res.ok) archiving.value = null; else errors.value = res.errors;
}

const cmp = reactive({ a: props.compare?.a.id || '', b: props.compare?.b.id || '', onlyDiff: true });
function runCompare() { router.get('/iam/roles', { ...f, compare_a: cmp.a, compare_b: cmp.b }, { preserveState: true, preserveScroll: true, only: ['compare'] }); }
const cmpRows = computed(() => (props.compare?.rows || []).filter((r) => !cmp.onlyDiff || !r.same));
const cell = (v) => (v === 'allow' ? 'bg-emerald-50 text-emerald-700' : v === 'deny' ? 'bg-red-50 text-red-700' : 'text-slate-400');
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Roles" :subtitle="`Reusable bundles of permissions. ${catalogSize} permissions in the catalog.`">
        <button v-if="can.create" class="btn-primary" @click="open('create')"><Plus class="size-4" /> New role</button>
    </PageHeader>

    <div class="card mb-6 flex flex-wrap items-end gap-3 p-4">
        <div class="relative min-w-60 flex-1"><Search class="absolute top-3 left-3 size-4 text-slate-400" /><input v-model="f.q" class="input pl-9" placeholder="Search roles" aria-label="Search roles" @keyup.enter="apply" /></div>
        <select v-model="f.status" class="input w-40" aria-label="Status" @change="apply"><option value="active">Active</option><option value="inactive">Inactive</option><option value="archived">Archived</option><option value="all">All</option></select>
        <button class="btn-secondary" @click="apply">Apply</button>
    </div>

    <div class="card overflow-x-auto">
        <EmptyState v-if="!roles.length" :icon="Shield" title="No roles match" />
        <table v-else class="w-full">
            <thead><tr><th class="th">Role</th><th class="th">Permissions</th><th class="th">Active members</th><th class="th">Status</th><th class="th">Updated</th><th class="th"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
                <tr v-for="r in roles" :key="r.id" class="border-t border-slate-100 hover:bg-slate-50">
                    <td class="td"><Link :href="`/iam/roles/${r.id}`" class="font-medium text-slate-900 hover:text-brand">{{ r.name }}</Link>
                        <span v-if="r.protected" class="chip ml-2 bg-slate-100 text-slate-600">System</span>
                        <p class="text-xs text-slate-500">{{ r.description || r.code }}</p></td>
                    <td class="td">{{ r.grants }}</td><td class="td">{{ r.members }}</td>
                    <td class="td"><StatusBadge :status="r.status" /></td><td class="td text-slate-500">{{ relative(r.updated_at) }}</td>
                    <td class="td whitespace-nowrap text-right">
                        <button v-if="can.edit && !r.protected && r.status !== 'archived'" class="btn-ghost btn-sm" :aria-label="`Edit ${r.name}`" @click="open('edit', r)"><Pencil class="size-4" /></button>
                        <button v-if="can.clone" class="btn-ghost btn-sm" :aria-label="`Clone ${r.name}`" @click="open('clone', r)"><Copy class="size-4" /></button>
                        <button v-if="can.archive && !r.protected && r.status !== 'archived'" class="btn-ghost btn-sm text-red-700" :aria-label="`Archive ${r.name}`" @click="errors = {}; archiving = r"><Archive class="size-4" /></button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <section v-if="can.compare" class="card mt-6 p-5">
        <h2 class="mb-3 flex items-center gap-2 font-semibold text-slate-800"><GitCompare class="size-5" /> Compare roles</h2>
        <div class="flex flex-wrap items-end gap-3">
            <select v-model="cmp.a" class="input w-60" aria-label="First role"><option value="" disabled>First role</option><option v-for="r in roles" :key="r.id" :value="r.id">{{ r.name }}</option></select>
            <select v-model="cmp.b" class="input w-60" aria-label="Second role"><option value="" disabled>Second role</option><option v-for="r in roles" :key="r.id" :value="r.id">{{ r.name }}</option></select>
            <button class="btn-secondary" :disabled="!cmp.a || !cmp.b || cmp.a === cmp.b" @click="runCompare">Compare</button>
            <label class="flex items-center gap-2 text-sm"><input v-model="cmp.onlyDiff" type="checkbox" /> Differences only</label>
        </div>
        <div v-if="compare" class="mt-4 max-h-96 overflow-auto">
            <table class="w-full text-sm"><thead class="sticky top-0 bg-white"><tr><th class="th">Permission</th><th class="th">{{ compare.a.name }}</th><th class="th">{{ compare.b.name }}</th></tr></thead>
                <tbody><tr v-for="row in cmpRows" :key="row.key" class="border-t border-slate-100"><td class="td font-mono text-xs">{{ row.key }}</td><td class="td"><span class="chip" :class="cell(row.a)">{{ row.a || '—' }}</span></td><td class="td"><span class="chip" :class="cell(row.b)">{{ row.b || '—' }}</span></td></tr></tbody>
            </table>
            <p v-if="!cmpRows.length" class="py-4 text-sm text-slate-500">These roles grant identical permissions.</p>
        </div>
    </section>

    <Modal :open="!!editor" :title="editor ? { create: 'New role', edit: `Edit ${editor.role?.name}`, clone: `Clone ${editor.role?.name}` }[editor.mode] : ''" @close="editor = null">
        <div v-if="editor" class="space-y-4">
            <div><label class="label" for="r-name">Name *</label><input id="r-name" v-model="editor.name" class="input" maxlength="120" /><p v-if="errors.name" class="mt-1 text-xs text-red-600">{{ errors.name }}</p></div>
            <div v-if="editor.mode !== 'edit'"><label class="label" for="r-code">Code (optional)</label><input id="r-code" v-model="editor.code" class="input font-mono" placeholder="lowercase_with_underscores" /><p v-if="errors.code" class="mt-1 text-xs text-red-600">{{ errors.code }}</p></div>
            <div v-if="editor.mode !== 'clone'"><label class="label" for="r-desc">Description</label><textarea id="r-desc" v-model="editor.description" rows="2" class="input h-auto py-2" maxlength="500"></textarea></div>
            <template v-if="editor.mode === 'edit'">
                <div><label class="label" for="r-status">Status</label><select id="r-status" v-model="editor.status" class="input"><option value="active">Active</option><option value="inactive">Inactive (grants stop applying)</option></select></div>
                <div><label class="label" for="r-reason">Reason</label><input id="r-reason" v-model="editor.reason" class="input" maxlength="500" /></div>
            </template>
            <p v-if="editor.mode === 'clone'" class="text-sm text-slate-500">Permissions and field rules are copied. Members are not.</p>
            <p v-for="(m, k) in errors" v-show="!['name', 'code'].includes(k)" :key="k" class="text-sm text-red-600" role="alert">{{ m }}</p>
        </div>
        <template #footer><button class="btn-secondary" @click="editor = null">Cancel</button><button class="btn-primary" :disabled="busy || !editor?.name.trim()" @click="save">{{ busy ? 'Saving…' : 'Save' }}</button></template>
    </Modal>
    <ConfirmDialog :open="!!archiving" :title="`Archive ${archiving?.name}`" message="Active assignments of this role are revoked and it can no longer be assigned." danger confirm-label="Archive" :busy="busy" :errors="errors" @close="archiving = null" @confirm="archive" />
</template>
