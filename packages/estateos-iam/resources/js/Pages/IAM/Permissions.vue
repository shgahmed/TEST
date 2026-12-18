<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { Search, RotateCcw, Save, Info } from 'lucide-vue-next';
import PageHeader from '../../Components/PageHeader.vue';
import Modal from '../../Components/Modal.vue';
import EmptyState from '../../Components/EmptyState.vue';
import { command } from '../../lib/command.js';
import { humanize } from '../../lib/format.js';

/** Tri-state matrix: allow / deny / inherit (= not granted; default deny). */
const props = defineProps({ roles: Array, role: Object, catalog: Array, delegable: Array, page: Object });
const canEdit = computed(() => props.page.actions.configure && props.role && !props.role.protected);
const delegable = computed(() => new Set(props.delegable));

const draft = ref({});
watch(() => props.role, (r) => { draft.value = { ...(r?.grants || {}) }; }, { immediate: true });

const q = ref('');
const moduleFilter = ref('');
const onlyChanged = ref(false);
const modules = computed(() => [...new Set(props.catalog.map((p) => p.module))]);
const original = computed(() => props.role?.grants || {});
const effect = (k) => draft.value[k] || 'inherit';
const changes = computed(() => {
    const keys = new Set([...Object.keys(original.value), ...Object.keys(draft.value)]);
    return [...keys].filter((k) => (original.value[k] || 'inherit') !== effect(k)).map((k) => ({ key: k, from: original.value[k] || 'inherit', effect: effect(k) }));
});
const visible = computed(() => props.catalog.filter((p) => (!moduleFilter.value || p.module === moduleFilter.value)
    && (!q.value || (p.key + ' ' + p.label).toLowerCase().includes(q.value.toLowerCase()))
    && (!onlyChanged.value || changes.value.some((c) => c.key === p.key))));
const groups = computed(() => {
    const g = {};
    for (const p of visible.value) (g[`${p.module} › ${humanize(p.page)}`] ||= []).push(p);
    return g;
});

function set(key, e) {
    if (!canEdit.value || (e === 'allow' && !delegable.value.has(key))) return;
    const d = { ...draft.value };
    if (e === 'inherit') delete d[key]; else d[key] = e;
    draft.value = d;
}
function setVisible(e) { for (const p of visible.value) set(p.key, e); }
function selectRole(id) {
    if (changes.value.length && !window.confirm('Discard unsaved permission changes?')) return;
    router.get('/iam/permissions', { role: id }, { preserveScroll: true });
}

const review = ref(false);
const reason = ref('');
const busy = ref(false);
const errors = ref({});
async function save() {
    busy.value = true; errors.value = {};
    const res = await command('post', '/iam/commands/permissions/configure', {
        role_id: props.role.id, version: props.role.version, reason: reason.value || null,
        changes: changes.value.map(({ key, effect: e }) => ({ key, effect: e })),
    });
    busy.value = false;
    if (res.ok) { review.value = false; reason.value = ''; } else errors.value = res.errors;
}
const pill = { allow: 'bg-emerald-600 text-white', deny: 'bg-red-600 text-white', inherit: 'bg-white text-slate-500' };
</script>

<template>
    <Head :title="page.title" />
    <PageHeader title="Permission matrix" subtitle="Allow grants a permission, Deny overrides every allow, Inherit leaves it ungranted (default deny).">
        <button v-if="canEdit" class="btn-secondary" :disabled="!changes.length" @click="draft = { ...original }"><RotateCcw class="size-4" /> Reset</button>
        <button v-if="canEdit" class="btn-primary" :disabled="!changes.length" @click="errors = {}; review = true"><Save class="size-4" /> Review {{ changes.length || '' }} change{{ changes.length === 1 ? '' : 's' }}</button>
    </PageHeader>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[16rem_1fr]">
        <aside class="card h-fit p-2" aria-label="Roles">
            <button v-for="r in roles" :key="r.id" class="flex w-full items-center justify-between rounded-lg px-3 py-2 text-left text-sm"
                :class="role?.id === r.id ? 'bg-indigo-50 font-medium text-brand' : 'text-slate-700 hover:bg-slate-50'" @click="selectRole(r.id)">
                {{ r.name }}<span v-if="r.protected" class="text-[10px] tracking-wide text-slate-400 uppercase">system</span>
            </button>
        </aside>
        <section class="min-w-0">
            <EmptyState v-if="!role" title="No roles yet" />
            <template v-else>
                <div v-if="role.protected" class="mb-4 flex items-center gap-2 rounded-lg bg-slate-100 px-4 py-3 text-sm text-slate-700"><Info class="size-4" /> {{ role.name }} is a protected system role. Clone it to customise.</div>
                <div class="card mb-4 flex flex-wrap items-center gap-3 p-3">
                    <div class="relative min-w-56 flex-1"><Search class="absolute top-3 left-3 size-4 text-slate-400" /><input v-model="q" class="input pl-9" placeholder="Search permissions" aria-label="Search permissions" /></div>
                    <select v-model="moduleFilter" class="input w-44" aria-label="Module"><option value="">All modules</option><option v-for="m in modules" :key="m">{{ m }}</option></select>
                    <label class="flex items-center gap-2 text-sm"><input v-model="onlyChanged" type="checkbox" /> Changed only</label>
                    <div v-if="canEdit" class="flex gap-1 text-sm"><span class="self-center text-slate-500">Visible ({{ visible.length }}):</span>
                        <button class="btn-ghost btn-sm" @click="setVisible('allow')">Allow</button><button class="btn-ghost btn-sm" @click="setVisible('deny')">Deny</button><button class="btn-ghost btn-sm" @click="setVisible('inherit')">Clear</button></div>
                </div>
                <div class="card divide-y divide-slate-100">
                    <div v-for="(items, g) in groups" :key="g">
                        <h3 class="bg-slate-50 px-4 py-2 text-xs font-semibold tracking-wide text-slate-600 uppercase">{{ g }}</h3>
                        <div v-for="p in items" :key="p.key" class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5" :class="changes.some((c) => c.key === p.key) ? 'bg-amber-50/60' : ''">
                            <div class="min-w-0"><p class="text-sm font-medium text-slate-800">{{ p.label }} <span v-if="p.sensitive" class="chip ml-1 bg-amber-50 text-amber-700">sensitive</span></p><code class="text-xs text-slate-500">{{ p.key }}</code></div>
                            <div class="inline-flex overflow-hidden rounded-lg border border-slate-200" role="radiogroup" :aria-label="p.label">
                                <button v-for="e in ['allow', 'deny', 'inherit']" :key="e" role="radio" :aria-checked="effect(p.key) === e" class="px-3 py-1.5 text-xs font-medium capitalize"
                                    :class="effect(p.key) === e ? pill[e] : 'bg-white text-slate-500 hover:bg-slate-50'" :disabled="!canEdit || (e === 'allow' && !delegable.has(p.key))"
                                    :title="e === 'allow' && !delegable.has(p.key) ? 'You cannot grant a permission you do not hold organization-wide' : ''" @click="set(p.key, e)">{{ e }}</button>
                            </div>
                        </div>
                    </div>
                    <p v-if="!visible.length" class="p-6 text-sm text-slate-500">No permissions match.</p>
                </div>
            </template>
        </section>
    </div>

    <Modal :open="review" :title="`Save changes to ${role?.name}`" size="lg" @close="review = false">
        <ul class="max-h-80 divide-y divide-slate-100 overflow-auto rounded-lg border border-slate-200 text-sm">
            <li v-for="c in changes" :key="c.key" class="flex items-center justify-between gap-2 px-3 py-2"><code class="text-xs">{{ c.key }}</code><span><span class="text-slate-400 line-through">{{ c.from }}</span> → <span class="font-medium" :class="c.effect === 'allow' ? 'text-emerald-700' : c.effect === 'deny' ? 'text-red-700' : 'text-slate-600'">{{ c.effect }}</span></span></li>
        </ul>
        <label class="label mt-4" for="perm-reason">Reason (audited)</label><input id="perm-reason" v-model="reason" class="input" maxlength="500" />
        <p class="mt-2 text-xs text-slate-500">Affected users' permission caches are refreshed immediately.</p>
        <p v-for="(m, k) in errors" :key="k" class="mt-2 text-sm text-red-600" role="alert">{{ m }}</p>
        <template #footer><button class="btn-secondary" @click="review = false">Cancel</button><button class="btn-primary" :disabled="busy" @click="save">{{ busy ? 'Saving…' : 'Save permissions' }}</button></template>
    </Modal>
</template>
