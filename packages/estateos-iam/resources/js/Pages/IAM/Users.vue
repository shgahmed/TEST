<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { UserPlus, Search, Filter, Download, Upload, ArrowUpDown, ShieldCheck, ShieldOff, Users as UsersIcon, X } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import StatusBadge from '../../Components/StatusBadge.vue';
import TypeBadge from '../../Components/TypeBadge.vue';
import Pagination from '../../Components/Pagination.vue';
import EmptyState from '../../Components/EmptyState.vue';
import ConfirmDialog from '../../Components/ConfirmDialog.vue';
import Modal from '../../Components/Modal.vue';
import ScopePicker from '../../Components/ScopePicker.vue';
import { date, relative, initials, uuid } from '../../lib/format.js';
import { command } from '../../lib/command.js';

const props = defineProps({ filters: Object, users: Object, options: Object, can: Object, deferred: Object, page: Object });

const f = reactive({ q: '', status: '', type: '', role_id: '', location: '', mfa: '', last_login: '', expiry: '', sort: 'name', dir: 'asc', per_page: 25, ...props.filters });
const showMore = ref(!!(props.filters.mfa || props.filters.last_login || props.filters.expiry || props.filters.location));
let timer;
function apply(immediate = false) {
    clearTimeout(timer);
    timer = setTimeout(() => {
        const params = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '' && v !== null && v !== undefined));
        router.get('/iam/users', params, { preserveState: true, preserveScroll: true, replace: true, only: ['users', 'filters'] });
    }, immediate ? 0 : 300);
}
watch(() => f.q, () => apply());
function sortBy(col) {
    f.dir = f.sort === col && f.dir === 'asc' ? 'desc' : 'asc';
    f.sort = col;
    apply(true);
}
function reset() {
    Object.assign(f, { q: '', status: '', type: '', role_id: '', location: '', mfa: '', last_login: '', expiry: '', sort: 'name', dir: 'asc' });
    apply(true);
}
const activeFilters = computed(() => ['status', 'type', 'role_id', 'location', 'mfa', 'last_login', 'expiry'].filter((k) => f[k]).length);

// Selection (visible page only)
const selected = ref([]);
watch(() => props.users.data, () => (selected.value = []));
const allSelected = computed(() => props.users.data.length > 0 && selected.value.length === props.users.data.length);
const someSelected = computed(() => selected.value.length > 0 && !allSelected.value);
function toggleAll(e) {
    selected.value = e.target.checked ? props.users.data.map((u) => u.id) : [];
}

// Bulk status
const bulk = reactive({ open: false, action: 'deactivate', busy: false, errors: {} });
function openBulk(action) {
    Object.assign(bulk, { open: true, action, errors: {} });
}
async function runBulk({ reason }) {
    bulk.busy = true;
    const r = await command('post', '/iam/commands/users/bulk-status', { ids: selected.value, action: bulk.action, reason, idempotency_key: uuid() }, { onError: (e) => (bulk.errors = e) });
    bulk.busy = false;
    if (r.ok) bulk.open = false;
}

// Bulk assign
const assign = reactive({ open: false, role_id: '', scope: [], expires_at: '', reason: '', busy: false, errors: {} });
async function runAssign() {
    assign.busy = true;
    const r = await command('post', '/iam/commands/users/bulk-assign', {
        ids: selected.value, role_id: assign.role_id, scope: assign.scope.map(({ type, id, include_descendants }) => ({ type, id, include_descendants })),
        expires_at: assign.expires_at || null, reason: assign.reason, idempotency_key: uuid(),
    }, { onError: (e) => (assign.errors = e) });
    assign.busy = false;
    if (r.ok) Object.assign(assign, { open: false, role_id: '', scope: [], reason: '' });
}

function exportCsv() {
    const params = Object.fromEntries(Object.entries(f).filter(([k, v]) => v !== '' && !['per_page'].includes(k)));
    command('post', '/iam/commands/users/export', params);
}
const sortIcon = (c) => (f.sort === c ? (f.dir === 'asc' ? '↑' : '↓') : '');
</script>

<template>
    <div>
        <PageHeader title="User Management" subtitle="Create, manage and control system users within your authorized scope">
            <button v-if="page.actions.import" class="btn-secondary" disabled :title="deferred.import"><Upload class="size-4" /> Import</button>
            <button v-if="page.actions.export" class="btn-secondary" @click="exportCsv"><Download class="size-4" /> Export</button>
            <Link v-if="can.create" href="/iam/users/create" class="btn-primary"><UserPlus class="size-4" /> Add user</Link>
        </PageHeader>

        <div class="card">
            <div class="flex flex-col gap-3 border-b border-slate-100 p-4 lg:flex-row lg:items-center">
                <div class="relative flex-1">
                    <Search class="pointer-events-none absolute top-3 left-3 size-4 text-slate-400" />
                    <input v-model="f.q" class="input pl-9" placeholder="Search name, email, username, employee ID…" aria-label="Search users" />
                </div>
                <select v-model="f.status" class="input lg:w-40" aria-label="Status" @change="apply(true)">
                    <option value="">All statuses</option>
                    <option v-for="s in options.statuses" :key="s" :value="s" class="capitalize">{{ s }}</option>
                </select>
                <select v-model="f.role_id" class="input lg:w-48" aria-label="Role" @change="apply(true)">
                    <option value="">All roles</option>
                    <option v-for="r in options.roles" :key="r.id" :value="r.id">{{ r.name }}</option>
                </select>
                <select v-model="f.type" class="input lg:w-40" aria-label="User type" @change="apply(true)">
                    <option value="">All types</option>
                    <option v-for="t in options.types" :key="t.value" :value="t.value">{{ t.label }}</option>
                </select>
                <button class="btn-secondary" :aria-expanded="showMore" @click="showMore = !showMore"><Filter class="size-4" /> More<span v-if="activeFilters" class="chip bg-brand text-white">{{ activeFilters }}</span></button>
            </div>
            <div v-if="showMore" class="grid grid-cols-1 gap-3 border-b border-slate-100 bg-slate-50/60 p-4 sm:grid-cols-2 lg:grid-cols-5">
                <select v-model="f.location" class="input" aria-label="Company or property" @change="apply(true)">
                    <option value="">All companies / properties</option>
                    <option v-for="n in options.scope.nodes" :key="n.type + n.id" :value="`${n.type}:${n.id}`">{{ n.name }}</option>
                </select>
                <select v-model="f.mfa" class="input" aria-label="MFA" @change="apply(true)">
                    <option value="">MFA: any</option><option value="enabled">MFA enabled</option><option value="disabled">MFA not enabled</option>
                </select>
                <select v-model="f.last_login" class="input" aria-label="Last login" @change="apply(true)">
                    <option value="">Last login: any</option><option value="7d">Within 7 days</option><option value="dormant">Dormant (90+ days)</option><option value="never">Never</option>
                </select>
                <select v-model="f.expiry" class="input" aria-label="Expiry" @change="apply(true)">
                    <option value="">Expiry: any</option><option value="30d">Expiring within 30 days</option>
                </select>
                <button class="btn-ghost" @click="reset"><X class="size-4" /> Clear filters</button>
            </div>

            <div v-if="selected.length" class="flex flex-wrap items-center gap-2 border-b border-indigo-100 bg-indigo-50 px-4 py-2.5 text-sm">
                <span class="font-medium text-indigo-900">{{ selected.length }} selected</span>
                <template v-if="page.actions['bulk-status']">
                    <button class="btn-secondary btn-sm" @click="openBulk('activate')">Activate</button>
                    <button class="btn-secondary btn-sm" @click="openBulk('deactivate')">Deactivate</button>
                    <button class="btn-secondary btn-sm" @click="openBulk('suspend')">Suspend</button>
                </template>
                <button v-if="page.actions['bulk-assign']" class="btn-secondary btn-sm" @click="assign.open = true">Assign role</button>
                <button class="btn-ghost btn-sm" @click="selected = []">Clear</button>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-100">
                    <thead class="bg-slate-50/80">
                        <tr>
                            <th class="w-10 px-4"><input type="checkbox" :checked="allSelected" :indeterminate="someSelected" aria-label="Select all visible users" @change="toggleAll" /></th>
                            <th class="th"><button class="inline-flex items-center gap-1 uppercase" @click="sortBy('name')">User {{ sortIcon('name') }}<ArrowUpDown v-if="f.sort !== 'name'" class="size-3" /></button></th>
                            <th class="th">Role(s)</th>
                            <th class="th">Property access</th>
                            <th class="th"><button class="inline-flex items-center gap-1 uppercase" @click="sortBy('status')">Status {{ sortIcon('status') }}</button></th>
                            <th class="th"><button class="inline-flex items-center gap-1 uppercase" @click="sortBy('expires_at')">Expiry {{ sortIcon('expires_at') }}</button></th>
                            <th class="th"><button class="inline-flex items-center gap-1 uppercase" @click="sortBy('last_login_at')">Last login {{ sortIcon('last_login_at') }}</button></th>
                            <th class="th text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr v-for="u in users.data" :key="u.id" class="hover:bg-slate-50/60" :class="selected.includes(u.id) ? 'bg-indigo-50/40' : ''">
                            <td class="px-4"><input v-model="selected" type="checkbox" :value="u.id" :aria-label="`Select ${u.name}`" /></td>
                            <td class="td">
                                <Link :href="`/iam/users/${u.id}`" class="flex items-center gap-3">
                                    <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-slate-200 text-xs font-semibold text-slate-700">{{ initials(u.name) }}</span>
                                    <span class="min-w-0">
                                        <span class="block truncate font-medium text-slate-900 hover:text-brand">{{ u.name }}</span>
                                        <span class="block truncate text-xs text-slate-500">{{ u.email }}</span>
                                    </span>
                                </Link>
                            </td>
                            <td class="td">
                                <div class="flex max-w-56 flex-wrap gap-1">
                                    <TypeBadge v-if="!u.roles.length" :type="u.user_type" />
                                    <span v-for="r in u.roles.slice(0, 2)" :key="r" class="chip bg-indigo-50 text-indigo-700">{{ r }}</span>
                                    <span v-if="u.roles.length > 2" class="chip bg-slate-100 text-slate-600">+{{ u.roles.length - 2 }}</span>
                                </div>
                            </td>
                            <td class="td max-w-56 truncate text-xs" :title="u.locations.join(', ')">{{ u.locations.slice(0, 2).join(', ') || '—' }}<span v-if="u.locations.length > 2"> +{{ u.locations.length - 2 }}</span></td>
                            <td class="td"><StatusBadge :status="u.status" /></td>
                            <td class="td whitespace-nowrap text-xs">{{ u.expires_at ? date(u.expires_at) : '—' }}</td>
                            <td class="td whitespace-nowrap text-xs">
                                <span class="flex items-center gap-1.5">{{ relative(u.last_login_at) }}
                                    <ShieldCheck v-if="u.mfa" class="size-3.5 text-emerald-600" aria-label="MFA enabled" />
                                    <ShieldOff v-else class="size-3.5 text-slate-300" aria-label="MFA not enabled" />
                                </span>
                            </td>
                            <td class="td text-right whitespace-nowrap">
                                <Link :href="`/iam/users/${u.id}`" class="btn-ghost btn-sm">View</Link>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <EmptyState v-if="!users.data.length" :icon="UsersIcon" :title="activeFilters || f.q ? 'No users match these filters' : 'No users in your scope yet'" :message="activeFilters || f.q ? 'Try removing a filter.' : 'Users you are authorized to manage appear here.'">
                    <button v-if="activeFilters || f.q" class="btn-secondary" @click="reset">Clear filters</button>
                </EmptyState>
            </div>
            <div class="flex items-center justify-between">
                <Pagination :meta="users.meta" class="flex-1" />
            </div>
        </div>

        <ConfirmDialog :open="bulk.open" :title="`Bulk ${bulk.action}`" :message="`${bulk.action[0].toUpperCase() + bulk.action.slice(1)} ${selected.length} selected user(s)? Users you cannot manage are skipped and reported. Deactivated/suspended users are signed out immediately.`"
            :danger="bulk.action !== 'activate'" :confirm-label="bulk.action[0].toUpperCase() + bulk.action.slice(1)" :busy="bulk.busy" :errors="bulk.errors" @close="bulk.open = false" @confirm="runBulk" />

        <Modal :open="assign.open" title="Assign role to selected users" :description="`${selected.length} user(s). Each assignment carries its own data scope.`" size="lg" @close="assign.open = false">
            <div class="space-y-4">
                <div>
                    <label class="label" for="ba-role">Role</label>
                    <select id="ba-role" v-model="assign.role_id" class="input"><option value="" disabled>Select a role</option><option v-for="r in options.roles" :key="r.id" :value="r.id">{{ r.name }}</option></select>
                    <p v-if="assign.errors.role_id" class="mt-1 text-xs text-red-600">{{ assign.errors.role_id }}</p>
                </div>
                <div><span class="label">Data scope</span><ScopePicker v-model="assign.scope" :options="options.scope" :error="assign.errors.scope" /></div>
                <div class="grid grid-cols-2 gap-3">
                    <div><label class="label" for="ba-exp">Expires (optional)</label><input id="ba-exp" v-model="assign.expires_at" type="date" class="input" /></div>
                </div>
                <div><label class="label" for="ba-reason">Reason</label><textarea id="ba-reason" v-model="assign.reason" rows="2" class="input h-auto py-2"></textarea><p v-if="assign.errors.reason" class="mt-1 text-xs text-red-600">{{ assign.errors.reason }}</p></div>
            </div>
            <template #footer>
                <button class="btn-secondary" @click="assign.open = false">Cancel</button>
                <button class="btn-primary" :disabled="assign.busy || !assign.role_id || !assign.scope.length || assign.reason.length < 3" @click="runAssign">Assign</button>
            </template>
        </Modal>
    </div>
</template>
