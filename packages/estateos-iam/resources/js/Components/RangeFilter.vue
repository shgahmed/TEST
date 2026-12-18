<script setup>
/** Shared date-range selector (today, 7d, 30d, 90d, custom). v-model on a filters object. */
const props = defineProps({ modelValue: Object });
const emit = defineEmits(['update:modelValue', 'change']);
function set(k, v) { emit('update:modelValue', { ...props.modelValue, [k]: v }); if (k === 'range' && v !== 'custom') emit('change'); }
</script>

<template>
    <div class="flex flex-wrap items-end gap-2">
        <select :value="modelValue.range || '7d'" class="input w-40" aria-label="Date range" @change="set('range', $event.target.value)">
            <option value="today">Today</option><option value="7d">Last 7 days</option><option value="30d">Last 30 days</option><option value="90d">Last 90 days</option><option value="custom">Custom…</option>
        </select>
        <template v-if="modelValue.range === 'custom'">
            <input :value="modelValue.from" type="date" class="input w-40" aria-label="From" @change="set('from', $event.target.value)" />
            <input :value="modelValue.to" type="date" class="input w-40" aria-label="To" @change="set('to', $event.target.value)" />
        </template>
    </div>
</template>
