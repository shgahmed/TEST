<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import PageHeader from '../../../Components/PageHeader.vue';
import FormField from '../../../Components/FormField.vue';

const props = defineProps({ preferences: Object, options: Object, page: Object });
const form = useForm({ ...props.preferences, landing_page: props.preferences.landing_page || '' });
function save() { form.transform((d) => ({ ...d, landing_page: d.landing_page || null })).patch('/iam/commands/profile/preferences/edit', { preserveScroll: true }); }
function toggle(c) { const i = form.notification_channels.indexOf(c); if (i >= 0) form.notification_channels.splice(i, 1); else form.notification_channels.push(c); }
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Preferences" subtitle="Personal display and notification settings." />
    <form class="card grid max-w-3xl grid-cols-1 gap-5 p-6 md:grid-cols-2" @submit.prevent="save">
        <FormField id="pl" label="Language" :error="form.errors.locale"><select id="pl" v-model="form.locale" class="input"><option value="en">English</option><option value="bn">বাংলা (Bangla)</option></select></FormField>
        <FormField id="pt" label="Time zone" :error="form.errors.timezone" hint="All times are stored in UTC and shown in this zone."><select id="pt" v-model="form.timezone" class="input"><option v-for="t in options.timezones" :key="t">{{ t }}</option></select></FormField>
        <FormField id="pd" label="Date format" :error="form.errors.date_format"><select id="pd" v-model="form.date_format" class="input"><option v-for="d in options.date_formats" :key="d">{{ d }}</option></select></FormField>
        <FormField id="pth" label="Theme" :error="form.errors.theme" hint="Light theme only in this build; the choice is stored."><select id="pth" v-model="form.theme" class="input"><option value="light">Light</option><option value="dark">Dark</option><option value="system">System</option></select></FormField>
        <FormField id="plp" label="Landing page after sign-in" :error="form.errors.landing_page" class="md:col-span-2"><select id="plp" v-model="form.landing_page" class="input"><option value="">Default for my user type</option><option v-for="l in options.landing" :key="l.value" :value="l.value">{{ l.label }}</option></select></FormField>
        <div class="md:col-span-2"><span class="label">Notification channels</span>
            <div class="flex gap-4 text-sm"><label class="flex items-center gap-2"><input type="checkbox" :checked="form.notification_channels.includes('in_app')" @change="toggle('in_app')" /> In-app</label><label class="flex items-center gap-2"><input type="checkbox" :checked="form.notification_channels.includes('email')" @change="toggle('email')" /> Email</label></div>
            <p class="mt-1 text-xs text-slate-500">Mandatory security notices (password, MFA, lockout) are always delivered.</p></div>
        <div class="md:col-span-2"><button class="btn-primary" :disabled="form.processing || !form.isDirty">{{ form.processing ? 'Saving…' : 'Save preferences' }}</button></div>
    </form>
</template>
