<script setup>
import { computed } from 'vue';
import { router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';

const props = defineProps({ meta: Object, only: Array });
const pages = computed(() => {
    const { current_page: c, last_page: l } = props.meta;
    const out = [];
    for (let p = 1; p <= l; p++) {
        if (p === 1 || p === l || Math.abs(p - c) <= 1) out.push(p);
        else if (out[out.length - 1] !== '…') out.push('…');
    }
    return out;
});
function go(p) {
    const url = new URL(window.location.href);
    url.searchParams.set('page', p);
    router.get(url.pathname + url.search, {}, { preserveScroll: true, preserveState: true, only: props.only });
}
</script>

<template>
    <div v-if="meta && meta.total" class="flex flex-col items-center justify-between gap-3 border-t border-slate-100 px-4 py-3 text-sm text-slate-500 sm:flex-row">
        <span>Showing {{ meta.from }}–{{ meta.to }} of {{ meta.total }}</span>
        <nav class="flex items-center gap-1" aria-label="Pagination">
            <button class="btn-ghost btn-sm" :disabled="meta.current_page <= 1" aria-label="Previous page" @click="go(meta.current_page - 1)"><ChevronLeft class="size-4" /></button>
            <template v-for="(p, i) in pages" :key="i">
                <span v-if="p === '…'" class="px-2">…</span>
                <button v-else class="btn-sm btn" :class="p === meta.current_page ? 'bg-brand text-white' : 'text-slate-600 hover:bg-slate-100'" :aria-current="p === meta.current_page ? 'page' : undefined" @click="go(p)">{{ p }}</button>
            </template>
            <button class="btn-ghost btn-sm" :disabled="meta.current_page >= meta.last_page" aria-label="Next page" @click="go(meta.current_page + 1)"><ChevronRight class="size-4" /></button>
        </nav>
    </div>
</template>
