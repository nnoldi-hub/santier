<template>
    <AppLayout :title="'Buget din Excel - ' + project.name">
        <div class="max-w-5xl">
            <Link :href="route('projects.budget.show', project.id)" class="text-sm text-gray-500 hover:text-gray-700">&larr; Buget pe etape</Link>
            <h2 class="text-xl font-semibold text-gray-800 mt-1">Buget din Excel: {{ project.name }}</h2>
            <p class="text-sm text-gray-500 mt-1 mb-5">
                Un rand pe etapa si categorie, cu costul estimat fara TVA. Merge sablonul de mai jos sau un export de deviz
                care are o coloana Etapa/Capitol si una Suma/Valoare.
            </p>

            <section class="bg-white border border-gray-200 rounded-xl p-4 sm:p-5 mb-4">
                <div class="flex flex-wrap items-center gap-3">
                    <a :href="route('projects.budget.import.template', project.id)" class="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">Descarca sablonul (.xlsx)</a>
                    <span class="text-xs text-gray-500">Sablonul vine cu etapele proiectului deja trecute.</span>
                </div>

                <form class="mt-4 flex flex-wrap items-center gap-3" @submit.prevent="upload">
                    <input ref="fileInput" type="file" accept=".xlsx,.xls,.csv" class="text-sm" @change="uploadForm.file = $event.target.files[0] || null" />
                    <button type="submit" :disabled="uploadForm.processing || !uploadForm.file" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">
                        {{ uploadForm.processing ? 'Se citeste...' : 'Citeste fisierul' }}
                    </button>
                </form>
                <p v-if="uploadForm.errors.file" class="mt-2 text-sm text-red-600">{{ uploadForm.errors.file }}</p>
            </section>

            <section v-if="preview" class="bg-white border border-gray-200 rounded-xl p-4 sm:p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="font-semibold text-gray-900">{{ preview.file_name }}</h3>
                        <p class="text-sm text-gray-600">
                            {{ preview.valid_count }} randuri valide · total {{ money(preview.total) }} fara TVA
                            <span v-if="preview.error_count" class="text-red-600">· {{ preview.error_count }} randuri cu probleme (nu se importa)</span>
                        </p>
                    </div>
                </div>

                <div v-if="preview.new_phases.length" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    <label class="flex items-start gap-2">
                        <input v-model="importForm.create_phases" type="checkbox" class="mt-0.5" />
                        <span>
                            Creeaza etapele care nu exista in proiect: {{ preview.new_phases.join(', ') }}.
                            <span class="block text-xs">Daca nu bifezi, sumele lor intra in buget fara etapa.</span>
                        </span>
                    </label>
                </div>

                <div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-gray-600">{{ preview.has_category_column ? 'Randurile fara categorie intra la:' : 'Fisierul nu are coloana Categorie. Toate sumele intra la:' }}</span>
                    <select v-model="importForm.default_category" class="border border-gray-300 rounded-lg px-2 py-1.5 text-sm">
                        <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
                    </select>
                </div>

                <div class="mt-4 overflow-x-auto max-h-[28rem] overflow-y-auto">
                    <table class="min-w-full text-sm">
                        <thead class="sticky top-0 bg-white">
                            <tr class="text-left text-xs text-gray-500 border-b">
                                <th class="py-2 pr-3 font-medium">Rand</th>
                                <th class="py-2 pr-3 font-medium">Etapa</th>
                                <th class="py-2 pr-3 font-medium">Categorie</th>
                                <th class="py-2 pr-3 font-medium">Descriere</th>
                                <th class="py-2 pr-3 font-medium text-right">Suma</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in preview.rows" :key="row.row" class="border-b last:border-0" :class="row.error ? 'bg-red-50/60' : ''">
                                <td class="py-1.5 pr-3 text-gray-400">{{ row.row }}</td>
                                <td class="py-1.5 pr-3">
                                    {{ row.phase || '-' }}
                                    <span v-if="!row.error && !row.phase_exists" class="ml-1 rounded bg-amber-100 px-1 text-xs text-amber-800">noua</span>
                                </td>
                                <td class="py-1.5 pr-3 text-gray-600">
                                    {{ row.category ? categories[row.category] : categories[importForm.default_category] }}
                                    <span v-if="!row.category" class="text-xs text-gray-400">(implicit)</span>
                                </td>
                                <td class="py-1.5 pr-3 text-gray-600">
                                    {{ row.description }}
                                    <div v-if="row.error" class="text-xs text-red-600">{{ row.error }}</div>
                                </td>
                                <td class="py-1.5 pr-3 text-right whitespace-nowrap font-medium">{{ row.amount !== null ? money(row.amount) : '-' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <button type="button" :disabled="importForm.processing || !preview.valid_count" class="rounded-lg bg-orange-500 px-4 py-2 text-sm font-medium text-white hover:bg-orange-600 disabled:opacity-50" @click="confirmImport">
                        Importa bugetul ({{ money(preview.total) }})
                    </button>
                    <span class="text-xs text-gray-500">
                        Se creeaza o versiune noua de buget si devine activa.<template v-if="hasBudget"> Versiunea de acum ramane in istoric si poate fi reactivata.</template>
                    </span>
                </div>
            </section>
        </div>
    </AppLayout>
</template>

<script setup>
import { ref, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    project: { type: Object, required: true },
    preview: { type: Object, default: null },
    categories: { type: Object, default: () => ({}) },
    hasBudget: { type: Boolean, default: false },
});

const fileInput = ref(null);
const uploadForm = useForm({ file: null });
const importForm = useForm({
    token: props.preview?.token ?? '',
    default_category: 'materials',
    create_phases: true,
});

// A new upload replaces the preview while the page component is kept.
watch(() => props.preview?.token, (token) => { importForm.token = token ?? ''; });

function upload() {
    uploadForm.post(route('projects.budget.import.upload', props.project.id), {
        forceFormData: true,
        preserveState: false,
    });
}

function confirmImport() {
    importForm.post(route('projects.budget.import.store', props.project.id));
}

function money(value) {
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'RON', maximumFractionDigits: 2 }).format(Number(value || 0));
}
</script>
