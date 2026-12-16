<template>
    <div v-if="summary" class="mb-4 rounded-xl border px-4 py-3 text-sm" :class="tone">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <span class="font-medium">Documentatie si autorizare<span v-if="scope"> ({{ scope }})</span>:</span>
                <span v-if="summary.ready_to_start"> toate actele necesare inceperii lucrarilor sunt obtinute.</span>
                <span v-else-if="summary.missing_before_start > 0">
                    mai {{ summary.missing_before_start === 1 ? 'lipseste un act' : `lipsesc ${summary.missing_before_start} acte` }} ca sa poti incepe lucrarile<span v-if="summary.missing_names.length"> ({{ summary.missing_names.join(', ') }}<span v-if="summary.missing_before_start > summary.missing_names.length">, ...</span>)</span>.
                </span>
                <span v-for="item in summary.expired" :key="'x' + item.name" class="block font-medium text-red-700">„{{ item.name }}” a expirat pe {{ item.date }}.</span>
                <span v-for="item in summary.expiring" :key="'e' + item.name" class="block">„{{ item.name }}” expira pe {{ item.date }} ({{ item.days === 0 ? 'azi' : `in ${item.days} ${item.days === 1 ? 'zi' : 'zile'}` }}).</span>
            </div>
            <Link :href="url" class="font-medium underline whitespace-nowrap">Vezi lista de acte ({{ summary.done }}/{{ summary.total }})</Link>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';

const props = defineProps({
    summary: { type: Object, default: null },
    url: { type: String, required: true },
    scope: { type: String, default: null },
});

const tone = computed(() => {
    if (props.summary?.expired?.length) return 'border-red-200 bg-red-50 text-red-800';
    if (props.summary?.ready_to_start && !props.summary?.expiring?.length) return 'border-emerald-200 bg-emerald-50 text-emerald-800';
    return 'border-sky-200 bg-sky-50 text-sky-900';
});
</script>
