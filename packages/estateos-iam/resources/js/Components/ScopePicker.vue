<script setup>
import { computed } from 'vue';
import { X } from 'lucide-vue-next';
import ScopeTree from './ScopeTree.vue';

/** v-model: [{type, id, name, include_descendants}] — server validates every entry again. */
const props = defineProps({ modelValue: { type: Array, default: () => [] }, options: Object, error: String, disabled: Boolean });
const emit = defineEmits(['update:modelValue']);

const selected = computed(() => Object.fromEntries(props.modelValue.map((e) => [e.type + ':' + e.id, true])));
const orgWide = computed(() => props.modelValue.some((e) => e.type === 'organization'));

function toggle(node) {
    const k = node.type + ':' + node.id;
    if (selected.value[k]) emit('update:modelValue', props.modelValue.filter((e) => e.type + ':' + e.id !== k));
    else emit('update:modelValue', [...props.modelValue.filter((e) => e.type !== 'organization'), { type: node.type, id: node.id, name: node.name, include_descendants: true }]);
}
function toggleOrg(e) {
    const o = props.options.organization;
    emit('update:modelValue', e.target.checked ? [{ type: 'organization', id: o.id, name: o.name, include_descendants: true }] : []);
}
function remove(entry) {
    emit('update:modelValue', props.modelValue.filter((e) => !(e.type === entry.type && e.id === entry.id)));
}
</script>

<template>
    <div>
        <div class="rounded-lg border border-slate-200" :class="error ? 'border-red-300' : ''">
            <label class="flex items-center gap-2 border-b border-slate-100 px-3 py-2.5 text-sm font-medium">
                <input type="checkbox" :checked="orgWide" :disabled="disabled" @change="toggleOrg" /> Entire organization
                <span class="text-xs font-normal text-slate-500">(all current and future properties)</span>
            </label>
            <div class="max-h-64 overflow-y-auto px-2 py-2" role="tree" aria-label="Data scope">
                <ScopeTree v-if="options?.nodes?.length" :nodes="options.nodes" :selected="selected" :inherited="orgWide ? Object.fromEntries(options.nodes.map((n) => [n.type + ':' + n.id, true])) : {}" :disabled="disabled" @toggle="toggle" />
                <p v-else class="px-2 py-3 text-sm text-slate-500">The host application has no hierarchy configured; only organization-wide scope is available.</p>
            </div>
        </div>
        <div v-if="modelValue.length" class="mt-2 flex flex-wrap gap-1.5">
            <span v-for="e in modelValue" :key="e.type + e.id" class="chip bg-indigo-50 text-indigo-700">
                {{ e.name || e.label || e.type + ' #' + e.id }}
                <button v-if="!disabled" type="button" class="text-indigo-400 hover:text-indigo-700" :aria-label="'Remove ' + (e.name || e.label)" @click="remove(e)"><X class="size-3" /></button>
            </span>
        </div>
        <p v-if="error" class="mt-1 text-xs text-red-600" role="alert">{{ error }}</p>
    </div>
</template>
