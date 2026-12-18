<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { Check, Plus, Trash2, Lock, AlertCircle } from 'lucide-vue-next';
import FormField from './FormField.vue';
import ScopePicker from './ScopePicker.vue';
import { typeLabels } from '../lib/format.js';

/**
 * Six-tab user form (sitemap: Basic Information, Access & Role, Data Access,
 * Security, Preferences, Review). Client checks are guidance; the server validates.
 */
const props = defineProps({
    form: Object, options: Object, mode: { type: String, default: 'create' }, fieldModes: { type: Object, default: () => ({}) },
    isSelf: Boolean, membershipId: Number, original: Object,
});
const emit = defineEmits(['submit']);

const tabs = ['Basic Information', 'Access & Role', 'Data Access', 'Security', 'Preferences', 'Review'];
const tab = ref(0);
const fieldTab = {
    name: 0, email: 0, username: 0, employee_id: 0, phone: 0, designation: 0, department: 0, manager_user_id: 0, remarks: 0,
    user_type: 1, roles: 1, scope: 2, starts_at: 3, expires_at: 3, send_invite: 3, timezone: 4, locale: 4, version: 5, command: 5,
};
const tabErrors = computed(() => {
    const out = {};
    for (const key of Object.keys(props.form.errors)) {
        const t = fieldTab[key.split('.')[0]] ?? (key.startsWith('roles') ? (key.includes('scope') ? 2 : 1) : 5);
        out[t] = (out[t] || 0) + 1;
    }
    return out;
});

const local = ref({});
function check(t) {
    const e = {};
    const f = props.form;
    if (t === 0) {
        if (!f.name?.trim()) e.name = 'Full name is required.';
        if (props.mode === 'create' && !/^\S+@\S+\.\S+$/.test(f.email || '')) e.email = 'A valid email is required.';
    }
    if (t === 1 && props.mode === 'create') {
        if (!f.roles.length || f.roles.some((r) => !r.role_id)) e.roles = 'Assign at least one role.';
    }
    if (t === 2 && props.mode === 'create') {
        if (f.roles.some((r) => !r.scope.length)) e.scope = 'Every role needs a data scope.';
    }
    if (t === 3) {
        if (!f.starts_at) e.starts_at = 'Effective date is required.';
        if (f.expires_at && f.starts_at && f.expires_at <= f.starts_at) e.expires_at = 'Expiry must be after the effective date.';
    }
    local.value = e;
    return Object.keys(e).length === 0;
}
function next() {
    if (check(tab.value)) tab.value = Math.min(tab.value + 1, tabs.length - 1);
}
function goto(i) {
    if (i <= tab.value || [...Array(i).keys()].every((t) => check(t))) tab.value = i;
}
const err = (k) => local.value[k] || props.form.errors[k];
const fieldMode = (key) => props.fieldModes[key] || 'editable';
const locked = (key) => fieldMode(key) !== 'editable';

function addRole() {
    props.form.roles.push({ role_id: '', scope: [], expires_at: '' });
}
const roleName = (id) => props.options.roles.find((r) => r.id === Number(id))?.name || 'Role';
const managerName = computed(() => props.options.managers.find((m) => m.id === Number(props.form.manager_user_id))?.name);

const changes = computed(() => {
    if (props.mode !== 'edit' || !props.original) return [];
    return Object.keys(props.original).filter((k) => (props.form[k] ?? '') !== (props.original[k] ?? '') && k !== 'email')
        .map((k) => ({ k, from: props.original[k] ?? '—', to: props.form[k] || '—' }));
});

// Unsaved-changes guard (Inertia navigation + tab close).
let removeGuard;
function beforeUnload(e) {
    if (props.form.isDirty && !props.form.processing) { e.preventDefault(); e.returnValue = ''; }
}
onMounted(() => {
    window.addEventListener('beforeunload', beforeUnload);
    removeGuard = router.on('before', (event) => {
        const v = event.detail.visit;
        if (props.form.isDirty && !props.form.processing && v.method === 'get' && !v.url.pathname.startsWith(window.location.pathname)) {
            return window.confirm('You have unsaved changes. Leave this page?');
        }
    });
});
onBeforeUnmount(() => { window.removeEventListener('beforeunload', beforeUnload); removeGuard?.(); });

function submit() {
    for (let t = 0; t < 4; t++) if (!check(t)) { tab.value = t; return; }
    emit('submit');
}
</script>

<template>
    <div class="card">
        <div class="overflow-x-auto border-b border-slate-200">
            <div class="flex min-w-max px-4" role="tablist" aria-label="User form sections">
                <button v-for="(t, i) in tabs" :key="t" role="tab" :aria-selected="tab === i" class="relative flex items-center gap-2 border-b-2 px-4 py-3.5 text-sm font-medium"
                    :class="tab === i ? 'border-brand text-brand' : 'border-transparent text-slate-500 hover:text-slate-800'" @click="goto(i)">
                    <span class="flex size-5 items-center justify-center rounded-full text-[11px]" :class="i < tab ? 'bg-emerald-100 text-emerald-700' : tab === i ? 'bg-indigo-100 text-brand' : 'bg-slate-100 text-slate-500'">
                        <Check v-if="i < tab" class="size-3" /><template v-else>{{ i + 1 }}</template>
                    </span>
                    {{ t }}
                    <span v-if="tabErrors[i]" class="chip bg-red-100 text-red-700" :aria-label="`${tabErrors[i]} errors`">{{ tabErrors[i] }}</span>
                </button>
            </div>
        </div>

        <div class="p-6">
            <!-- 1. Basic information -->
            <div v-show="tab === 0" class="grid grid-cols-1 gap-5 md:grid-cols-2" role="tabpanel">
                <FormField id="name" label="Full name" required :error="err('name')"><input id="name" v-model="form.name" class="input" maxlength="120" autocomplete="off" /></FormField>
                <FormField id="email" label="Email address" required :error="err('email')" :hint="mode === 'edit' ? 'Login email changes require verification and are not editable here.' : 'An invitation link will be sent here.'">
                    <input id="email" v-model="form.email" type="email" class="input" :disabled="mode === 'edit'" autocomplete="off" />
                </FormField>
                <FormField id="username" label="Username" :error="err('username')" hint="Optional. Letters, numbers, dot, dash, underscore."><input id="username" v-model="form.username" class="input" maxlength="64" autocomplete="off" /></FormField>
                <FormField id="employee_id" label="Employee ID" :error="err('employee_id')" :hint="locked('iam.user.employee_id') ? 'Restricted by field policy' : ''">
                    <div class="relative"><input id="employee_id" v-model="form.employee_id" class="input" :disabled="locked('iam.user.employee_id')" /><Lock v-if="locked('iam.user.employee_id')" class="absolute top-3 right-3 size-4 text-slate-400" /></div>
                </FormField>
                <FormField id="phone" label="Mobile number" :error="err('phone')" :hint="locked('iam.user.phone') ? 'Restricted by field policy' : ''">
                    <div class="relative"><input id="phone" v-model="form.phone" class="input" :disabled="locked('iam.user.phone')" placeholder="+880 1712 345 678" /><Lock v-if="locked('iam.user.phone')" class="absolute top-3 right-3 size-4 text-slate-400" /></div>
                </FormField>
                <FormField id="designation" label="Designation" :error="err('designation')"><input id="designation" v-model="form.designation" class="input" maxlength="120" /></FormField>
                <FormField id="department" label="Department" :error="err('department')">
                    <select id="department" v-model="form.department" class="input"><option value="">—</option><option v-for="d in options.departments" :key="d">{{ d }}</option></select>
                </FormField>
                <FormField id="manager" label="Reporting manager" :error="err('manager_user_id')" hint="Used for approval hierarchy.">
                    <select id="manager" v-model="form.manager_user_id" class="input" :disabled="locked('iam.user.manager')"><option value="">—</option><option v-for="m in options.managers" :key="m.id" :value="m.id">{{ m.name }}</option></select>
                </FormField>
                <FormField id="remarks" label="Remarks" :error="err('remarks')" class="md:col-span-2">
                    <textarea v-if="mode !== 'edit' || fieldModes['iam.user.remarks'] !== 'hidden'" id="remarks" v-model="form.remarks" rows="3" class="input h-auto py-2" maxlength="1000" :disabled="locked('iam.user.remarks')"></textarea>
                    <p v-else class="text-sm text-slate-500">Hidden by field policy.</p>
                </FormField>
            </div>

            <!-- 2. Access & role -->
            <div v-show="tab === 1" class="space-y-5" role="tabpanel">
                <FormField id="user_type" label="User type" required :error="err('user_type')" :hint="isSelf ? 'You cannot change your own user type.' : 'Privileged types must enrol MFA.'">
                    <select id="user_type" v-model="form.user_type" class="input md:w-80" :disabled="isSelf"><option v-for="t in options.types" :key="t.value" :value="t.value">{{ t.label }}</option></select>
                </FormField>
                <template v-if="mode === 'create'">
                    <div>
                        <span class="label">Roles <span class="text-red-600">*</span></span>
                        <p class="mb-3 text-xs text-slate-500">Each role is assigned with its own data scope (next tab). You can only assign roles within your own authority.</p>
                        <div v-for="(r, i) in form.roles" :key="i" class="mb-2 flex items-center gap-2">
                            <select v-model="r.role_id" class="input" :aria-label="`Role ${i + 1}`"><option value="" disabled>Select a role</option><option v-for="o in options.roles" :key="o.id" :value="o.id">{{ o.name }}{{ o.protected ? ' (system)' : '' }}</option></select>
                            <input v-model="r.expires_at" type="date" class="input w-44" :aria-label="`Role ${i + 1} expiry (optional)`" title="Optional assignment expiry" />
                            <button v-if="form.roles.length > 1" type="button" class="btn-ghost" :aria-label="`Remove role ${i + 1}`" @click="form.roles.splice(i, 1)"><Trash2 class="size-4" /></button>
                        </div>
                        <button type="button" class="btn-ghost btn-sm" @click="addRole"><Plus class="size-4" /> Add another role</button>
                        <p v-if="err('roles')" class="mt-1 text-xs text-red-600">{{ err('roles') }}</p>
                        <p v-for="(m, k) in form.errors" v-show="k.startsWith('roles.') && !k.includes('scope')" :key="k" class="mt-1 text-xs text-red-600">{{ m }}</p>
                        <p v-if="form.errors.role_id" class="mt-1 text-xs text-red-600">{{ form.errors.role_id }}</p>
                    </div>
                </template>
                <div v-else class="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">
                    Role assignments and their scopes are managed on the <Link :href="`/iam/users/${membershipId}`" class="text-brand underline">user profile</Link> (assign / unassign with reason and audit).
                </div>
            </div>

            <!-- 3. Data access -->
            <div v-show="tab === 2" class="space-y-6" role="tabpanel">
                <template v-if="mode === 'create'">
                    <p class="text-sm text-slate-500">Select where each role applies. Children inherit from a selected parent. No scope means no access.</p>
                    <div v-for="(r, i) in form.roles" :key="i">
                        <p class="mb-2 text-sm font-medium text-slate-800">{{ r.role_id ? roleName(r.role_id) : `Role ${i + 1} (not selected)` }}</p>
                        <ScopePicker v-model="r.scope" :options="options.scope" :error="form.errors[`roles.${i}.scope`]" />
                    </div>
                    <p v-if="err('scope')" class="text-xs text-red-600">{{ err('scope') }}</p>
                </template>
                <div v-else class="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">Data scopes are managed per role assignment on the <Link href="/iam/data-access" class="text-brand underline">Data Access</Link> screen.</div>
            </div>

            <!-- 4. Security -->
            <div v-show="tab === 3" class="grid grid-cols-1 gap-5 md:grid-cols-2" role="tabpanel">
                <FormField id="starts_at" label="Effective date" required :error="err('starts_at')" hint="Access begins on this date (stored in UTC)."><input id="starts_at" v-model="form.starts_at" type="date" class="input" /></FormField>
                <FormField id="expires_at" label="Expiry date" :error="err('expires_at')" hint="Optional. Access ends automatically."><input id="expires_at" v-model="form.expires_at" type="date" class="input" /></FormField>
                <label v-if="mode === 'create'" class="flex items-start gap-3 rounded-lg border border-slate-200 p-4 md:col-span-2">
                    <input v-model="form.send_invite" type="checkbox" class="mt-1" />
                    <span class="text-sm"><span class="font-medium text-slate-800">Send a secure invitation</span><span class="block text-slate-500">A single-use link valid for 72 hours lets the user set their own password. Passwords are never emailed. The account stays Pending until accepted.</span></span>
                </label>
                <div class="rounded-lg bg-indigo-50 p-4 text-sm text-indigo-900 md:col-span-2">
                    MFA: {{ ['super_admin', 'admin'].includes(form.user_type) ? 'mandatory for this user type — enrolment is enforced at first sign-in.' : 'optional for this user type under the current MFA policy.' }}
                </div>
            </div>

            <!-- 5. Preferences -->
            <div v-show="tab === 4" class="grid grid-cols-1 gap-5 md:grid-cols-2" role="tabpanel">
                <template v-if="mode === 'create'">
                    <FormField id="timezone" label="Time zone" :error="err('timezone')"><select id="timezone" v-model="form.timezone" class="input"><option v-for="t in options.timezones" :key="t">{{ t }}</option></select></FormField>
                    <FormField id="locale" label="Preferred language" :error="err('locale')"><select id="locale" v-model="form.locale" class="input"><option v-for="l in options.locales" :key="l.value" :value="l.value">{{ l.label }}</option></select></FormField>
                    <p class="text-xs text-slate-500 md:col-span-2">Users can change these later in their own Preferences.</p>
                </template>
                <p v-else class="text-sm text-slate-500 md:col-span-2">Language, time zone and theme are personal preferences managed by the user.</p>
            </div>

            <!-- 6. Review -->
            <div v-show="tab === 5" role="tabpanel">
                <dl class="grid grid-cols-1 gap-x-8 gap-y-3 text-sm md:grid-cols-2">
                    <div><dt class="text-slate-500">Name</dt><dd class="font-medium">{{ form.name || '—' }}</dd></div>
                    <div><dt class="text-slate-500">Email</dt><dd class="font-medium">{{ form.email || '—' }}</dd></div>
                    <div><dt class="text-slate-500">User type</dt><dd class="font-medium">{{ typeLabels[form.user_type] }}</dd></div>
                    <div><dt class="text-slate-500">Validity</dt><dd class="font-medium">{{ form.starts_at || '—' }} → {{ form.expires_at || 'no expiry' }}</dd></div>
                    <div><dt class="text-slate-500">Designation / Department</dt><dd class="font-medium">{{ form.designation || '—' }} / {{ form.department || '—' }}</dd></div>
                    <div><dt class="text-slate-500">Manager</dt><dd class="font-medium">{{ managerName || '—' }}</dd></div>
                    <div v-if="mode === 'create'" class="md:col-span-2"><dt class="text-slate-500">Roles &amp; scopes</dt>
                        <dd><ul class="mt-1 space-y-1"><li v-for="(r, i) in form.roles" :key="i"><span class="font-medium">{{ roleName(r.role_id) }}</span> — {{ r.scope.map((s) => s.name).join(', ') || 'no scope' }}<span v-if="r.expires_at" class="text-slate-500"> (until {{ r.expires_at }})</span></li></ul></dd>
                    </div>
                </dl>
                <div v-if="mode === 'edit'" class="mt-6">
                    <h3 class="text-sm font-semibold text-slate-800">Change summary</h3>
                    <ul v-if="changes.length" class="mt-2 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                        <li v-for="c in changes" :key="c.k" class="grid grid-cols-3 gap-2 px-3 py-2"><span class="font-mono text-xs text-slate-500">{{ c.k }}</span><span class="text-red-700 line-through">{{ c.from }}</span><span class="text-emerald-700">{{ c.to }}</span></li>
                    </ul>
                    <p v-else class="mt-2 text-sm text-slate-500">No changes yet.</p>
                    <FormField id="reason" label="Reason for change (optional, audited)" class="mt-4"><input id="reason" v-model="form.reason" class="input" maxlength="500" /></FormField>
                </div>
                <p v-if="form.errors.version" class="mt-4 flex items-center gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800" role="alert"><AlertCircle class="size-4" /> {{ form.errors.version }} <button class="underline" @click="router.reload()">Reload</button></p>
                <p v-if="form.errors.command" class="mt-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ form.errors.command }}</p>
            </div>
        </div>

        <div class="flex items-center justify-between border-t border-slate-100 px-6 py-4">
            <button class="btn-secondary" :disabled="tab === 0" @click="tab--">Back</button>
            <div class="flex gap-2">
                <slot name="cancel" />
                <button v-if="tab < tabs.length - 1" class="btn-primary" @click="next">Next</button>
                <button v-else class="btn-primary" :disabled="form.processing || (mode === 'edit' && !form.isDirty)" @click="submit">{{ form.processing ? 'Saving…' : mode === 'create' ? 'Create user' : 'Save changes' }}</button>
            </div>
        </div>
    </div>
</template>
