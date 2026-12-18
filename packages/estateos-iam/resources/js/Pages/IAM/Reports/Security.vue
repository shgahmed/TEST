<script setup>
import { ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { Download, ShieldAlert, Moon, CalendarClock, ShieldX, LogIn } from 'lucide-vue-next';
import PageHeader from '../../../Components/PageHeader.vue';
import StatCard from '../../../Components/StatCard.vue';
import TypeBadge from '../../../Components/TypeBadge.vue';
import { command } from '../../../lib/command.js';
import { date, relative } from '../../../lib/format.js';

const props = defineProps({ summary: Object, mfaGaps: Array, dormant: Array, expiring: Array, page: Object });
const busy = ref(false);
async function exportCsv() { busy.value = true; await command('post', '/iam/commands/reports/security/export', {}); busy.value = false; }
const sections = [
    ['MFA not enrolled', 'mfaGaps', '/iam/users?status=active&mfa=disabled'],
    ['Dormant accounts (no login in 90 days)', 'dormant', '/iam/users?status=active&last_login=dormant'],
    ['Expiring within 30 days', 'expiring', '/iam/users?expiry=30d'],
];
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Security report" subtitle="Hygiene findings for users in your data scope.">
        <button v-if="page.actions.export" class="btn-secondary" :disabled="busy" @click="exportCsv"><Download class="size-4" /> Export CSV</button>
    </PageHeader>
    <div class="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-5">
        <StatCard label="Privileged without MFA" :value="summary.privileged_mfa_gaps" :icon="ShieldX" tone="red" />
        <StatCard label="All users without MFA" :value="summary.mfa_gaps" :icon="ShieldAlert" tone="amber" />
        <StatCard label="Dormant" :value="summary.dormant" :icon="Moon" tone="slate" />
        <StatCard label="Expiring (30d)" :value="summary.expiring" :icon="CalendarClock" tone="indigo" />
        <StatCard label="Failed logins (7d)" :value="summary.failed_7d" :icon="LogIn" tone="red" />
    </div>
    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <section v-for="[title, key, href] in sections" :key="key" class="card p-5">
            <div class="mb-3 flex items-center justify-between"><h2 class="font-semibold">{{ title }}</h2><Link :href="href" class="text-sm text-brand">Open list</Link></div>
            <p v-if="!props[key].length" class="text-sm text-slate-500">None.</p>
            <ul v-else class="divide-y divide-slate-100 text-sm">
                <li v-for="u in props[key]" :key="u.id" class="flex items-center justify-between gap-2 py-2"><Link :href="`/iam/users/${u.id}`" class="font-medium hover:text-brand">{{ u.name }}</Link>
                    <span class="flex items-center gap-2"><TypeBadge :type="u.user_type" /><span class="text-xs text-slate-500">{{ key === 'expiring' ? date(u.expires_at) : relative(u.last_login_at) }}</span></span></li>
            </ul>
        </section>
    </div>
</template>
