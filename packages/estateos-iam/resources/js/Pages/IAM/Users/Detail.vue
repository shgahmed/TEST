<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { Pencil, Copy, Lock, Unlock, Mail, KeyRound, LogOut, UserCheck, UserX, PauseCircle, Archive, ShieldOff, Plus, Trash2, MonitorSmartphone } from 'lucide-vue-next';
import StatusBadge from '../../../Components/StatusBadge.vue';
import TypeBadge from '../../../Components/TypeBadge.vue';
import ConfirmDialog from '../../../Components/ConfirmDialog.vue';
import Modal from '../../../Components/Modal.vue';
import ScopePicker from '../../../Components/ScopePicker.vue';
import EmptyState from '../../../Components/EmptyState.vue';
import { command } from '../../../lib/command.js';
import { dateTime, date, relative, initials, humanize } from '../../../lib/format.js';

const props = defineProps({
    user: Object, assignments: Array, directGrants: Array, sessions: Array, activity: Array, statusHistory: Array,
    actions: Object, options: Object, page: Object,
});

const tab = ref('overview');
const tabs = computed(() => [
    ['overview', 'Overview'], ['access', 'Roles & Access'],
    ...(props.sessions ? [['sessions', `Sessions (${props.sessions.length})`]] : []),
    ['activity', 'Activity'], ['history', 'Status history'],
]);

// ---- Lifecycle actions -------------------------------------------------
const defs = {
    activate: { label: 'Activate', icon: UserCheck, reason: 'optional', msg: 'The user regains access according to their roles and validity dates.' },
    deactivate: { label: 'Deactivate', icon: UserX, reason: 'required', danger: true, msg: 'All sessions are revoked immediately. Roles are kept for reactivation.' },
    suspend: { label: 'Suspend', icon: PauseCircle, reason: 'required', danger: true, msg: 'Temporarily blocks access and revokes sessions.' },
    archive: { label: 'Archive', icon: Archive, reason: 'required', danger: true, msg: 'Archived users cannot sign in; history is retained. This is terminal in this build.' },
    lock: { label: 'Lock', icon: Lock, reason: 'required', danger: true, msg: 'Blocks sign-in and revokes sessions until unlocked (or until the date below).' },
    unlock: { label: 'Unlock', icon: Unlock, reason: 'required', msg: 'Clears the lock and failed-attempt counter.' },
    invite: { label: 'Resend invitation', icon: Mail, reason: 'none', msg: 'Previous links are revoked; a new single-use link valid for 72 hours is issued.' },
    'reset-password': { label: 'Send password reset', icon: KeyRound, reason: 'none', danger: true, msg: 'Sessions are revoked and a single-use reset link is emailed to the user. No password is shown to you.' },
    'revoke-sessions': { label: 'Revoke all sessions', icon: LogOut, reason: 'optional', danger: true, msg: 'Signs the user out everywhere, including remember-me tokens.' },
};
const visibleActions = computed(() => Object.keys(defs).filter((k) => props.actions[k]));
const active = ref(null);
const busy = ref(false);
const errors = ref({});
const lockUntil = ref('');

async function run(payload) {
    busy.value = true; errors.value = {};
    const key = active.value;
    const data = { ...payload, version: props.user.version };
    if (key === 'lock' && lockUntil.value) data.until = lockUntil.value;
    const res = await command('post', `/iam/commands/users/detail/${key}/${props.user.id}`, data);
    busy.value = false;
    if (res.ok) { active.value = null; lockUntil.value = ''; } else errors.value = res.errors;
}

// ---- MFA reset ---------------------------------------------------------
const mfaOpen = ref(false);
async function mfaReset(payload) {
    busy.value = true; errors.value = {};
    const res = await command('post', '/iam/commands/mfa-policy/reset', { membership_id: props.user.id, ...payload });
    busy.value = false;
    if (res.ok) mfaOpen.value = false; else errors.value = res.errors;
}

// ---- Role assignment ---------------------------------------------------
const assignOpen = ref(false);
const assign = ref({ role_id: '', scope: [], expires_at: '', reason: '' });
function openAssign() { assign.value = { role_id: '', scope: [], expires_at: '', reason: '' }; errors.value = {}; assignOpen.value = true; }
async function submitAssign() {
    busy.value = true; errors.value = {};
    const a = assign.value;
    const res = await command('post', `/iam/commands/roles/detail/assign/${a.role_id}`, {
        membership_id: props.user.id, reason: a.reason, expires_at: a.expires_at || null,
        scope: a.scope.map((s) => ({ type: s.type, id: s.id, include_descendants: s.include_descendants !== false })),
    });
    busy.value = false;
    if (res.ok) assignOpen.value = false; else errors.value = res.errors;
}
const unassignTarget = ref(null);
async function submitUnassign(payload) {
    busy.value = true; errors.value = {};
    const res = await command('post', `/iam/commands/roles/detail/unassign/${unassignTarget.value.id}`, payload);
    busy.value = false;
    if (res.ok) unassignTarget.value = null; else errors.value = res.errors;
}
const visibleAssignments = computed(() => props.assignments.filter((a) => !a.self_service));
const outcomeCls = (o) => (o === 'success' ? 'text-emerald-700' : o === 'denied' ? 'text-red-700' : 'text-slate-600');
</script>

<template>
    <Head :title="user.name" />
    <div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
        <div class="flex items-center gap-4">
            <div class="flex size-16 items-center justify-center rounded-full bg-indigo-100 text-xl font-semibold text-brand">{{ initials(user.name) }}</div>
            <div>
                <h1 class="text-2xl font-semibold text-slate-900">{{ user.name }}</h1>
                <p class="text-sm text-slate-500">{{ user.email }}<span v-if="user.username"> · @{{ user.username }}</span></p>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <StatusBadge :status="user.organization_status" /><TypeBadge :type="user.user_type" />
                    <span class="chip" :class="user.mfa ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'">MFA {{ user.mfa ? 'enrolled' : 'not enrolled' }}</span>
                    <span v-if="user.pending_invitation" class="chip bg-sky-50 text-sky-700">Invitation pending</span>
                    <span v-if="user.is_self" class="chip bg-slate-100 text-slate-600">This is you</span>
                </div>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            <Link v-if="actions.edit" :href="`/iam/users/${user.id}/edit`" class="btn-primary"><Pencil class="size-4" /> Edit</Link>
            <Link v-if="actions.clone" :href="`/iam/users/create?clone=${user.id}`" class="btn-secondary"><Copy class="size-4" /> Clone</Link>
            <button v-for="k in visibleActions" :key="k" class="btn-secondary" :class="defs[k].danger ? 'text-red-700' : ''" @click="errors = {}; active = k">
                <component :is="defs[k].icon" class="size-4" /> {{ defs[k].label }}
            </button>
            <button v-if="actions.mfa_reset" class="btn-secondary text-red-700" @click="errors = {}; mfaOpen = true"><ShieldOff class="size-4" /> Reset MFA</button>
        </div>
    </div>

    <div v-if="user.lock" class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="status">
        Locked {{ relative(user.lock.at) }}<span v-if="user.lock.until"> until {{ dateTime(user.lock.until) }}</span><span v-if="user.lock.reason"> — {{ user.lock.reason }}</span>
    </div>

    <div class="card">
        <div class="flex gap-1 overflow-x-auto border-b border-slate-200 px-4" role="tablist">
            <button v-for="[id, label] in tabs" :key="id" role="tab" :aria-selected="tab === id" class="border-b-2 px-4 py-3 text-sm font-medium whitespace-nowrap"
                :class="tab === id ? 'border-brand text-brand' : 'border-transparent text-slate-500 hover:text-slate-800'" @click="tab = id">{{ label }}</button>
        </div>

        <div v-if="tab === 'overview'" class="grid grid-cols-1 gap-x-10 gap-y-4 p-6 text-sm md:grid-cols-3">
            <div><dt class="text-slate-500">Employee ID</dt><dd class="font-medium">{{ user.employee_id ?? '—' }}</dd></div>
            <div><dt class="text-slate-500">Mobile</dt><dd class="font-medium">{{ user.phone ?? '—' }}</dd></div>
            <div><dt class="text-slate-500">Designation</dt><dd class="font-medium">{{ user.designation || '—' }}</dd></div>
            <div><dt class="text-slate-500">Department</dt><dd class="font-medium">{{ user.department || '—' }}</dd></div>
            <div v-if="'manager' in user"><dt class="text-slate-500">Reporting manager</dt><dd class="font-medium">{{ user.manager || '—' }}</dd></div>
            <div><dt class="text-slate-500">Effective</dt><dd class="font-medium">{{ date(user.starts_at) }} → {{ user.expires_at ? date(user.expires_at) : 'no expiry' }}</dd></div>
            <div><dt class="text-slate-500">Last login</dt><dd class="font-medium">{{ relative(user.last_login_at) }}</dd></div>
            <div v-if="'last_login_ip' in user"><dt class="text-slate-500">Last login IP</dt><dd class="font-mono font-medium">{{ user.last_login_ip || '—' }}</dd></div>
            <div><dt class="text-slate-500">Password changed</dt><dd class="font-medium">{{ user.password_changed_at ? relative(user.password_changed_at) : '—' }}</dd></div>
            <div><dt class="text-slate-500">Email verified</dt><dd class="font-medium">{{ user.email_verified ? 'Yes' : 'No' }}</dd></div>
            <div><dt class="text-slate-500">Created</dt><dd class="font-medium">{{ dateTime(user.created_at) }}<span v-if="user.created_by" class="text-slate-500"> by {{ user.created_by }}</span></dd></div>
            <div><dt class="text-slate-500">Locations</dt><dd class="font-medium">{{ user.locations.join(', ') || 'No data scope' }}</dd></div>
            <div v-if="'remarks' in user" class="md:col-span-3"><dt class="text-slate-500">Remarks</dt><dd class="font-medium whitespace-pre-line">{{ user.remarks || '—' }}</dd></div>
        </div>

        <div v-else-if="tab === 'access'" class="p-6">
            <div class="mb-3 flex items-center justify-between">
                <h2 class="font-semibold text-slate-800">Role assignments</h2>
                <button v-if="actions.assign" class="btn-primary btn-sm" @click="openAssign"><Plus class="size-4" /> Assign role</button>
            </div>
            <EmptyState v-if="!visibleAssignments.length" title="No roles" message="This user has no role assignments, so they have no access beyond their own profile." />
            <div v-else class="overflow-x-auto"><table class="w-full">
                <thead><tr><th class="th">Role</th><th class="th">Data scope</th><th class="th">Validity</th><th class="th">State</th><th class="th"><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    <tr v-for="a in visibleAssignments" :key="a.id" class="border-t border-slate-100">
                        <td class="td font-medium"><Link :href="`/iam/roles/${a.role_id}`" class="hover:text-brand">{{ a.role }}</Link></td>
                        <td class="td">{{ a.scope.map((s) => s.label).join(', ') || '—' }}</td>
                        <td class="td text-slate-500">{{ date(a.starts_at) }} → {{ a.expires_at ? date(a.expires_at) : '∞' }}</td>
                        <td class="td"><StatusBadge :status="a.revoked_at ? 'revoked' : a.active ? 'active' : 'inactive'" /></td>
                        <td class="td text-right"><button v-if="actions.unassign && !a.revoked_at" class="btn-ghost btn-sm text-red-700" :aria-label="`Remove ${a.role}`" @click="errors = {}; unassignTarget = a"><Trash2 class="size-4" /></button></td>
                    </tr>
                </tbody>
            </table></div>
            <h2 class="mt-8 mb-3 font-semibold text-slate-800">Direct permissions (exceptions)</h2>
            <p v-if="!directGrants.length" class="text-sm text-slate-500">None. Manage exceptions on <Link href="/iam/user-permissions" class="text-brand underline">User Permissions</Link>.</p>
            <ul v-else class="divide-y divide-slate-100 text-sm">
                <li v-for="g in directGrants" :key="g.id" class="flex flex-wrap items-center gap-3 py-2">
                    <span class="chip" :class="g.effect === 'deny' ? 'bg-red-50 text-red-700' : 'bg-emerald-50 text-emerald-700'">{{ g.effect }}</span>
                    <code class="text-xs">{{ g.key }}</code><span class="text-slate-500">{{ g.reason }}</span>
                    <span v-if="g.revoked_at" class="chip bg-slate-100 text-slate-500">revoked</span>
                    <span v-else-if="g.expires_at" class="text-xs text-slate-500">until {{ date(g.expires_at) }}</span>
                </li>
            </ul>
        </div>

        <div v-else-if="tab === 'sessions'" class="p-6">
            <EmptyState v-if="!sessions.length" :icon="MonitorSmartphone" title="No active sessions" />
            <table v-else class="w-full"><thead><tr><th class="th">Device</th><th class="th">IP</th><th class="th">Signed in</th><th class="th">Last seen</th></tr></thead>
                <tbody><tr v-for="s in sessions" :key="s.id" class="border-t border-slate-100"><td class="td">{{ s.device || 'Unknown device' }}</td><td class="td font-mono text-xs">{{ s.ip }}</td><td class="td">{{ dateTime(s.authenticated_at) }}</td><td class="td">{{ relative(s.last_seen_at) }}</td></tr></tbody>
            </table>
        </div>

        <div v-else-if="tab === 'activity'" class="p-6">
            <EmptyState v-if="!activity.length" title="No activity recorded" />
            <ol v-else class="space-y-3">
                <li v-for="e in activity" :key="e.id" class="flex gap-3 text-sm">
                    <span class="mt-1.5 size-2 shrink-0 rounded-full bg-indigo-400"></span>
                    <div><p><span class="font-medium">{{ e.actor_label || 'System' }}</span> · {{ humanize(e.event) }} <span v-if="e.subject_label" class="text-slate-500">→ {{ e.subject_label }}</span> <span :class="outcomeCls(e.outcome)">({{ e.outcome }})</span></p>
                        <p class="text-xs text-slate-500">{{ dateTime(e.created_at) }}<span v-if="e.reason"> · {{ e.reason }}</span></p></div>
                </li>
            </ol>
            <Link href="/iam/audit-logs" class="mt-4 inline-block text-sm text-brand underline">Open full audit log</Link>
        </div>

        <div v-else class="p-6">
            <EmptyState v-if="!statusHistory.length" title="No status changes" />
            <table v-else class="w-full"><thead><tr><th class="th">When</th><th class="th">Change</th><th class="th">By</th><th class="th">Reason</th></tr></thead>
                <tbody><tr v-for="(h, i) in statusHistory" :key="i" class="border-t border-slate-100">
                    <td class="td">{{ dateTime(h.created_at) }}</td><td class="td"><StatusBadge :status="h.from_status || 'new'" /> → <StatusBadge :status="h.to_status" /></td><td class="td">{{ h.actor || 'System' }}</td><td class="td text-slate-500">{{ h.reason || '—' }}</td>
                </tr></tbody>
            </table>
        </div>
    </div>

    <ConfirmDialog :open="!!active" :title="active ? `${defs[active].label}: ${user.name}` : ''" :message="active ? defs[active].msg : ''" :reason="active ? defs[active].reason : 'none'"
        :danger="active ? !!defs[active].danger : false" :confirm-label="active ? defs[active].label : ''" :busy="busy" :errors="errors" @close="active = null" @confirm="run">
        <div v-if="active === 'lock'" class="mt-4"><label class="label" for="lock-until">Lock until (optional)</label><input id="lock-until" v-model="lockUntil" type="datetime-local" class="input" /></div>
    </ConfirmDialog>
    <ConfirmDialog :open="mfaOpen" :title="`Reset MFA for ${user.name}`" message="Removes the user's authenticator and recovery codes and revokes their sessions. They must re-enrol at next sign-in. Privileged users cannot be reset here." danger confirm-label="Reset MFA" :busy="busy" :errors="errors" @close="mfaOpen = false" @confirm="mfaReset" />
    <ConfirmDialog :open="!!unassignTarget" :title="`Remove role ${unassignTarget?.role}`" message="Access granted by this role ends immediately and permission caches are refreshed." danger confirm-label="Remove role" :busy="busy" :errors="errors" @close="unassignTarget = null" @confirm="submitUnassign" />

    <Modal :open="assignOpen" title="Assign role" size="lg" description="Each assignment has its own data scope. You can only grant what you are allowed to delegate." @close="assignOpen = false">
        <div v-if="options" class="space-y-4">
            <div><label class="label" for="assign-role">Role</label><select id="assign-role" v-model="assign.role_id" class="input"><option value="" disabled>Select a role</option><option v-for="r in options.roles" :key="r.id" :value="r.id">{{ r.name }}</option></select></div>
            <div><span class="label">Data scope</span><ScopePicker v-model="assign.scope" :options="options.scope" :error="errors.scope" /></div>
            <div class="grid grid-cols-2 gap-4">
                <div><label class="label" for="assign-exp">Expires (optional)</label><input id="assign-exp" v-model="assign.expires_at" type="date" class="input" /></div>
                <div><label class="label" for="assign-reason">Reason *</label><input id="assign-reason" v-model="assign.reason" class="input" maxlength="500" /></div>
            </div>
            <p v-for="(m, k) in errors" v-show="k !== 'scope'" :key="k" class="text-sm text-red-600" role="alert">{{ m }}</p>
        </div>
        <template #footer>
            <button class="btn-secondary" @click="assignOpen = false">Cancel</button>
            <button class="btn-primary" :disabled="busy || !assign.role_id || !assign.scope.length || assign.reason.trim().length < 3" @click="submitAssign">{{ busy ? 'Assigning…' : 'Assign role' }}</button>
        </template>
    </Modal>
</template>
