<script setup>
import { computed, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { Search } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';

const props = defineProps({ permissions: Array, page: Object });
const q = ref('');
const mod = ref('');
const showDeprecated = ref(false);
const modules = computed(() => [...new Set(props.permissions.map((p) => p.module))]);
const rows = computed(() => props.permissions.filter((p) => (showDeprecated.value || !p.deprecated) && (!mod.value || p.module === mod.value)
    && (!q.value || (p.key + p.label).toLowerCase().includes(q.value.toLowerCase()))));
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Permission catalog" :subtitle="`${permissions.length} permissions registered from application manifests (read-only; sync with php artisan iam:sync-catalog).`" />
    <div class="card mb-4 flex flex-wrap items-center gap-3 p-4">
        <div class="relative min-w-60 flex-1"><Search class="absolute top-3 left-3 size-4 text-slate-400" /><input v-model="q" class="input pl-9" placeholder="Search key or label" aria-label="Search permissions" /></div>
        <select v-model="mod" class="input w-48" aria-label="Module"><option value="">All modules</option><option v-for="m in modules" :key="m">{{ m }}</option></select>
        <label class="flex items-center gap-2 text-sm"><input v-model="showDeprecated" type="checkbox" /> Show deprecated</label>
    </div>
    <div class="card overflow-x-auto">
        <table class="w-full"><thead><tr><th class="th">Key</th><th class="th">Label</th><th class="th">Module</th><th class="th">Priority</th><th class="th">Source</th><th class="th">Used by roles</th></tr></thead>
            <tbody><tr v-for="p in rows" :key="p.key" class="border-t border-slate-100" :class="p.deprecated ? 'opacity-50' : ''">
                <td class="td font-mono text-xs">{{ p.key }}<span v-if="p.sensitive" class="chip ml-2 bg-amber-50 text-amber-700">sensitive</span><span v-if="p.deprecated" class="chip ml-2 bg-slate-100">deprecated</span></td>
                <td class="td">{{ p.label }}</td><td class="td">{{ p.module }}</td><td class="td">{{ p.priority }}</td><td class="td text-slate-500">{{ p.source }}</td><td class="td">{{ p.roles }}</td>
            </tr></tbody>
        </table>
    </div>
</template>
