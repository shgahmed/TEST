<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import PasswordMeter from '../../Components/PasswordMeter.vue';
const props = defineProps({ token: String, email: String, policy: Object });
const form = useForm({ token: props.token, email: props.email, password: '', password_confirmation: '' });
</script>

<template>
    <Head title="Choose a new password" />
    <div class="card p-8">
        <h1 class="text-2xl font-semibold text-slate-900">Choose a new password</h1>
        <form class="mt-6 space-y-4" @submit.prevent="form.post('/reset-password', { onFinish: () => form.reset('password', 'password_confirmation') })">
            <div>
                <label for="email" class="label">Email</label>
                <input id="email" v-model="form.email" type="email" class="input" autocomplete="username" required />
                <p v-if="form.errors.email" class="mt-1 text-xs text-red-600">{{ form.errors.email }}</p>
            </div>
            <div>
                <label for="password" class="label">New password</label>
                <input id="password" v-model="form.password" type="password" class="input" autocomplete="new-password" required />
                <PasswordMeter :value="form.password" :min="policy?.min_length || 15" />
                <p v-if="form.errors.password" class="mt-1 text-xs text-red-600">{{ form.errors.password }}</p>
            </div>
            <div>
                <label for="password_confirmation" class="label">Confirm password</label>
                <input id="password_confirmation" v-model="form.password_confirmation" type="password" class="input" autocomplete="new-password" required />
            </div>
            <button class="btn-primary w-full" :disabled="form.processing">Reset password</button>
        </form>
    </div>
</template>
