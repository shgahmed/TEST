<script setup>
import { ref } from 'vue';
import axios from 'axios';
import { ShieldAlert } from 'lucide-vue-next';
import Modal from './Modal.vue';
import { stepUp } from '../lib/command.js';

const password = ref('');
const busy = ref(false);

async function confirm() {
    busy.value = true;
    stepUp.error = null;
    try {
        await axios.post('/user/confirm-password', { password: password.value }, { headers: { Accept: 'application/json' } });
        password.value = '';
        stepUp.open = false;
        const retry = stepUp.retry;
        stepUp.retry = null;
        retry?.();
    } catch (e) {
        stepUp.error = e.response?.status === 429 ? 'Too many attempts. Wait a minute and try again.' : (e.response?.data?.errors?.password?.[0] || 'The password is incorrect.');
    } finally {
        busy.value = false;
    }
}
function close() {
    stepUp.open = false;
    stepUp.retry = null;
    password.value = '';
}
</script>

<template>
    <Modal :open="stepUp.open" title="Confirm it's you" description="This is a sensitive operation. Re-enter your password to continue." size="sm" @close="close">
        <form id="step-up-form" @submit.prevent="confirm">
            <div class="mb-3 flex items-center gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800"><ShieldAlert class="size-4" /> Confirmation stays valid for 15 minutes.</div>
            <label class="label" for="step-up-password">Password</label>
            <input id="step-up-password" v-model="password" type="password" class="input" autocomplete="current-password" autofocus required />
            <p v-if="stepUp.error" class="mt-2 text-sm text-red-600" role="alert">{{ stepUp.error }}</p>
        </form>
        <template #footer>
            <button class="btn-secondary" type="button" @click="close">Cancel</button>
            <button class="btn-primary" type="submit" form="step-up-form" :disabled="busy || !password">{{ busy ? 'Verifying…' : 'Confirm' }}</button>
        </template>
    </Modal>
</template>
