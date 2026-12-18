<script setup>
defineProps({ label: String, id: String, error: String, required: Boolean, hint: String });
</script>

<template>
    <div>
        <label v-if="label" :for="id" class="label">{{ label }} <span v-if="required" class="text-red-600" aria-hidden="true">*</span></label>
        <slot />
        <p v-if="hint && !error" class="mt-1 text-xs text-slate-500">{{ hint }}</p>
        <p v-if="error" :id="id ? id + '-error' : undefined" class="mt-1 text-xs text-red-600" role="alert">{{ error }}</p>
    </div>
</template>
