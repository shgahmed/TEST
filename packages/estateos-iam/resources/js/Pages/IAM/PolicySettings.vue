<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { Save, ShieldOff, Info } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import ConfirmDialog from '../../Components/ConfirmDialog.vue';
import TypeBadge from '../../Components/TypeBadge.vue';
import { command } from '../../lib/command.js';
import { dateTime, typeLabels } from '../../lib/format.js';

/**
 * One typed form per policy key. Field specs mirror SecurityPolicyService::schemas();
 * the server is authoritative and re-validates every value.
 */
const props = defineProps({ policies: Object, extra: Object, page: Object });

const TYPES = ['super_admin', 'admin', 'general', 'read_only', 'external'];
const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const SPECS = {
    password: { title: 'Password policy', fields: [
        { k: 'min_length', label: 'Minimum length', type: 'number', min: 15, max: 64, hint: 'At least 15 characters (no composition rules, per NIST SP 800-63B).' },
        { k: 'max_length', label: 'Maximum length', type: 'number', min: 64, max: 256 },
        { k: 'compromised_check', label: 'Compromised-password check', type: 'select', options: [['local', 'Local blocklist'], ['hibp', 'Local + Have I Been Pwned (k-anonymity)'], ['off', 'Off (not recommended)']] },
        { k: 'reset_ttl_minutes', label: 'Reset link lifetime (minutes)', type: 'number', min: 10, max: 1440 },
    ] },
    lockout: { title: 'Account lockout', fields: [
        { k: 'max_attempts', label: 'Failed attempts before lock', type: 'number', min: 3, max: 20 },
        { k: 'lock_minutes', label: 'Lock duration (minutes)', type: 'number', min: 1, max: 1440, hint: 'Doubles progressively on repeated locks.' },
        { k: 'alert_threshold', label: 'Raise security alert after N failures', type: 'number', min: 3, max: 100 },
    ] },
    mfa: { title: 'Multi-factor authentication', fields: [
        { k: 'mandatory_privileged', label: 'Mandatory for Super Admin and Admin', type: 'bool', locked: true, hint: 'Always on. It cannot be disabled from the UI.' },
        { k: 'mandatory_general', label: 'Mandatory for all other users', type: 'bool' },
        { k: 'recovery_codes', label: 'Recovery codes issued', type: 'number', min: 8, max: 16 },
    ] },
    session: { title: 'Sessions', fields: [
        { k: 'idle_minutes', label: 'Idle timeout (minutes)', type: 'number', min: 5, max: 240 },
        { k: 'absolute_minutes', label: 'Absolute timeout (minutes)', type: 'number', min: 30, max: 1440 },
        { k: 'max_concurrent', label: 'Max concurrent sessions per user', type: 'number', min: 1, max: 20, hint: 'The oldest session is revoked when exceeded.' },
    ] },
    ip_rules: { title: 'IP allow-list and access hours', fields: [
        { k: 'enabled', label: 'Enforce IP allow-list', type: 'bool' },
        { k: 'allowed_cidrs', label: 'Allowed networks (one CIDR per line)', type: 'lines', hint: 'e.g. 203.0.113.0/24 or 2001:db8::/32' },
        { k: 'apply_to_types', label: 'Apply to user types', type: 'types' },
        { k: 'access_hours_enabled', label: 'Restrict sign-in to access hours', type: 'bool' },
        { k: 'access_hours_start', label: 'From', type: 'time' },
        { k: 'access_hours_end', label: 'Until', type: 'time' },
        { k: 'access_days', label: 'Days', type: 'days' },
        { k: 'timezone', label: 'Time zone', type: 'text' },
    ] },
    account: { title: 'Account lifecycle', fields: [
        { k: 'inactivity_days', label: 'Dormant after (days without login)', type: 'number', min: 7, max: 3650 },
        { k: 'expiry_reminder_days', label: 'Expiry reminder (days before)', type: 'number', min: 1, max: 90 },
        { k: 'default_expiry_days', label: 'Default account validity (days, empty = none)', type: 'number', min: 1, max: 3650, nullable: true },
    ] },
    auth: { title: 'Sign-in methods', fields: [
        { k: 'login_with_email', label: 'Sign in with email', type: 'bool', locked: true, hint: 'Always on.' },
        { k: 'login_with_username', label: 'Sign in with username', type: 'bool' },
        { k: 'sso_enabled', label: 'Single sign-on (SAML/OIDC)', type: 'bool', locked: true, hint: 'Not available in this build (P2 adapter).' },
    ] },
    notifications: { title: 'Notifications', fields: [
        { k: 'channels', label: 'Channels', type: 'multi', options: [['in_app', 'In-app'], ['email', 'Email']] },
        { k: 'expiry_reminders', label: 'Send account expiry reminders', type: 'bool' },
        { k: 'role_change_notices', label: 'Notify users when their roles change', type: 'bool' },
    ] },
    retention: { title: 'Data retention', fields: [
        { k: 'audit_days', label: 'Audit log retention (days)', type: 'number', min: 365, max: 7300 },
        { k: 'login_events_days', label: 'Login event retention (days)', type: 'number', min: 90, max: 3650 },
        { k: 'export_hours', label: 'Export file lifetime (hours)', type: 'number', min: 1, max: 168 },
        { k: 'legal_hold', label: 'Legal hold (suspend all pruning)', type: 'bool' },
    ] },
    user_types: { title: 'User types', fields: [] },
};

const drafts = ref({});
watch(() => props.policies, (p) => {
    drafts.value = Object.fromEntries(Object.entries(p).map(([k, v]) => {
        const val = JSON.parse(JSON.stringify(v.value));
        if (k === 'ip_rules') val.allowed_cidrs = (val.allowed_cidrs || []).join('\n');
        return [k, val];
    }));
}, { immediate: true, deep: true });

const canEdit = computed(() => props.page.actions.configure);
const confirmKey = ref(null);
const busy = ref(false);
const errors = ref({});
function toPayload(key) {
    const v = JSON.parse(JSON.stringify(drafts.value[key]));
    if (key === 'ip_rules') v.allowed_cidrs = v.allowed_cidrs.split(/\s+/).map((s) => s.trim()).filter(Boolean);
    for (const f of SPECS[key]?.fields || []) {
        if (f.type === 'number') v[f.k] = v[f.k] === '' || v[f.k] === null ? (f.nullable ? null : v[f.k]) : Number(v[f.k]);
    }
    return v;
}
async function save(payload) {
    busy.value = true; errors.value = {};
    const key = confirmKey.value;
    const url = `/iam/commands/${props.page.id.replace('.', '/')}/configure`;
    const res = await command('post', url, { key, version: props.policies[key].version, value: toPayload(key), ...payload });
    busy.value = false;
    if (res.ok) confirmKey.value = null; else errors.value = res.errors;
}
function toggleIn(list, v) { const i = list.indexOf(v); if (i >= 0) list.splice(i, 1); else list.push(v); }
const fieldError = (k) => Object.entries(errors.value).filter(([e]) => e === `value.${k}` || e.startsWith(`value.${k}.`) || e === k || e.startsWith(`${k}.`)).map(([, m]) => m).join(' ');

// MFA reset (mfa-policy page only)
const resetTarget = ref(null);
async function mfaReset(payload) {
    busy.value = true; errors.value = {};
    const res = await command('post', '/iam/commands/mfa-policy/reset', { membership_id: resetTarget.value.id, ...payload });
    busy.value = false;
    if (res.ok) resetTarget.value = null; else errors.value = res.errors;
}
const canReset = computed(() => props.page.actions.reset);
</script>

<template>
    <Head :title="page.title" />
    <PageHeader :title="page.title" subtitle="Changes are versioned, require a reason and are written to the audit log." />

    <div v-if="page.id === 'ip-rules'" class="mb-4 flex items-center gap-2 rounded-lg bg-sky-50 px-4 py-3 text-sm text-sky-800"><Info class="size-4" /> Your current IP is <code class="font-mono">{{ extra.currentIp }}</code>. Make sure it is allowed before enforcing, or you may lock yourself out.</div>

    <section v-for="(p, key) in policies" :key="key" class="card mb-6">
        <div class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
            <div><h2 class="font-semibold text-slate-900">{{ SPECS[key]?.title || key }}</h2><p class="text-xs text-slate-500">Version {{ p.version }}<span v-if="p.updated_at"> · updated {{ dateTime(p.updated_at) }}</span><span v-else> · using defaults</span></p></div>
            <button v-if="canEdit" class="btn-primary btn-sm" @click="errors = {}; confirmKey = key"><Save class="size-4" /> Save</button>
        </div>

        <!-- User types: label + landing page per type -->
        <div v-if="key === 'user_types'" class="overflow-x-auto p-6">
            <table class="w-full"><thead><tr><th class="th">Type</th><th class="th">Display label</th><th class="th">Landing page</th><th class="th text-right">Users</th></tr></thead>
                <tbody><tr v-for="t in TYPES" :key="t" class="border-t border-slate-100">
                    <td class="td"><TypeBadge :type="t" /></td>
                    <td class="td"><input v-model="drafts.user_types[t].label" class="input" :disabled="!canEdit" :aria-label="`${typeLabels[t]} label`" maxlength="60" /></td>
                    <td class="td"><select v-model="drafts.user_types[t].landing" class="input" :disabled="!canEdit" :aria-label="`${typeLabels[t]} landing page`"><option v-for="l in extra.landingPages" :key="l" :value="l">{{ l }}</option></select></td>
                    <td class="td text-right">{{ extra.counts?.[t] ?? 0 }}</td>
                </tr></tbody>
            </table>
            <p class="mt-3 text-xs text-slate-500">The five base types are fixed; their privilege level does not change with the label.</p>
        </div>

        <div v-else class="grid grid-cols-1 gap-5 p-6 md:grid-cols-2">
            <div v-for="f in SPECS[key]?.fields || []" :key="f.k" :class="['lines', 'types', 'days'].includes(f.type) ? 'md:col-span-2' : ''">
                <template v-if="f.type === 'bool'">
                    <label class="flex items-start gap-3"><input v-model="drafts[key][f.k]" type="checkbox" class="mt-1" :disabled="!canEdit || f.locked" />
                        <span><span class="text-sm font-medium text-slate-800">{{ f.label }}</span><span v-if="f.hint" class="block text-xs text-slate-500">{{ f.hint }}</span></span></label>
                </template>
                <template v-else>
                    <label class="label" :for="`${key}-${f.k}`">{{ f.label }}</label>
                    <input v-if="f.type === 'number'" :id="`${key}-${f.k}`" v-model="drafts[key][f.k]" type="number" :min="f.min" :max="f.max" class="input" :disabled="!canEdit" />
                    <input v-else-if="f.type === 'time'" :id="`${key}-${f.k}`" v-model="drafts[key][f.k]" type="time" class="input" :disabled="!canEdit" />
                    <input v-else-if="f.type === 'text'" :id="`${key}-${f.k}`" v-model="drafts[key][f.k]" class="input" :disabled="!canEdit" />
                    <select v-else-if="f.type === 'select'" :id="`${key}-${f.k}`" v-model="drafts[key][f.k]" class="input" :disabled="!canEdit"><option v-for="[v, l] in f.options" :key="v" :value="v">{{ l }}</option></select>
                    <textarea v-else-if="f.type === 'lines'" :id="`${key}-${f.k}`" v-model="drafts[key][f.k]" rows="4" class="input h-auto py-2 font-mono text-sm" :disabled="!canEdit"></textarea>
                    <div v-else-if="f.type === 'types'" class="flex flex-wrap gap-3"><label v-for="t in TYPES" :key="t" class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="drafts[key][f.k].includes(t)" :disabled="!canEdit" @change="toggleIn(drafts[key][f.k], t)" />{{ typeLabels[t] }}</label></div>
                    <div v-else-if="f.type === 'days'" class="flex flex-wrap gap-3"><label v-for="(d, i) in DAYS" :key="d" class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="drafts[key][f.k].includes(i)" :disabled="!canEdit" @change="toggleIn(drafts[key][f.k], i)" />{{ d }}</label></div>
                    <div v-else-if="f.type === 'multi'" class="flex flex-wrap gap-3"><label v-for="[v, l] in f.options" :key="v" class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="drafts[key][f.k].includes(v)" :disabled="!canEdit" @change="toggleIn(drafts[key][f.k], v)" />{{ l }}</label></div>
                    <p v-if="f.hint" class="mt-1 text-xs text-slate-500">{{ f.hint }}</p>
                </template>
                <p v-if="confirmKey === null && fieldError(f.k)" class="mt-1 text-xs text-red-600">{{ fieldError(f.k) }}</p>
            </div>
        </div>
    </section>

    <section v-if="page.id === 'mfa-policy'" class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <div class="card p-5">
            <h2 class="mb-1 font-semibold">Active users without MFA</h2><p class="mb-3 text-xs text-slate-500">Privileged users are listed first; they are forced to enrol at next sign-in.</p>
            <p v-if="!extra.withoutMfa.length" class="text-sm text-slate-500">Everyone in your scope has enrolled.</p>
            <ul v-else class="max-h-80 divide-y divide-slate-100 overflow-auto text-sm"><li v-for="u in extra.withoutMfa" :key="u.id" class="flex items-center justify-between py-2"><Link :href="`/iam/users/${u.id}`" class="hover:text-brand">{{ u.name }}</Link><TypeBadge :type="u.user_type" /></li></ul>
        </div>
        <div class="card p-5">
            <h2 class="mb-1 font-semibold">Reset a user's MFA</h2><p class="mb-3 text-xs text-slate-500">For lost devices. Requires re-authentication and a reason. Privileged users need independent approval, which is not available in this build.</p>
            <ul class="max-h-80 divide-y divide-slate-100 overflow-auto text-sm"><li v-for="u in extra.withMfa" :key="u.id" class="flex items-center justify-between py-2">
                <span>{{ u.name }} <TypeBadge :type="u.user_type" /></span>
                <button v-if="canReset" class="btn-ghost btn-sm text-red-700" :disabled="['super_admin', 'admin'].includes(u.user_type)" :title="['super_admin', 'admin'].includes(u.user_type) ? 'Privileged: requires approval (not available)' : ''" @click="errors = {}; resetTarget = u"><ShieldOff class="size-4" /> Reset</button>
            </li></ul>
        </div>
    </section>

    <ConfirmDialog :open="!!confirmKey" :title="`Save ${SPECS[confirmKey]?.title || ''}`" message="The new policy applies immediately." confirm-label="Save policy" :busy="busy" :errors="errors" @close="confirmKey = null" @confirm="save" />
    <ConfirmDialog :open="!!resetTarget" :title="`Reset MFA for ${resetTarget?.name}`" message="Removes their authenticator and recovery codes and signs them out everywhere." danger confirm-label="Reset MFA" :busy="busy" :errors="errors" @close="resetTarget = null" @confirm="mfaReset" />
</template>
