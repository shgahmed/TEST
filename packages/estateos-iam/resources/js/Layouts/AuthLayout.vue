<script setup>
import { Building2, ShieldCheck } from 'lucide-vue-next';
</script>

<template>
    <div class="grid min-h-screen lg:grid-cols-2">
        <div class="relative hidden flex-col justify-between bg-navy p-12 text-white lg:flex">
            <div class="flex items-center gap-3">
                <div class="flex size-10 items-center justify-center rounded-lg bg-brand"><Building2 class="size-5" /></div>
                <div>
                    <div class="text-lg font-semibold">EstateOS</div>
                    <div class="text-sm text-slate-400">Property Management</div>
                </div>
            </div>
            <div class="max-w-md">
                <ShieldCheck class="mb-6 size-10 text-indigo-400" />
                <h2 class="text-3xl leading-tight font-semibold">Identity &amp; Access Management</h2>
                <p class="mt-4 text-slate-400">Least-privilege access across organizations, properties and buildings. Every sensitive action is verified on the server and recorded in a tamper-evident audit trail.</p>
            </div>
            <p class="text-xs text-slate-500">Authorized use only. Activity is monitored and audited.</p>
        </div>
        <div class="flex items-center justify-center bg-canvas p-6">
            <div class="w-full max-w-md">
                <slot />
            </div>
        </div>
    </div>
</template>
