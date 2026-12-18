<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { ShieldCheck, ShieldAlert, KeyRound, MonitorSmartphone, Globe, Bell, LogIn, CalendarClock } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import StatCard from '../../Components/StatCard.vue';
import { dateTime, relative } from '../../lib/format.js';

const props = defineProps({ metrics: Object, alerts: Array, recentFailures: Array, page: Object });
const sev = { critical: 'bg-red-600 text-white', high: 'bg-red-100 text-red-700', medium: 'bg-amber-100 text-amber-800', low: 'bg-slate-100 text-slate-600' };
const links = [
    ['/iam/security/password-policy', 'Password & lockout', KeyRound], ['/iam/security/mfa', 'MFA policy', ShieldCheck], ['/iam/sessions', 'Active sessions', MonitorSmartphone],
    ['/iam/security/ip-rules', 'IP & access hours', Globe], ['/iam/security/alerts', 'Security alerts', Bell], ['/iam/audit/login-history', 'Login history', LogIn],
];
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Security overview" subtitle="Posture for the users inside your data scope." />
    <div class="mb-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
        <StatCard label="MFA coverage" :value="metrics.mfa.coverage === null ? 'N/A' : `${metrics.mfa.coverage}%`" :sub="`${metrics.mfa.enrolled} of ${metrics.mfa.eligible} eligible accounts`" :icon="ShieldCheck" tone="emerald" href="/iam/security/mfa" />
        <StatCard label="Failed logins today" :value="metrics.security.failed_today" :icon="ShieldAlert" tone="red" href="/iam/audit/login-history?event=login_failed&range=today" />
        <StatCard label="Open alerts" :value="metrics.security.open_alerts" :icon="Bell" tone="amber" href="/iam/security/alerts" />
        <StatCard label="Active sessions" :value="metrics.kpis.sessions" :icon="MonitorSmartphone" tone="indigo" href="/iam/sessions" />
    </div>
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <section class="card p-5 lg:col-span-2">
            <div class="mb-3 flex items-center justify-between"><h2 class="font-semibold">Open alerts</h2><Link href="/iam/security/alerts" class="text-sm text-brand">View all</Link></div>
            <p v-if="!alerts.length" class="text-sm text-slate-500">No open alerts.</p>
            <ul v-else class="divide-y divide-slate-100">
                <li v-for="a in alerts" :key="a.id" class="flex items-center justify-between gap-3 py-2.5 text-sm"><div class="flex items-center gap-2"><span class="chip capitalize" :class="sev[a.severity]">{{ a.severity }}</span><span class="font-medium">{{ a.title }}</span></div><span class="text-slate-500">{{ relative(a.created_at) }}</span></li>
            </ul>
            <h2 class="mt-6 mb-3 font-semibold">Recent failed sign-ins</h2>
            <p v-if="!recentFailures.length" class="text-sm text-slate-500">None recorded.</p>
            <table v-else class="w-full text-sm"><thead><tr><th class="th">When</th><th class="th">User</th><th class="th">Reason</th><th class="th">IP</th></tr></thead>
                <tbody><tr v-for="(f, i) in recentFailures" :key="i" class="border-t border-slate-100"><td class="td">{{ dateTime(f.created_at) }}</td><td class="td">{{ f.name || 'Unknown account' }}</td><td class="td">{{ f.reason }}</td><td class="td font-mono text-xs">{{ f.ip_address }}</td></tr></tbody></table>
        </section>
        <section class="card h-fit p-5">
            <h2 class="mb-3 font-semibold">Controls</h2>
            <nav class="space-y-1"><Link v-for="[href, label, icon] in links" :key="href" :href="href" class="flex items-center gap-3 rounded-lg px-3 py-2 text-sm text-slate-700 hover:bg-slate-50"><component :is="icon" class="size-4 text-slate-500" />{{ label }}</Link></nav>
            <div class="mt-4 flex items-center gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800"><CalendarClock class="size-4" /> {{ metrics.security.expiring_30d }} account(s) expire within 30 days.</div>
        </section>
    </div>
</template>
