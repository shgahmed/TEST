<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Eye, EyeOff } from 'lucide-vue-next';
import { ref } from 'vue';

defineProps({ status: String, canResetPassword: Boolean });
const form = useForm({ email: '', password: '', remember: false });
const show = ref(false);
function submit() {
    form.post('/login', { onFinish: () => form.reset('password') });
}
</script>

<template>
    <Head title="Sign in" />
    <div class="card p-8">
        <h1 class="text-2xl font-semibold text-slate-900">Sign in</h1>
        <p class="mt-1 text-sm text-slate-500">Use your verified email address or username.</p>
        <div v-if="status" class="mt-4 rounded-lg bg-indigo-50 px-3 py-2 text-sm text-indigo-800" role="status">{{ status }}</div>
        <form class="mt-6 space-y-4" @submit.prevent="submit">
            <div>
                <label for="email" class="label">Email or username</label>
                <input id="email" v-model="form.email" class="input" autocomplete="username" autofocus required :aria-invalid="!!form.errors.email" aria-describedby="login-error" />
            </div>
            <div>
                <div class="flex items-center justify-between">
                    <label for="password" class="label">Password</label>
                    <Link v-if="canResetPassword" href="/forgot-password" class="text-sm text-brand hover:underline">Forgot password?</Link>
                </div>
                <div class="relative">
                    <input id="password" v-model="form.password" :type="show ? 'text' : 'password'" class="input pr-10" autocomplete="current-password" required />
                    <button type="button" class="absolute top-2.5 right-3 text-slate-400 hover:text-slate-600" :aria-label="show ? 'Hide password' : 'Show password'" @click="show = !show">
                        <EyeOff v-if="show" class="size-5" /><Eye v-else class="size-5" />
                    </button>
                </div>
            </div>
            <p v-if="form.errors.email || form.errors.password" id="login-error" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ form.errors.email || form.errors.password }}</p>
            <label class="flex items-center gap-2 text-sm text-slate-600"><input v-model="form.remember" type="checkbox" /> Keep me signed in on this device</label>
            <button class="btn-primary w-full" :disabled="form.processing">{{ form.processing ? 'Signing in…' : 'Sign in' }}</button>
        </form>
        <p class="mt-6 text-center text-xs text-slate-500">Accounts are created by invitation only.</p>
    </div>
</template>
