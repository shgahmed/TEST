<script setup>
import { ref } from 'vue';
import axios from 'axios';
import { ChevronRight, Loader2 } from 'lucide-vue-next';

/** Lazy-loaded hierarchy; children are fetched from the server (tenant-filtered). */
const props = defineProps({ nodes: Array, selected: Object, inherited: Object, depth: { type: Number, default: 0 }, disabled: Boolean });
const emit = defineEmits(['toggle']);
const open = ref({});
const kids = ref({});
const loading = ref({});
const error = ref(null);

async function expand(n) {
    const k = n.type + ':' + n.id;
    open.value[k] = !open.value[k];
    if (open.value[k] && !kids.value[k]) {
        loading.value[k] = true;
        try {
            const { data } = await axios.get('/iam/scope/children', { params: { type: n.type, id: n.id } });
            kids.value[k] = data.nodes;
        } catch {
            error.value = 'Could not load children.';
        } finally {
            loading.value[k] = false;
        }
    }
}
const key = (n) => n.type + ':' + n.id;
</script>

<template>
    <ul :class="depth ? 'ml-5 border-l border-slate-200 pl-2' : ''" role="group">
        <li v-for="n in nodes" :key="key(n)" role="treeitem" :aria-expanded="n.has_children ? !!open[key(n)] : undefined">
            <div class="flex items-center gap-1.5 rounded-md py-1 pr-2 hover:bg-slate-50">
                <button v-if="n.has_children" type="button" class="rounded p-0.5 text-slate-400 hover:text-slate-700" :aria-label="(open[key(n)] ? 'Collapse ' : 'Expand ') + n.name" @click="expand(n)">
                    <Loader2 v-if="loading[key(n)]" class="size-4 animate-spin" />
                    <ChevronRight v-else class="size-4 transition" :class="open[key(n)] ? 'rotate-90' : ''" />
                </button>
                <span v-else class="w-5" />
                <label class="flex flex-1 cursor-pointer items-center gap-2 text-sm">
                    <input type="checkbox" :checked="!!selected[key(n)]" :disabled="disabled || !!inherited[key(n)]" @change="emit('toggle', n)" />
                    <span :class="inherited[key(n)] ? 'text-slate-400' : 'text-slate-700'">{{ n.name }}</span>
                    <span class="text-[11px] text-slate-400 capitalize">{{ n.type }}</span>
                    <span v-if="inherited[key(n)]" class="text-[11px] text-indigo-500" title="Included through a selected parent">inherited</span>
                </label>
            </div>
            <ScopeTree v-if="open[key(n)] && kids[key(n)]" :nodes="kids[key(n)]" :selected="selected" :inherited="{ ...inherited, ...(selected[key(n)] || inherited[key(n)] ? Object.fromEntries(kids[key(n)].map((c) => [key(c), true])) : {}) }" :depth="depth + 1" :disabled="disabled" @toggle="(x) => emit('toggle', x)" />
        </li>
        <li v-if="error" class="text-xs text-red-600">{{ error }}</li>
    </ul>
</template>
