<script setup>
import { Inbox } from 'lucide-vue-next';
defineProps({ title: { type: String, default: 'Nothing here yet' }, message: String, icon: { type: [Object, Function], default: () => Inbox } });
</script>

<template>
    <div class="flex flex-col items-center justify-center px-6 py-14 text-center">
        <div class="mb-3 flex size-12 items-center justify-center rounded-full bg-slate-100 text-slate-400"><component :is="icon" class="size-6" /></div>
        <p class="font-medium text-slate-700">{{ title }}</p>
        <p v-if="message" class="mt-1 max-w-md text-sm text-slate-500">{{ message }}</p>
        <div class="mt-4"><slot /></div>
    </div>
</template>
