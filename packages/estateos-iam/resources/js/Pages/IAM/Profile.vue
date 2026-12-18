<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { KeyRound, ShieldCheck, MonitorSmartphone, SlidersHorizontal } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import FormField from '../../Components/FormField.vue';
import StatusBadge from '../../Components/StatusBadge.vue';
import TypeBadge from '../../Components/TypeBadge.vue';
import { initials, relative, date } from '../../lib/format.js';

const props = defineProps({ profile: Object, memberships: Array, page: Object });
const form = useForm({ name: props.profile.name, phone: props.profile.phone || '' });
function save() { form.patch('/iam/commands/profile/edit', { preserveScroll: true }); }
const links = [['/account/password', 'Change password', KeyRound], ['/account/mfa', 'Multi-factor authentication', ShieldCheck], ['/account/sessions', 'My sessions', MonitorSmartphone], ['/account/preferences', 'Preferences', SlidersHorizontal]];
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="My profile" subtitle="Your own identity. Roles, scopes and status are managed by your administrator." />
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <section class="card p-6 lg:col-span-2">
            <div class="mb-6 flex items-center gap-4"><div class="flex size-14 items-center justify-center rounded-full bg-indigo-100 text-lg font-semibold text-brand">{{ initials(profile.name) }}</div>
                <div><p class="font-semibold">{{ profile.email }}</p><p class="text-sm text-slate-500">Last sign-in {{ relative(profile.last_login_at) }} · MFA {{ profile.mfa ? 'on' : 'off' }}</p></div></div>
            <form class="grid grid-cols-1 gap-5 md:grid-cols-2" @submit.prevent="save">
                <FormField id="p-name" label="Full name" required :error="form.errors.name"><input id="p-name" v-model="form.name" class="input" maxlength="120" autocomplete="name" /></FormField>
                <FormField id="p-phone" label="Mobile number" :error="form.errors.phone"><input id="p-phone" v-model="form.phone" class="input" autocomplete="tel" /></FormField>
                <FormField id="p-email" label="Email" hint="Contact your administrator to change your login email."><input id="p-email" :value="profile.email" class="input" disabled /></FormField>
                <FormField id="p-user" label="Username"><input id="p-user" :value="profile.username || '—'" class="input" disabled /></FormField>
                <FormField id="p-des" label="Designation"><input id="p-des" :value="profile.designation || '—'" class="input" disabled /></FormField>
                <FormField id="p-dep" label="Department"><input id="p-dep" :value="profile.department || '—'" class="input" disabled /></FormField>
                <div class="md:col-span-2"><button class="btn-primary" :disabled="form.processing || !form.isDirty">{{ form.processing ? 'Saving…' : 'Save profile' }}</button></div>
            </form>
        </section>
        <div class="space-y-6">
            <section class="card p-5"><h2 class="mb-3 font-semibold">Security</h2>
                <nav class="space-y-1"><Link v-for="[href, label, icon] in links" :key="href" :href="href" class="flex items-center gap-3 rounded-lg px-3 py-2 text-sm hover:bg-slate-50"><component :is="icon" class="size-4 text-slate-500" />{{ label }}</Link></nav>
                <p class="mt-3 text-xs text-slate-500">Password last changed {{ profile.password_changed_at ? relative(profile.password_changed_at) : 'never' }}.</p></section>
            <section class="card p-5"><h2 class="mb-3 font-semibold">Organizations</h2>
                <ul class="space-y-3 text-sm"><li v-for="(m, i) in memberships" :key="i"><p class="font-medium">{{ m.organization }} <span v-if="m.current" class="chip bg-indigo-50 text-brand">current</span></p>
                    <div class="mt-1 flex items-center gap-2"><TypeBadge :type="m.user_type" /><StatusBadge :status="m.status" /><span v-if="m.expires_at" class="text-xs text-slate-500">until {{ date(m.expires_at) }}</span></div></li></ul></section>
        </div>
    </div>
</template>
