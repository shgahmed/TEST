<script setup>
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    LayoutDashboard, Users, ShieldCheck, Database, GitPullRequestArrow, Lock, ScrollText, BarChart3, Settings, UserCircle,
    ChevronDown, ChevronsLeft, Bell, Search, Building2, LogOut, Menu, X, Download, CheckCircle2, AlertTriangle, XCircle, Clock,
} from 'lucide-vue-next';
import StepUpDialog from '../Components/StepUpDialog.vue';
import { relative, dateTime } from '../lib/format.js';

const page = usePage();
const auth = computed(() => page.props.auth);
const nav = computed(() => page.props.nav || []);
const flash = computed(() => page.props.flash || {});
const meta = computed(() => page.props.page || {});

const groupIcons = {
    Dashboard: LayoutDashboard, 'User Management': Users, 'Role & Permission': ShieldCheck, 'Data Access Control': Database,
    'Approval Management': GitPullRequestArrow, 'Security Management': Lock, 'Audit & Monitoring': ScrollText,
    'Access Reports': BarChart3, 'IAM Settings': Settings, 'Self Service': UserCircle,
};

const collapsed = ref(false);
const mobileOpen = ref(false);
const openGroups = ref({});
watch(nav, (groups) => {
    for (const g of groups) if (g.items.some((i) => i.active)) openGroups.value[g.label] = true;
}, { immediate: true });
function toggleGroup(label) {
    openGroups.value[label] = !openGroups.value[label];
}

const menu = ref(null); // 'org' | 'bell' | 'exports' | 'profile'
function toggleMenu(name) {
    menu.value = menu.value === name ? null : name;
    if (name === 'bell' && menu.value === 'bell' && page.props.notifications?.unread) {
        router.post(route('iam.notifications.read'), {}, { preserveScroll: true, preserveState: true, only: ['notifications'] });
    }
}
function closeMenus(e) {
    if (!e.target.closest('[data-menu]')) menu.value = null;
}
function onKey(e) {
    if (e.key === 'Escape') { menu.value = null; mobileOpen.value = false; }
}
onMounted(() => { document.addEventListener('click', closeMenus); document.addEventListener('keydown', onKey); });
onBeforeUnmount(() => { document.removeEventListener('click', closeMenus); document.removeEventListener('keydown', onKey); });

function switchOrg(id) {
    menu.value = null;
    if (id === auth.value.organization.id) return;
    router.post(route('iam.context.switch'), { organization_id: id });
}

const q = ref('');
function search() {
    if (!q.value.trim()) return;
    router.get('/iam/users', { q: q.value.trim() });
}
const canSearchUsers = computed(() => nav.value.some((g) => g.items.some((i) => i.id === 'users')));

// Toasts from flash
const toasts = ref([]);
let tid = 0;
watch(flash, (f) => {
    for (const kind of ['success', 'warning', 'error']) {
        if (f?.[kind]) {
            const id = ++tid;
            toasts.value.push({ id, kind, text: f[kind] });
            setTimeout(() => (toasts.value = toasts.value.filter((t) => t.id !== id)), kind === 'error' ? 9000 : 5000);
        }
    }
}, { immediate: true });

function logout() {
    router.post('/logout');
}

// Minimal route() helper for package code (Ziggy not required).
function route(name) {
    return { 'iam.notifications.read': '/iam/notifications/read', 'iam.context.switch': '/iam/context' }[name];
}
</script>

<template>
    <Head :title="meta.title" />
    <div class="flex min-h-screen bg-canvas">
        <!-- Sidebar -->
        <div v-if="mobileOpen" class="fixed inset-0 z-30 bg-slate-900/50 lg:hidden" @click="mobileOpen = false" />
        <aside
            :class="[collapsed ? 'lg:w-[72px]' : 'lg:w-60', mobileOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0']"
            class="fixed inset-y-0 left-0 z-40 flex w-64 flex-col bg-navy text-slate-300 transition-all duration-200 lg:sticky lg:top-0 lg:h-screen"
            aria-label="Main navigation"
        >
            <div class="flex h-16 items-center gap-3 border-b border-white/10 px-4">
                <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand text-white"><Building2 class="size-5" /></div>
                <div v-show="!collapsed" class="min-w-0">
                    <div class="truncate text-[15px] font-semibold text-white">EstateOS</div>
                    <div class="truncate text-xs text-slate-400">Identity &amp; Access</div>
                </div>
                <button class="ml-auto rounded p-1 text-slate-400 hover:text-white lg:hidden" aria-label="Close navigation" @click="mobileOpen = false"><X class="size-5" /></button>
            </div>
            <nav class="flex-1 overflow-y-auto px-2 py-3">
                <div v-for="group in nav" :key="group.label" class="mb-1">
                    <button
                        class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-[13px] font-medium text-slate-300 hover:bg-white/5 hover:text-white"
                        :aria-expanded="!!openGroups[group.label]"
                        :title="collapsed ? group.label : undefined"
                        @click="collapsed ? ((collapsed = false), (openGroups[group.label] = true)) : toggleGroup(group.label)"
                    >
                        <component :is="groupIcons[group.label] || Settings" class="size-[18px] shrink-0" />
                        <span v-show="!collapsed" class="flex-1 truncate">{{ group.label }}</span>
                        <ChevronDown v-show="!collapsed" class="size-4 transition" :class="openGroups[group.label] ? 'rotate-180' : ''" />
                    </button>
                    <ul v-show="openGroups[group.label] && !collapsed" class="mt-0.5 mb-1 space-y-0.5 pl-9">
                        <li v-for="item in group.items" :key="item.id">
                            <Link
                                :href="item.href"
                                class="flex items-center justify-between rounded-md px-3 py-1.5 text-[13px] transition"
                                :class="item.active ? 'bg-brand text-white' : 'text-slate-400 hover:bg-white/5 hover:text-white'"
                                :aria-current="item.active ? 'page' : undefined"
                            >
                                <span class="truncate">{{ item.label }}</span>
                                <span v-if="item.deferred" class="ml-2 rounded bg-white/10 px-1.5 text-[10px] text-slate-300" title="Planned for a later phase">{{ item.priority }}</span>
                            </Link>
                        </li>
                    </ul>
                </div>
            </nav>
            <button class="hidden items-center gap-2 border-t border-white/10 px-5 py-3 text-xs text-slate-400 hover:text-white lg:flex" @click="collapsed = !collapsed">
                <ChevronsLeft class="size-4 transition" :class="collapsed ? 'rotate-180' : ''" />
                <span v-show="!collapsed">Collapse</span>
            </button>
        </aside>

        <!-- Main -->
        <div class="flex min-w-0 flex-1 flex-col">
            <header class="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-slate-200 bg-white/95 px-4 backdrop-blur lg:px-8">
                <button class="rounded-lg p-2 text-slate-600 hover:bg-slate-100 lg:hidden" aria-label="Open navigation" @click="mobileOpen = true"><Menu class="size-5" /></button>
                <nav aria-label="Breadcrumb" class="hidden min-w-0 text-sm text-slate-500 md:block">
                    <ol class="flex items-center gap-2">
                        <li>IAM</li>
                        <li v-if="meta.group" aria-hidden="true">/</li>
                        <li v-if="meta.group" class="truncate">{{ meta.group }}</li>
                        <li aria-hidden="true">/</li>
                        <li class="truncate font-medium text-slate-800" aria-current="page">{{ meta.title }}</li>
                    </ol>
                </nav>
                <form v-if="canSearchUsers" class="relative ml-auto hidden w-72 xl:block" role="search" @submit.prevent="search">
                    <Search class="pointer-events-none absolute top-2.5 left-3 size-4 text-slate-400" />
                    <input v-model="q" class="input h-9 pl-9" placeholder="Search users by name, email, ID…" aria-label="Search users" />
                </form>
                <div class="ml-auto flex items-center gap-1 xl:ml-2">
                    <!-- Organization context -->
                    <div class="relative" data-menu>
                        <button class="btn-secondary h-9 max-w-[220px]" :aria-expanded="menu === 'org'" aria-haspopup="listbox" @click="toggleMenu('org')">
                            <Building2 class="size-4 shrink-0 text-slate-500" />
                            <span class="truncate">{{ auth.organization.name }}</span>
                            <ChevronDown class="size-4 shrink-0 text-slate-400" />
                        </button>
                        <div v-if="menu === 'org'" class="absolute right-0 mt-2 w-72 card p-1 shadow-lg" role="listbox" aria-label="Organization">
                            <p class="px-3 py-2 text-xs text-slate-500">Organization context</p>
                            <button v-for="o in auth.organizations" :key="o.id" role="option" :aria-selected="o.id === auth.organization.id"
                                class="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left text-sm hover:bg-slate-50" @click="switchOrg(o.id)">
                                {{ o.name }} <CheckCircle2 v-if="o.id === auth.organization.id" class="size-4 text-brand" />
                            </button>
                        </div>
                    </div>
                    <!-- Exports -->
                    <div v-if="page.props.exports?.length" class="relative" data-menu>
                        <button class="relative rounded-lg p-2 text-slate-600 hover:bg-slate-100" aria-label="Exports" @click="toggleMenu('exports')"><Download class="size-5" /></button>
                        <div v-if="menu === 'exports'" class="absolute right-0 mt-2 w-80 card p-2 shadow-lg">
                            <p class="px-2 pb-2 text-xs text-slate-500">Your recent exports (links expire)</p>
                            <div v-for="e in page.props.exports" :key="e.id" class="flex items-center justify-between rounded-lg px-2 py-2 text-sm hover:bg-slate-50">
                                <div>
                                    <div class="font-medium text-slate-700">{{ e.type }}</div>
                                    <div class="text-xs text-slate-500">{{ relative(e.created_at) }} · {{ e.status }}<span v-if="e.rows !== null"> · {{ e.rows }} rows</span></div>
                                </div>
                                <a v-if="e.url" :href="e.url" class="btn-secondary btn-sm">Download</a>
                                <Clock v-else-if="e.status === 'queued' || e.status === 'running'" class="size-4 text-amber-600" />
                            </div>
                            <button class="mt-1 w-full rounded-lg px-2 py-1.5 text-xs text-brand hover:bg-slate-50" @click="router.reload({ only: ['exports'] })">Refresh</button>
                        </div>
                    </div>
                    <!-- Notifications -->
                    <div class="relative" data-menu>
                        <button class="relative rounded-lg p-2 text-slate-600 hover:bg-slate-100" :aria-label="`Notifications (${page.props.notifications?.unread || 0} unread)`" @click="toggleMenu('bell')">
                            <Bell class="size-5" />
                            <span v-if="page.props.notifications?.unread" class="absolute top-1 right-1 flex size-4 items-center justify-center rounded-full bg-red-600 text-[10px] font-semibold text-white">{{ Math.min(page.props.notifications.unread, 9) }}</span>
                        </button>
                        <div v-if="menu === 'bell'" class="absolute right-0 mt-2 w-96 card shadow-lg">
                            <p class="border-b border-slate-100 px-4 py-3 text-sm font-semibold">Notifications</p>
                            <ul class="max-h-96 divide-y divide-slate-100 overflow-y-auto">
                                <li v-for="n in page.props.notifications.items" :key="n.id" class="px-4 py-3">
                                    <div class="flex items-start gap-2">
                                        <span v-if="n.mandatory" class="chip bg-amber-50 text-amber-700">Security</span>
                                        <p class="text-sm font-medium text-slate-800">{{ n.title }}</p>
                                    </div>
                                    <p v-if="n.body" class="mt-1 line-clamp-2 text-xs text-slate-500">{{ n.body }}</p>
                                    <p class="mt-1 text-xs text-slate-400">{{ dateTime(n.created_at) }}</p>
                                </li>
                                <li v-if="!page.props.notifications.items.length" class="px-4 py-6 text-center text-sm text-slate-500">No notifications</li>
                            </ul>
                        </div>
                    </div>
                    <!-- Profile -->
                    <div class="relative" data-menu>
                        <button class="flex items-center gap-2 rounded-lg py-1 pr-2 pl-1 hover:bg-slate-100" :aria-expanded="menu === 'profile'" @click="toggleMenu('profile')">
                            <span class="flex size-9 items-center justify-center rounded-full bg-navy text-sm font-semibold text-white">{{ auth.user.initials }}</span>
                            <span class="hidden text-left md:block">
                                <span class="block text-sm leading-tight font-semibold text-slate-800">{{ auth.user.name }}</span>
                                <span class="block text-xs text-slate-500">{{ auth.membership.type_label }}</span>
                            </span>
                            <ChevronDown class="hidden size-4 text-slate-400 md:block" />
                        </button>
                        <div v-if="menu === 'profile'" class="absolute right-0 mt-2 w-56 card p-1 shadow-lg">
                            <Link href="/account/profile" class="block rounded-lg px-3 py-2 text-sm hover:bg-slate-50">My profile</Link>
                            <Link href="/account/mfa" class="block rounded-lg px-3 py-2 text-sm hover:bg-slate-50">Security &amp; MFA</Link>
                            <Link href="/account/sessions" class="block rounded-lg px-3 py-2 text-sm hover:bg-slate-50">My sessions</Link>
                            <Link href="/account/preferences" class="block rounded-lg px-3 py-2 text-sm hover:bg-slate-50">Preferences</Link>
                            <button class="flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm text-red-600 hover:bg-red-50" @click="logout"><LogOut class="size-4" /> Sign out</button>
                        </div>
                    </div>
                </div>
            </header>

            <main class="flex-1 px-4 py-6 lg:px-8">
                <div v-if="flash.invite_url_dev" class="mb-4 rounded-lg border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-900" role="status">
                    <strong>Local development only:</strong> the invitation email was written to the mail log. Single-use link:
                    <a :href="flash.invite_url_dev" class="break-all underline">{{ flash.invite_url_dev }}</a>
                </div>
                <div v-if="flash.bulk_errors?.length" class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">
                    <p class="font-medium">Some rows were not changed:</p>
                    <ul class="mt-1 list-disc pl-5"><li v-for="(e, i) in flash.bulk_errors" :key="i">#{{ e.id }} — {{ e.error }}</li></ul>
                </div>
                <slot />
            </main>
        </div>

        <!-- Toasts -->
        <div class="pointer-events-none fixed right-4 bottom-4 z-50 flex w-96 max-w-[calc(100vw-2rem)] flex-col gap-2" aria-live="polite">
            <div v-for="t in toasts" :key="t.id" class="pointer-events-auto flex items-start gap-3 rounded-xl border bg-white p-4 text-sm shadow-lg"
                :class="{ 'border-emerald-200': t.kind === 'success', 'border-amber-200': t.kind === 'warning', 'border-red-200': t.kind === 'error' }">
                <CheckCircle2 v-if="t.kind === 'success'" class="size-5 shrink-0 text-emerald-600" />
                <AlertTriangle v-else-if="t.kind === 'warning'" class="size-5 shrink-0 text-amber-600" />
                <XCircle v-else class="size-5 shrink-0 text-red-600" />
                <p class="flex-1 text-slate-700">{{ t.text }}</p>
                <button class="text-slate-400 hover:text-slate-600" aria-label="Dismiss" @click="toasts = toasts.filter((x) => x.id !== t.id)"><X class="size-4" /></button>
            </div>
        </div>
        <StepUpDialog />
    </div>
</template>
