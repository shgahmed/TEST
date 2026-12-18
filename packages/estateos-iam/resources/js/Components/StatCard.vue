<script setup>
import { Link } from '@inertiajs/vue3';
defineProps({ label: String, value: [String, Number], sub: String, icon: [Object, Function], tone: { type: String, default: 'indigo' }, href: String });
const tones = {
    indigo: 'bg-indigo-50 text-indigo-600', emerald: 'bg-emerald-50 text-emerald-600', slate: 'bg-slate-100 text-slate-600',
    red: 'bg-red-50 text-red-600', amber: 'bg-amber-50 text-amber-600', sky: 'bg-sky-50 text-sky-600',
};
</script>

<template>
    <component :is="href ? Link : 'div'" :href="href" class="card flex items-center gap-4 p-5 transition" :class="href ? 'hover:border-indigo-200 hover:shadow-md' : ''">
        <div class="flex size-12 shrink-0 items-center justify-center rounded-full" :class="tones[tone]"><component :is="icon" class="size-6" /></div>
        <div class="min-w-0">
            <div class="text-2xl font-semibold text-slate-900 tabular-nums">{{ value ?? '—' }}</div>
            <div class="truncate text-sm text-slate-600">{{ label }}</div>
            <div v-if="sub" class="text-xs text-slate-500">{{ sub }}</div>
        </div>
    </component>
</template>
