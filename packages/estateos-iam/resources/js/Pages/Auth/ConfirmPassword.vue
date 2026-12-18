<script setup>
import { Head, useForm } from '@inertiajs/vue3';
const form = useForm({ password: '' });
</script>

<template>
    <Head title="Confirm password" />
    <div class="card p-8">
        <h1 class="text-2xl font-semibold text-slate-900">Confirm your password</h1>
        <p class="mt-1 text-sm text-slate-500">This is a secure area. Confirm your password to continue.</p>
        <form class="mt-6 space-y-4" @submit.prevent="form.post('/user/confirm-password', { onFinish: () => form.reset() })">
            <input v-model="form.password" type="password" class="input" autocomplete="current-password" aria-label="Password" required autofocus />
            <p v-if="form.errors.password" class="text-sm text-red-600">{{ form.errors.password }}</p>
            <button class="btn-primary w-full" :disabled="form.processing">Confirm</button>
        </form>
    </div>
</template>
