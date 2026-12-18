<script setup>
import { ref, watch } from 'vue';
import Modal from './Modal.vue';

/** Confirmation with mandatory (or optional) reason; emits confirm(payload). */
const props = defineProps({
    open: Boolean, title: String, message: String, confirmLabel: { type: String, default: 'Confirm' },
    danger: Boolean, reason: { type: String, default: 'required' }, // required | optional | none
    busy: Boolean, errors: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close', 'confirm']);
const text = ref('');
watch(() => props.open, (o) => { if (o) text.value = ''; });
function submit() {
    if (props.reason === 'required' && text.value.trim().length < 3) return;
    emit('confirm', { reason: text.value.trim() || undefined });
}
</script>

<template>
    <Modal :open="open" :title="title" size="sm" @close="emit('close')">
        <p v-if="message" class="text-sm text-slate-600">{{ message }}</p>
        <slot />
        <div v-if="reason !== 'none'" class="mt-4">
            <label class="label" for="confirm-reason">Reason <span v-if="reason === 'required'" class="text-red-600">*</span></label>
            <textarea id="confirm-reason" v-model="text" rows="3" maxlength="500" class="input h-auto py-2" placeholder="Recorded in the audit trail" autofocus></textarea>
            <p v-if="reason === 'required' && text && text.trim().length < 3" class="mt-1 text-xs text-slate-500">At least 3 characters.</p>
        </div>
        <p v-for="(msg, k) in errors" :key="k" class="mt-2 text-sm text-red-600" role="alert">{{ msg }}</p>
        <template #footer>
            <button class="btn-secondary" type="button" @click="emit('close')">Cancel</button>
            <button :class="danger ? 'btn-danger' : 'btn-primary'" :disabled="busy || (reason === 'required' && text.trim().length < 3)" @click="submit">{{ busy ? 'Working…' : confirmLabel }}</button>
        </template>
    </Modal>
</template>
