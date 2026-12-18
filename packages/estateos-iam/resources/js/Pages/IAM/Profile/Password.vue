<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import PageHeader from '../../../Components/PageHeader.vue';
import FormField from '../../../Components/FormField.vue';
import PasswordMeter from '../../../Components/PasswordMeter.vue';

const props = defineProps({ policy: Object, mustChange: Boolean, page: Object });
const form = useForm({ current_password: '', password: '', password_confirmation: '' });
function save() { form.post('/iam/commands/profile/password/change', { preserveScroll: true, onFinish: () => form.reset() }); }
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Change password" subtitle="Your other sessions are signed out after a change." />
    <div v-if="mustChange" class="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800" role="alert">You must set a new password before continuing.</div>
    <form class="card max-w-xl space-y-5 p-6" @submit.prevent="save">
        <FormField id="cur" label="Current password" required :error="form.errors.current_password"><input id="cur" v-model="form.current_password" type="password" class="input" autocomplete="current-password" /></FormField>
        <FormField id="new" label="New password" required :error="form.errors.password" :hint="`At least ${policy.min_length} characters. Long passphrases are best; common or breached passwords are rejected.`">
            <input id="new" v-model="form.password" type="password" class="input" autocomplete="new-password" :maxlength="policy.max_length" />
            <PasswordMeter :value="form.password" :min="policy.min_length" />
        </FormField>
        <FormField id="conf" label="Confirm new password" required :error="form.errors.password_confirmation"><input id="conf" v-model="form.password_confirmation" type="password" class="input" autocomplete="new-password" /></FormField>
        <button class="btn-primary" :disabled="form.processing">{{ form.processing ? 'Saving…' : 'Change password' }}</button>
    </form>
</template>
