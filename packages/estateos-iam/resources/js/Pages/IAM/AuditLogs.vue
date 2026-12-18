<script setup>
import { Head } from '@inertiajs/vue3';
import PageHeader from '../../Components/PageHeader.vue';
import AuditTable from '../../Components/AuditTable.vue';
defineProps({ filters: Object, logs: Object, options: Object, page: Object });
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Audit logs" :subtitle="`${logs.meta.total} records. Append-only and hash-chained; secrets are never recorded.`" />
    <AuditTable url="/iam/audit-logs" export-url="/iam/commands/audit-logs/export" :can-export="page.actions.export" :filters="filters" :logs="logs" :options="options" />
</template>
