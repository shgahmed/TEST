<script setup>
import { ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { Download } from 'lucide-vue-next';
import PageHeader from '../../../Components/PageHeader.vue';
import { command } from '../../../lib/command.js';
defineProps({ roles: Array, page: Object });
const busy = ref(false);
async function exportCsv() { busy.value = true; await command('post', '/iam/commands/reports/roles/export', {}); busy.value = false; }
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Role report" subtitle="Active roles by membership, grants, explicit denies and sensitive permissions.">
        <button v-if="page.actions.export" class="btn-secondary" :disabled="busy" @click="exportCsv"><Download class="size-4" /> Export CSV</button>
    </PageHeader>
    <div class="card overflow-x-auto">
        <table class="w-full"><thead><tr><th class="th">Role</th><th class="th text-right">Active members</th><th class="th text-right">Allows</th><th class="th text-right">Denies</th><th class="th text-right">Sensitive allows</th></tr></thead>
            <tbody><tr v-for="r in roles" :key="r.id" class="border-t border-slate-100">
                <td class="td"><Link :href="`/iam/roles/${r.id}`" class="font-medium hover:text-brand">{{ r.name }}</Link><span v-if="r.protected" class="chip ml-2 bg-slate-100 text-slate-600">System</span></td>
                <td class="td text-right">{{ r.members }}</td><td class="td text-right">{{ r.allows }}</td><td class="td text-right">{{ r.denies }}</td>
                <td class="td text-right"><span :class="r.sensitive ? 'font-semibold text-amber-700' : ''">{{ r.sensitive }}</span></td>
            </tr></tbody>
        </table>
    </div>
</template>
