<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';
import ConfirmDialog from '../../Components/ConfirmDialog.vue';
import EmptyState from '../../Components/EmptyState.vue';
import { command } from '../../lib/command.js';

const props = defineProps({ roles: Array, role: Object, fields: Array, page: Object });
const modes = ['inherit', 'editable', 'read_only', 'masked', 'hidden'];
const labels = { inherit: 'Default (editable)', editable: 'Editable', read_only: 'Read-only', masked: 'Masked', hidden: 'Hidden' };
const draft = ref({});
watch(() => props.fields, (f) => { draft.value = Object.fromEntries(f.map((x) => [x.key, x.mode])); }, { immediate: true });
const dirty = computed(() => props.fields.some((f) => draft.value[f.key] !== f.mode));
const canEdit = computed(() => props.page.actions.configure && props.role);
const confirm = ref(false);
const busy = ref(false);
const errors = ref({});
async function save(payload) {
    busy.value = true; errors.value = {};
    const res = await command('post', '/iam/commands/field-permissions/configure', { role_id: props.role.id, fields: draft.value, ...payload });
    busy.value = false;
    if (res.ok) confirm.value = false; else errors.value = res.errors;
}
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Field permissions" subtitle="Hide, mask or make sensitive fields read-only per role. When a user has several roles the most restrictive rule wins.">
        <button v-if="canEdit" class="btn-primary" :disabled="!dirty" @click="errors = {}; confirm = true">Save</button>
    </PageHeader>
    <EmptyState v-if="!role" title="No organization roles" message="Create a role first. System roles cannot carry field rules." />
    <template v-else>
        <div class="card mb-4 p-4"><label class="label" for="fp-role">Role</label>
            <select id="fp-role" :value="role.id" class="input w-72" @change="router.get('/iam/field-permissions', { role: $event.target.value })"><option v-for="r in roles" :key="r.id" :value="r.id">{{ r.name }}</option></select></div>
        <div class="card overflow-x-auto">
            <table class="w-full"><thead><tr><th class="th">Field</th><th class="th">Module</th><th v-for="m in modes" :key="m" class="th text-center">{{ labels[m] }}</th></tr></thead>
                <tbody><tr v-for="f in fields" :key="f.key" class="border-t border-slate-100">
                    <td class="td"><p class="font-medium">{{ f.label }}</p><code class="text-xs text-slate-500">{{ f.key }}</code></td><td class="td">{{ f.module }}</td>
                    <td v-for="m in modes" :key="m" class="td text-center"><input v-model="draft[f.key]" type="radio" :name="f.key" :value="m" :disabled="!canEdit" :aria-label="`${f.label}: ${labels[m]}`" /></td>
                </tr></tbody>
            </table>
        </div>
    </template>
    <ConfirmDialog :open="confirm" :title="`Save field rules for ${role?.name}`" message="Takes effect on the next request for every user holding this role." confirm-label="Save" :busy="busy" :errors="errors" @close="confirm = false" @confirm="save" />
</template>
