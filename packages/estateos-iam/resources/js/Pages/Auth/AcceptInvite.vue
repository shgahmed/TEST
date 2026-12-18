<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import PasswordMeter from '../../Components/PasswordMeter.vue';
const props = defineProps({ token: String, valid: Boolean, email: String, name: String, policy: Object });
const form = useForm({ password: '', password_confirmation: '' });
</script>

<template>
    <Head title="Accept invitation" />
    <div class="card p-8">
        <template v-if="valid">
            <h1 class="text-2xl font-semibold text-slate-900">Welcome, {{ name }}</h1>
            <p class="mt-1 text-sm text-slate-500">Set a password for <strong>{{ email }}</strong>. This link works once.</p>
            <form class="mt-6 space-y-4" @submit.prevent="form.post(`/invite/${token}`, { onFinish: () => form.reset() })">
                <div>
                    <label for="password" class="label">Password</label>
                    <input id="password" v-model="form.password" type="password" class="input" autocomplete="new-password" required autofocus />
                    <PasswordMeter :value="form.password" :min="policy?.min_length || 15" />
                    <p v-if="form.errors.password" class="mt-1 text-xs text-red-600" role="alert">{{ form.errors.password }}</p>
                </div>
                <div>
                    <label for="password_confirmation" class="label">Confirm password</label>
                    <input id="password_confirmation" v-model="form.password_confirmation" type="password" class="input" autocomplete="new-password" required />
                </div>
                <p v-if="form.errors.token" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{{ form.errors.token }}</p>
                <button class="btn-primary w-full" :disabled="form.processing">Activate account</button>
            </form>
        </template>
        <template v-else>
            <h1 class="text-2xl font-semibold text-slate-900">Invitation unavailable</h1>
            <p class="mt-2 text-sm text-slate-600">This invitation link is invalid, already used, or expired. Ask your administrator to send a new one.</p>
            <Link href="/login" class="btn-secondary mt-6 w-full">Go to sign in</Link>
        </template>
    </div>
</template>
