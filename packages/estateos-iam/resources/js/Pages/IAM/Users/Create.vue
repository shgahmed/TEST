<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeader from '../../../Components/PageHeader.vue';
import UserForm from '../../../Components/UserForm.vue';
import { submitForm } from '../../../lib/command.js';

const props = defineProps({ options: Object, defaults: Object, clone_from: Number, page: Object });

const form = useForm({
    name: '', email: '', username: '', employee_id: '', phone: '', designation: '', department: '', manager_user_id: '', remarks: '',
    user_type: props.defaults.user_type, roles: [{ role_id: '', scope: [], expires_at: '' }],
    starts_at: props.defaults.starts_at, expires_at: '', send_invite: true,
    timezone: props.defaults.timezone, locale: props.defaults.locale,
});

function submit() {
    const url = props.clone_from ? `/iam/commands/users/detail/clone/${props.clone_from}` : '/iam/commands/users/create/create';
    form.transform((d) => ({
        ...d,
        roles: props.clone_from ? undefined : d.roles.map((r) => ({
            role_id: Number(r.role_id), expires_at: r.expires_at || null,
            scope: r.scope.map((s) => ({ type: s.type, id: s.id, include_descendants: s.include_descendants !== false })),
        })),
    }));
    submitForm(form, 'post', url);
}
</script>

<template>
    <Head :title="page.title" />
    <PageHeader :title="clone_from ? 'Clone user' : 'Create user'" :subtitle="clone_from ? 'Permitted roles and scopes are copied from the source user. Credentials, MFA and sessions are never copied.' : 'Add a person to this organization with least-privilege access.'" />
    <UserForm :form="form" :options="options" mode="create" @submit="submit">
        <template #cancel><Link href="/iam/users" class="btn-ghost">Cancel</Link></template>
    </UserForm>
</template>
