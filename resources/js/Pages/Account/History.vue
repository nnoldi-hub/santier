<template>
    <AppLayout title="Istoric modificari">
        <div class="max-w-7xl mx-auto space-y-6">
            <section class="rounded-2xl border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Istoric modificari</h2>
                <p class="text-sm text-gray-500 mt-1">Cine a creat, a modificat sau a sters oferte, comenzi, livrari, facturi, bugete si pontaj, cu valoarea veche si cea noua.</p>

                <form class="mt-4 grid grid-cols-1 md:grid-cols-2 xl:grid-cols-5 gap-3" @submit.prevent="applyFilters">
                    <select v-model="form.subject" class="border border-gray-300 rounded-lg px-3 py-2 text-sm">
                        <option value="">Toate tipurile</option>
                        <option v-for="option in subjectOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </select>

                    <select v-model="form.event" class="border border-gray-300 rounded-lg px-3 py-2 text-sm">
                        <option value="">Toate actiunile</option>
                        <option v-for="option in eventOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </select>

                    <input v-model="form.from" type="date" class="border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    <input v-model="form.to" type="date" class="border border-gray-300 rounded-lg px-3 py-2 text-sm" />

                    <div class="flex items-center gap-2">
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-white text-sm font-medium hover:bg-slate-800">Aplica</button>
                        <button type="button" class="rounded-lg border border-gray-300 px-4 py-2 text-sm hover:bg-gray-50" @click="resetFilters">Reseteaza</button>
                    </div>
                </form>
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white overflow-hidden">
                <div class="px-5 py-4 border-b border-gray-200 flex items-center justify-between">
                    <h3 class="text-sm font-semibold text-gray-800">Modificari</h3>
                    <span class="text-xs text-gray-500">{{ pluralize(activities.total, 'inregistrare', 'inregistrari') }}</span>
                </div>

                <div v-if="activities.data.length === 0" class="px-5 py-8 text-sm text-gray-400">
                    Nu exista modificari pentru filtrele alese. Istoricul se inregistreaza de la instalarea acestei versiuni.
                </div>

                <div v-else class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50">
                            <tr class="text-left text-xs text-gray-600 uppercase tracking-wide">
                                <th class="px-4 py-3">Data</th>
                                <th class="px-4 py-3">Utilizator</th>
                                <th class="px-4 py-3">Actiune</th>
                                <th class="px-4 py-3">Inregistrare</th>
                                <th class="px-4 py-3">Ce s-a schimbat</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="activity in activities.data" :key="activity.id" class="border-t border-gray-100 align-top">
                                <td class="px-4 py-3 whitespace-nowrap text-gray-600">{{ activity.created_at }}</td>
                                <td class="px-4 py-3 whitespace-nowrap">{{ activity.causer }}</td>
                                <td class="px-4 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium" :class="eventClass(activity.event)">{{ activity.event_label }}</span>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="font-medium text-gray-800">{{ activity.subject_label }}</div>
                                    <div class="text-xs text-gray-500">{{ activity.subject_type }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <ul class="space-y-0.5">
                                        <li v-for="change in visibleChanges(activity)" :key="change.field" class="text-xs">
                                            <span class="text-gray-500">{{ change.label }}:</span>
                                            <template v-if="activity.event === 'updated'">
                                                <span class="text-red-600 line-through">{{ change.old ?? '-' }}</span>
                                                <span class="text-gray-400 mx-1">→</span>
                                                <span class="text-emerald-700">{{ change.new ?? '-' }}</span>
                                            </template>
                                            <span v-else class="text-gray-800">{{ (activity.event === 'deleted' ? change.old : change.new) ?? '-' }}</span>
                                        </li>
                                    </ul>
                                    <button
                                        v-if="activity.changes.length > collapsedLimit"
                                        type="button"
                                        class="mt-1 text-xs text-sky-700 hover:underline"
                                        @click="toggle(activity.id)"
                                    >
                                        {{ expanded[activity.id] ? 'Arata mai putin' : 'Arata toate (' + activity.changes.length + ')' }}
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="activities.last_page > 1" class="px-5 py-4 border-t border-gray-200 flex flex-wrap gap-2">
                    <template v-for="link in activities.links" :key="link.label">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            preserve-scroll
                            class="px-3 py-1 rounded border text-xs"
                            :class="link.active ? 'bg-slate-900 text-white border-slate-900' : 'border-gray-300 text-gray-700 hover:bg-gray-50'"
                            v-html="link.label"
                        />
                        <span v-else class="px-3 py-1 rounded border border-gray-200 text-xs text-gray-400" v-html="link.label" />
                    </template>
                </div>
            </section>
        </div>
    </AppLayout>
</template>

<script setup>
import { reactive } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { pluralize } from '@/utils/pluralize';

const props = defineProps({
    activities: { type: Object, required: true },
    filters: { type: Object, required: true },
    subjectOptions: { type: Array, default: () => [] },
    eventOptions: { type: Array, default: () => [] },
});

const collapsedLimit = 4;
const expanded = reactive({});

const form = useForm({
    subject: props.filters.subject || '',
    event: props.filters.event || '',
    from: props.filters.from || '',
    to: props.filters.to || '',
});

function applyFilters() {
    form.get(route('account.history.index'), { preserveState: true, preserveScroll: true });
}

function resetFilters() {
    form.subject = '';
    form.event = '';
    form.from = '';
    form.to = '';
    applyFilters();
}

function toggle(id) {
    expanded[id] = !expanded[id];
}

function visibleChanges(activity) {
    return expanded[activity.id] ? activity.changes : activity.changes.slice(0, collapsedLimit);
}

function eventClass(event) {
    if (event === 'created') return 'bg-emerald-50 text-emerald-700';
    if (event === 'deleted') return 'bg-red-50 text-red-700';
    return 'bg-amber-50 text-amber-700';
}
</script>
