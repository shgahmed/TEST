<script setup>
import { ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ShieldCheck, Copy, Download } from 'lucide-vue-next';
import PageHeader from '../../../Components/PageHeader.vue';
import { command, submitForm } from '../../../lib/command.js';
import { dateTime } from '../../../lib/format.js';

const props = defineProps({ mfa: Object, recoveryCodes: Array, page: Object });
const busy = ref(false);
async function enroll() { busy.value = true; await command('post', '/iam/commands/profile/mfa/enroll', {}); busy.value = false; }
async function regenerate() {
    if (!window.confirm('Generate new recovery codes? Your current codes will stop working.')) return;
    busy.value = true; await command('post', '/iam/commands/profile/mfa/recover', {}); busy.value = false;
}
const form = useForm({ code: '' });
function confirmCode() { submitForm(form, 'post', '/iam/commands/profile/mfa/confirm', { onFinish: () => form.reset() }); }
const copied = ref(false);
async function copyCodes() { await navigator.clipboard.writeText(props.recoveryCodes.join('\n')); copied.value = true; }
function downloadCodes() {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([props.recoveryCodes.join('\n') + '\n'], { type: 'text/plain' }));
    a.download = 'estateos-recovery-codes.txt';
    a.click();
    URL.revokeObjectURL(a.href);
}
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Multi-factor authentication" subtitle="Use an authenticator app (TOTP) to protect your account." />
    <div v-if="mfa.required && !mfa.enabled" class="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800" role="alert">MFA is required for your account. Complete enrolment to continue using EstateOS.</div>

    <section v-if="recoveryCodes?.length" class="card mb-6 max-w-2xl border-emerald-200 p-6">
        <h2 class="font-semibold text-emerald-800">Your recovery codes</h2>
        <p class="mt-1 text-sm text-slate-600">Each code works once if you lose your device. They are shown only now — store them somewhere safe.</p>
        <ul class="mt-4 grid grid-cols-2 gap-2 rounded-lg bg-slate-50 p-4 font-mono text-sm"><li v-for="c in recoveryCodes" :key="c">{{ c }}</li></ul>
        <div class="mt-4 flex gap-2"><button class="btn-secondary btn-sm" @click="copyCodes"><Copy class="size-4" /> {{ copied ? 'Copied' : 'Copy' }}</button><button class="btn-secondary btn-sm" @click="downloadCodes"><Download class="size-4" /> Download</button></div>
    </section>

    <section class="card max-w-2xl p-6">
        <template v-if="mfa.enabled">
            <div class="flex items-center gap-3"><ShieldCheck class="size-8 text-emerald-600" /><div><p class="font-semibold">MFA is on</p><p class="text-sm text-slate-500">Enabled {{ dateTime(mfa.confirmed_at) }} · {{ mfa.recovery_remaining }} recovery codes remaining</p></div></div>
            <button v-if="page.actions.recover" class="btn-secondary mt-6" :disabled="busy" @click="regenerate">Regenerate recovery codes</button>
            <p class="mt-4 text-xs text-slate-500">Lost your device and codes? Ask an administrator to reset your MFA (privileged accounts follow a separate recovery procedure).</p>
        </template>
        <template v-else-if="mfa.pending">
            <h2 class="font-semibold">1. Scan this QR code</h2>
            <div class="my-4 inline-block rounded-lg border border-slate-200 bg-white p-3" v-html="mfa.qr_svg"></div>
            <p class="text-sm text-slate-600">Or enter this setup key manually: <code class="rounded bg-slate-100 px-2 py-1 font-mono text-sm break-all select-all">{{ mfa.setup_key }}</code></p>
            <h2 class="mt-6 font-semibold">2. Enter the 6-digit code</h2>
            <form class="mt-3 flex max-w-sm gap-2" @submit.prevent="confirmCode">
                <input v-model="form.code" class="input font-mono tracking-widest" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="\d{6}" aria-label="Authentication code" placeholder="123456" />
                <button class="btn-primary" :disabled="form.processing || form.code.length !== 6">Confirm</button>
            </form>
            <p v-if="form.errors.code" class="mt-2 text-sm text-red-600" role="alert">{{ form.errors.code }}</p>
        </template>
        <template v-else>
            <p class="text-sm text-slate-600">MFA is off. Enabling it requires your password and an authenticator app such as Microsoft Authenticator, Google Authenticator or 1Password.</p>
            <button v-if="page.actions.enroll" class="btn-primary mt-4" :disabled="busy" @click="enroll"><ShieldCheck class="size-4" /> Enable MFA</button>
        </template>
    </section>
</template>
