<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const recovery = ref(false);
const form = useForm({ code: '', recovery_code: '' });
function submit() {
    form.transform((d) => (recovery.value ? { recovery_code: d.recovery_code } : { code: d.code })).post('/two-factor-challenge', { onFinish: () => form.reset() });
}
</script>

<template>
    <Head title="Two-factor verification" />
    <div class="card p-8">
        <h1 class="text-2xl font-semibold text-slate-900">Two-factor verification</h1>
        <p class="mt-1 text-sm text-slate-500">{{ recovery ? 'Enter one of your single-use recovery codes.' : 'Enter the 6-digit code from your authenticator app.' }}</p>
        <form class="mt-6 space-y-4" @submit.prevent="submit">
            <div v-if="!recovery">
                <label for="code" class="label">Authentication code</label>
                <input id="code" v-model="form.code" class="input text-center text-lg tracking-[0.5em]" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" autofocus required />
            </div>
            <div v-else>
                <label for="recovery_code" class="label">Recovery code</label>
                <input id="recovery_code" v-model="form.recovery_code" class="input" autocomplete="off" autofocus required />
            </div>
            <p v-if="form.errors.code || form.errors.recovery_code" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ form.errors.code || form.errors.recovery_code }}</p>
            <button class="btn-primary w-full" :disabled="form.processing">Verify</button>
            <button type="button" class="w-full text-sm text-brand hover:underline" @click="recovery = !recovery">{{ recovery ? 'Use an authentication code' : 'Use a recovery code' }}</button>
        </form>
    </div>
</template>
