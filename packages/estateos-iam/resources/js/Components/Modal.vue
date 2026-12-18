<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { X } from 'lucide-vue-next';

const props = defineProps({ open: Boolean, title: String, size: { type: String, default: 'md' }, description: String });
const emit = defineEmits(['close']);
const panel = ref(null);
let previous = null;

const focusable = 'a[href],button:not([disabled]),textarea:not([disabled]),input:not([disabled]),select:not([disabled]),[tabindex]:not([tabindex="-1"])';

function onKey(e) {
    if (!props.open) return;
    if (e.key === 'Escape') emit('close');
    if (e.key === 'Tab' && panel.value) {
        const items = [...panel.value.querySelectorAll(focusable)];
        if (!items.length) return;
        const first = items[0], last = items[items.length - 1];
        if (e.shiftKey && document.activeElement === first) { last.focus(); e.preventDefault(); }
        else if (!e.shiftKey && document.activeElement === last) { first.focus(); e.preventDefault(); }
    }
}

watch(() => props.open, async (open) => {
    if (open) {
        previous = document.activeElement;
        document.addEventListener('keydown', onKey);
        await nextTick();
        (panel.value?.querySelector('[autofocus]') || panel.value?.querySelector(focusable))?.focus();
    } else {
        document.removeEventListener('keydown', onKey);
        previous?.focus?.(); // restore focus
    }
}, { immediate: true });
onBeforeUnmount(() => document.removeEventListener('keydown', onKey));

const widths = { sm: 'max-w-md', md: 'max-w-lg', lg: 'max-w-2xl', xl: 'max-w-4xl' };
</script>

<template>
    <Teleport to="body">
        <div v-if="open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 pt-[10vh]" @mousedown.self="emit('close')">
            <div ref="panel" role="dialog" aria-modal="true" :aria-label="title" class="card w-full shadow-xl" :class="widths[size]">
                <div class="flex items-start justify-between gap-4 border-b border-slate-100 px-6 py-4">
                    <div>
                        <h2 class="text-base font-semibold text-slate-900">{{ title }}</h2>
                        <p v-if="description" class="mt-1 text-sm text-slate-500">{{ description }}</p>
                    </div>
                    <button class="rounded p-1 text-slate-400 hover:text-slate-700" aria-label="Close" @click="emit('close')"><X class="size-5" /></button>
                </div>
                <div class="px-6 py-5"><slot /></div>
                <div v-if="$slots.footer" class="flex justify-end gap-2 border-t border-slate-100 px-6 py-4"><slot name="footer" /></div>
            </div>
        </div>
    </Teleport>
</template>
