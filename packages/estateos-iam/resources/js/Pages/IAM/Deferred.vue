<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { Construction } from 'lucide-vue-next';
defineProps({ deferred: Object, page: Object });
</script>

<template>
    <Head :title="page.title" />
    <div class="card mx-auto mt-10 max-w-xl p-10 text-center">
        <div class="mx-auto mb-4 flex size-14 items-center justify-center rounded-full bg-amber-50 text-amber-600"><Construction class="size-7" /></div>
        <h1 class="text-xl font-semibold text-slate-900">{{ page.title }} is not available in this build</h1>
        <p class="mt-2 text-sm text-slate-600">{{ deferred.reason }}</p>
        <p class="mt-1 text-xs text-slate-500">Priority {{ page.priority }} · no actions on this screen are enabled, and its commands are not registered on the server.</p>
        <Link href="/iam/dashboard" class="btn-secondary mt-6">Back to dashboard</Link>
    </div>
</template>
