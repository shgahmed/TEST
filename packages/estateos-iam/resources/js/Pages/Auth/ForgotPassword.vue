<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
defineProps({ status: String });
const form = useForm({ email: '' });
</script>

<template>
    <Head title="Forgot password" />
    <div class="card p-8">
        <h1 class="text-2xl font-semibold text-slate-900">Reset your password</h1>
        <p class="mt-1 text-sm text-slate-500">Enter your account email. If it exists, we'll send a single-use reset link.</p>
        <div v-if="status" class="mt-4 rounded-lg bg-indigo-50 px-3 py-2 text-sm text-indigo-800" role="status">If an account matches, a reset link has been sent.</div>
        <form class="mt-6 space-y-4" @submit.prevent="form.post('/forgot-password')">
            <div>
                <label for="email" class="label">Email</label>
                <input id="email" v-model="form.email" type="email" class="input" autocomplete="email" required autofocus />
            </div>
            <!-- Generic response: never reveal whether an account exists. -->
            <p v-if="form.errors.email" class="text-sm text-slate-600" role="status">If an account matches, a reset link has been sent.</p>
            <button class="btn-primary w-full" :disabled="form.processing">Send reset link</button>
            <Link href="/login" class="block text-center text-sm text-brand hover:underline">Back to sign in</Link>
        </form>
    </div>
</template>
