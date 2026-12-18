<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeader from '../../../Components/PageHeader.vue';
import UserForm from '../../../Components/UserForm.vue';
import { submitForm } from '../../../lib/command.js';

const props = defineProps({ membershipId: Number, version: Number, values: Object, fieldModes: Object, isSelf: Boolean, options: Object, page: Object });

const blank = { username: '', employee_id: '', phone: '', designation: '', department: '', manager_user_id: '', remarks: '', expires_at: '' };
const original = { ...blank, ...Object.fromEntries(Object.entries(props.values).map(([k, v]) => [k, v ?? ''])) };
const form = useForm({ ...original, reason: '', version: props.version, roles: [] });

function submit() {
    form.transform((d) => {
        const out = { ...d };
        delete out.roles;
        delete out.email;
        // Never send fields the viewer may not write (server re-checks anyway).
        const map = { employee_id: 'iam.user.employee_id', phone: 'iam.user.phone', remarks: 'iam.user.remarks', manager_user_id: 'iam.user.manager' };
        for (const [field, key] of Object.entries(map)) if (props.fieldModes[key] !== 'editable') delete out[field];
        return out;
    });
    submitForm(form, 'patch', `/iam/commands/users/edit/edit/${props.membershipId}`);
}
</script>

<template>
    <Head :title="page.title" />
    <PageHeader :title="`Edit ${values.name}`" subtitle="Changes are versioned and audited. If someone else saved first you will be asked to reload." />
    <UserForm :form="form" :options="options" mode="edit" :field-modes="fieldModes" :is-self="isSelf" :membership-id="membershipId" :original="original" @submit="submit">
        <template #cancel><Link :href="`/iam/users/${membershipId}`" class="btn-ghost">Cancel</Link></template>
    </UserForm>
</template>
