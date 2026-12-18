<script setup>
import { Head } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';
import AuditTable from '../../Components/AuditTable.vue';
defineProps({ filters: Object, logs: Object, options: Object, page: Object });
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Permission history" subtitle="Role, permission, scope and field-rule changes with before/after values." />
    <AuditTable url="/iam/audit/permissions" export-url="/iam/commands/permission-history/export" :can-export="page.actions.export" :filters="filters" :logs="logs" :options="options" />
</template>
