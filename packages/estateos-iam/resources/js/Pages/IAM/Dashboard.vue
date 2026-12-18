<script setup>
import { computed } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { Users, UserCheck, UserX, Lock, CalendarX, Monitor, ShieldCheck, Zap, UserPlus, CalendarClock, ShieldAlert, ClipboardCheck, History, RefreshCw } from 'lucide-vue-next';
import StatCard from '../../Components/StatCard.vue';
import EmptyState from '../../Components/EmptyState.vue';
import { dateTime, relative, typeLabels, humanize } from '../../lib/format.js';

const props = defineProps({ metrics: Object, recent: Array, links: Object, timezone: String, page: Object });
const k = computed(() => props.metrics.kpis);
const pct = (v) => (v === null || v === undefined ? '' : `(${v}%)`);
const usersLink = (f) => (props.links.users ? '/iam/users?' + new URLSearchParams(f).toString() : null);

// Primary user type distribution (mutually exclusive).
const typeOrder = ['general', 'external', 'admin', 'super_admin', 'read_only'];
const typeColors = { general: '#4F46E5', external: '#14B8A6', admin: '#3B82F6', super_admin: '#F59E0B', read_only: '#94A3B8' };
const types = computed(() => typeOrder.filter((t) => props.metrics.user_types[t]).map((t) => ({ t, n: props.metrics.user_types[t] })));
const typeTotal = computed(() => types.value.reduce((a, b) => a + b.n, 0));
const donut = computed(() => ({
    series: types.value.map((x) => x.n),
    options: {
        chart: { type: 'donut', fontFamily: 'inherit' }, labels: types.value.map((x) => typeLabels[x.t]),
        colors: types.value.map((x) => typeColors[x.t]), legend: { show: false }, dataLabels: { enabled: false }, stroke: { width: 2 },
        plotOptions: { pie: { donut: { size: '72%', labels: { show: true, total: { show: true, label: 'Users', fontSize: '13px', color: '#64748B', formatter: () => typeTotal.value } } } } },
        tooltip: { y: { formatter: (v) => `${v} users` } },
    },
}));

const trend = computed(() => ({
    series: [
        { name: 'Successful logins', data: props.metrics.login_trend.map((d) => d.success) },
        { name: 'Failed logins', data: props.metrics.login_trend.map((d) => d.failed) },
    ],
    options: {
        chart: { type: 'area', toolbar: { show: false }, fontFamily: 'inherit', zoom: { enabled: false } },
        colors: ['#4F46E5', '#DC2626'], stroke: { curve: 'straight', width: 2 }, markers: { size: 4 },
        fill: { type: 'gradient', gradient: { opacityFrom: 0.18, opacityTo: 0.02 } }, dataLabels: { enabled: false },
        xaxis: { categories: props.metrics.login_trend.map((d) => d.label), axisBorder: { show: false }, axisTicks: { show: false } },
        yaxis: { min: 0, forceNiceScale: true, labels: { style: { colors: '#64748B' } } }, grid: { borderColor: '#E2E8F0', strokeDashArray: 3 },
        legend: { position: 'top', horizontalAlign: 'right', fontSize: '13px' },
        tooltip: { x: { formatter: (_, { dataPointIndex }) => props.metrics.login_trend[dataPointIndex]?.date } },
    },
}));

const mfa = computed(() => props.metrics.mfa);
const action = computed(() => props.metrics.action_center);
const activityIcon = (e) => (e.startsWith('user.created') ? UserPlus : e.startsWith('role') || e.startsWith('permission') ? ShieldCheck : e.includes('deactivate') || e.includes('lock') ? Lock : History);
const describe = (r) => {
    const s = r.subject_label ? `“${r.subject_label}”` : '';
    const map = { 'user.created': `User ${s} created`, 'role.updated': `Role ${s} updated`, 'role.permissions_changed': `Permissions changed for ${s}`,
        'user.deactivate': `User ${s} deactivated`, 'role.assigned': `Role assigned to ${s}`, 'user.locked': `User ${s} locked` };
    return map[r.event] || `${humanize(r.event)} ${s}`;
};
</script>

<template>
    <div>
        <div class="mb-6 flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
            <div>
                <h1 class="text-2xl font-semibold text-slate-900">Identity &amp; Access Management</h1>
                <p class="mt-1 text-sm text-slate-500">Manage users, roles, permissions and system access securely</p>
            </div>
            <div class="flex items-center gap-2 text-xs text-slate-500">
                Last updated {{ dateTime(metrics.generated_at) }} · {{ timezone }}
                <button class="btn-ghost btn-sm" aria-label="Refresh metrics" @click="router.reload({ only: ['metrics', 'recent'] })"><RefreshCw class="size-4" /></button>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6">
            <StatCard :value="k.total" label="Total Users" :sub="k.pending || k.suspended ? `incl. ${k.pending} pending · ${k.suspended} suspended` : 'Excludes archived'" :icon="Users" tone="indigo" :href="usersLink({})" />
            <StatCard :value="k.active" label="Active Users" :sub="pct(k.pct.active)" :icon="UserCheck" tone="emerald" :href="usersLink({ status: 'active' })" />
            <StatCard :value="k.inactive" label="Inactive Users" :sub="pct(k.pct.inactive)" :icon="UserX" tone="slate" :href="usersLink({ status: 'inactive' })" />
            <StatCard :value="k.locked" label="Locked Users" :sub="pct(k.pct.locked)" :icon="Lock" tone="red" :href="usersLink({ status: 'locked' })" />
            <StatCard :value="k.expired" label="Expired Users" :sub="pct(k.pct.expired)" :icon="CalendarX" tone="amber" :href="usersLink({ status: 'expired' })" />
            <StatCard :value="k.sessions" label="Active Sessions" sub="Unrevoked, not timed out" :icon="Monitor" tone="sky" :href="links.sessions ? '/iam/sessions' : null" />
        </div>

        <div class="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-3">
            <section class="card p-5" aria-labelledby="dist-h">
                <h2 id="dist-h" class="font-semibold text-slate-900">User distribution by primary type</h2>
                <div v-if="typeTotal" class="mt-2 flex flex-col items-center gap-4 sm:flex-row">
                    <apexchart type="donut" width="220" :options="donut.options" :series="donut.series" aria-hidden="true" />
                    <ul class="w-full space-y-2.5 text-sm">
                        <li v-for="x in types" :key="x.t" class="flex items-center justify-between gap-3">
                            <span class="flex items-center gap-2"><span class="size-2.5 rounded-full" :style="{ background: typeColors[x.t] }" />{{ typeLabels[x.t] }}</span>
                            <span class="text-slate-600 tabular-nums">{{ x.n }} ({{ ((x.n * 100) / typeTotal).toFixed(1) }}%)</span>
                        </li>
                    </ul>
                </div>
                <EmptyState v-else title="No users in scope" />
            </section>

            <section class="card p-5" aria-labelledby="mfa-h">
                <h2 id="mfa-h" class="flex items-center gap-2 font-semibold text-slate-900"><ShieldCheck class="size-5 text-brand" /> MFA (Multi-Factor Authentication)</h2>
                <div class="mt-6">
                    <div class="text-4xl font-semibold text-slate-900 tabular-nums">{{ mfa.coverage === null ? 'N/A' : mfa.coverage + '%' }}</div>
                    <div class="mt-1 text-sm text-slate-600">MFA enrolled — eligible active human accounts</div>
                    <div class="mt-5 h-3 rounded-full bg-slate-100" role="progressbar" :aria-valuenow="mfa.coverage ?? 0" aria-valuemin="0" aria-valuemax="100" aria-label="MFA coverage">
                        <div class="h-3 rounded-full bg-emerald-500" :style="{ width: (mfa.coverage ?? 0) + '%' }" />
                    </div>
                    <div class="mt-3 text-sm text-slate-600">{{ mfa.enrolled }} of {{ mfa.eligible }} users</div>
                    <div class="mt-5 grid grid-cols-3 gap-2 text-center text-xs">
                        <div class="rounded-lg bg-slate-50 p-2"><div class="text-lg font-semibold text-slate-900">{{ metrics.security.failed_today }}</div>Failed logins today</div>
                        <Link :href="links.alerts ? '/iam/security/alerts' : '#'" class="rounded-lg bg-slate-50 p-2 hover:bg-slate-100"><div class="text-lg font-semibold text-red-600">{{ metrics.security.open_alerts }}</div>Open alerts</Link>
                        <Link :href="usersLink({ expiry: '30d' }) || '#'" class="rounded-lg bg-slate-50 p-2 hover:bg-slate-100"><div class="text-lg font-semibold text-amber-600">{{ metrics.security.expiring_30d }}</div>Expiring ≤30d</Link>
                    </div>
                </div>
            </section>

            <section class="card p-5" aria-labelledby="trend-h">
                <h2 id="trend-h" class="font-semibold text-slate-900">Login activity — last 7 days</h2>
                <apexchart type="area" height="250" :options="trend.options" :series="trend.series" />
                <table class="sr-only"><caption>Logins per day</caption><tr v-for="d in metrics.login_trend" :key="d.date"><th>{{ d.date }}</th><td>{{ d.success }} successful</td><td>{{ d.failed }} failed</td></tr></table>
            </section>
        </div>

        <div class="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-3">
            <section class="card p-5" aria-labelledby="ac-h">
                <h2 id="ac-h" class="flex items-center gap-2 font-semibold text-slate-900"><Zap class="size-5 text-amber-500" /> Action center</h2>
                <ul class="mt-4 divide-y divide-slate-100">
                    <li><Link :href="usersLink({ status: 'pending' }) || '#'" class="flex items-center justify-between py-3 text-sm hover:text-brand"><span class="flex items-center gap-3"><UserPlus class="size-5 text-indigo-500" />Pending user activations</span><span class="chip bg-red-50 text-red-700">{{ action.pending_users }}</span></Link></li>
                    <li><Link :href="usersLink({ expiry: '30d' }) || '#'" class="flex items-center justify-between py-3 text-sm hover:text-brand"><span class="flex items-center gap-3"><CalendarClock class="size-5 text-indigo-500" />Accounts expiring within 30 days</span><span class="chip bg-red-50 text-red-700">{{ action.expiring_30d }}</span></Link></li>
                    <li><Link :href="links.alerts ? '/iam/security/alerts' : '#'" class="flex items-center justify-between py-3 text-sm hover:text-brand"><span class="flex items-center gap-3"><ShieldAlert class="size-5 text-indigo-500" />Security alerts requiring review</span><span class="chip bg-red-50 text-red-700">{{ action.open_alerts }}</span></Link></li>
                    <li class="flex items-center justify-between py-3 text-sm text-slate-500" title="Access reviews are a P2 feature"><span class="flex items-center gap-3"><ClipboardCheck class="size-5 text-slate-400" />Pending permission reviews</span><span class="chip bg-slate-100 text-slate-500">Not available</span></li>
                </ul>
            </section>

            <section class="card p-5" aria-labelledby="ra-h">
                <div class="flex items-center justify-between">
                    <h2 id="ra-h" class="flex items-center gap-2 font-semibold text-slate-900"><History class="size-5 text-indigo-500" /> Recent IAM activities</h2>
                    <Link v-if="links.audit" href="/iam/audit-logs" class="text-sm font-medium text-brand hover:underline">View all →</Link>
                </div>
                <ul v-if="recent.length" class="mt-4 divide-y divide-slate-100">
                    <li v-for="r in recent" :key="r.id" class="flex items-start justify-between gap-3 py-3 text-sm">
                        <span class="flex items-start gap-3"><component :is="activityIcon(r.event)" class="mt-0.5 size-4 shrink-0 text-slate-400" /><span>{{ describe(r) }}<span class="block text-xs text-slate-500">by {{ r.actor_label || 'system' }}</span></span></span>
                        <span class="shrink-0 text-xs text-slate-500">{{ relative(r.created_at) }}</span>
                    </li>
                </ul>
                <EmptyState v-else title="No recent activity" />
            </section>

            <section class="card p-5" aria-labelledby="mu-h">
                <h2 id="mu-h" class="font-semibold text-slate-900">Top accessed modules</h2>
                <p class="text-xs text-slate-500">Share of {{ metrics.module_usage.total }} audited actions · last {{ metrics.module_usage.window_days }} days</p>
                <ul v-if="metrics.module_usage.rows.length" class="mt-4 space-y-3.5">
                    <li v-for="m in metrics.module_usage.rows" :key="m.module" class="grid grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)_3rem] items-center gap-3 text-sm">
                        <span class="truncate text-slate-700">{{ m.module }}</span>
                        <span class="h-2 rounded-full bg-slate-100"><span class="block h-2 rounded-full bg-brand" :style="{ width: m.pct + '%' }" /></span>
                        <span class="text-right text-slate-600 tabular-nums">{{ m.pct }}%</span>
                    </li>
                </ul>
                <EmptyState v-else title="No module activity yet" />
            </section>
        </div>
    </div>
</template>
