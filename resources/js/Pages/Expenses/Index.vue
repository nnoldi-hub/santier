<template>
    <AppLayout title="Cheltuieli">
        <div class="max-w-5xl">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold text-gray-800">Cheltuieli</h2>
                    <p class="text-sm text-gray-500">Costuri fara factura de furnizor in aplicatie: taxa de autorizatie, avize, taxe ISC, notar. Pe un santier sau impartite dupa o cheie.</p>
                </div>
                <input :value="month" type="month" class="rounded-lg border border-gray-300 px-2 py-1.5 text-sm" @change="router.get(route('expenses.index'), { luna: $event.target.value })" />
            </div>

            <section class="mt-5 rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h3 class="font-semibold text-gray-900">Cheltuiala noua</h3>
                <form class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="submit">
                    <input v-model="form.description" type="text" placeholder="Descriere, ex. Taxa autorizatie de construire" class="sm:col-span-2 rounded-lg border border-gray-300 px-3 py-2 text-sm" />
                    <input v-model="form.payee" type="text" placeholder="Furnizor / platita catre, ex. CAD ATELIER SRL" class="rounded-lg border border-gray-300 px-3 py-2 text-sm" />
                    <input v-model="form.payee_cui" type="text" placeholder="CUI furnizor (optional), ex. RO35695784" class="rounded-lg border border-gray-300 px-3 py-2 text-sm" />
                    <input v-model="form.document_no" type="text" placeholder="Nr. factura / document, ex. CADFF 0068" class="sm:col-span-2 rounded-lg border border-gray-300 px-3 py-2 text-sm" />
                    <input v-model="form.incurred_on" type="date" class="rounded-lg border border-gray-300 px-3 py-2 text-sm" />
                    <select v-model="form.category" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
                    </select>
                    <input v-model="form.amount_net" type="number" step="0.01" placeholder="Suma fara TVA" class="rounded-lg border border-gray-300 px-3 py-2 text-sm" />
                    <input v-model="form.amount_vat" type="number" step="0.01" placeholder="TVA (optional; taxele nu au TVA)" class="rounded-lg border border-gray-300 px-3 py-2 text-sm" />

                    <div class="sm:col-span-2 flex flex-wrap gap-4 text-sm">
                        <label class="flex items-center gap-2"><input v-model="target" type="radio" value="project" /> Pe un santier</label>
                        <label class="flex items-center gap-2"><input v-model="target" type="radio" value="key" :disabled="!keys.length" /> Impartita dupa o cheie</label>
                        <Link v-if="!keys.length" :href="route('project-groups.index')" class="text-xs text-sky-700 hover:underline">creeaza un santier cu chei de repartizare</Link>
                    </div>
                    <select v-if="target === 'project'" v-model="form.project_id" class="sm:col-span-2 rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <option :value="null">Alege santierul</option>
                        <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
                    </select>
                    <select v-else v-model="form.allocation_key_id" class="sm:col-span-2 rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <option :value="null">Alege cheia</option>
                        <option v-for="key in keys" :key="key.id" :value="key.id">{{ key.group }}: {{ key.name }}</option>
                    </select>

                    <label class="sm:col-span-2 text-sm text-gray-600">
                        Document justificativ (optional, PDF sau poza)
                        <input type="file" accept=".pdf,.jpg,.jpeg,.png,.xml,.zip" class="mt-1 block text-sm" @change="form.file = $event.target.files[0] || null" />
                    </label>

                    <p v-if="formError" class="sm:col-span-2 text-sm text-red-600">{{ formError }}</p>
                    <div class="sm:col-span-2">
                        <button type="submit" :disabled="form.processing" class="rounded-lg bg-orange-500 px-4 py-2 text-sm font-medium text-white hover:bg-orange-600 disabled:opacity-50">Salveaza cheltuiala</button>
                    </div>
                </form>
            </section>

            <section class="mt-4 rounded-xl border border-gray-200 bg-white p-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-semibold text-sm text-gray-800">Cheltuielile lunii</h3>
                    <span class="text-sm text-gray-600">Total fara TVA: <strong>{{ money(total) }}</strong></span>
                </div>
                <p v-if="!expenses.length" class="mt-2 text-sm text-gray-500">Nicio cheltuiala in aceasta luna.</p>
                <div v-else class="mt-2 divide-y divide-gray-100">
                    <div v-for="expense in expenses" :key="expense.id" class="py-2.5 flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="font-medium text-sm text-gray-900">{{ expense.description }}</div>
                            <div class="text-xs text-gray-500">
                                {{ expense.date }}<span v-if="expense.payee"> · {{ expense.payee }}</span><span v-if="expense.payee_cui"> (CUI {{ expense.payee_cui }})</span><span v-if="expense.document_no"> · {{ expense.document_no }}</span> · {{ expense.category_label }}
                            </div>
                            <div class="text-xs" :class="expense.allocation ? 'text-sky-700' : 'text-gray-600'">{{ expense.allocation ? 'Impartita: ' + expense.allocation : expense.project }}</div>
                        </div>
                        <div class="text-right">
                            <div class="font-semibold text-sm text-gray-900">{{ money(expense.amount_net) }}</div>
                            <div class="flex gap-3 justify-end text-xs mt-1">
                                <a v-if="expense.has_file" :href="route('expenses.file', expense.id)" class="text-sky-700 hover:underline">document</a>
                                <button type="button" class="text-red-600 hover:underline" @click="remove(expense)">sterge</button>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    month: { type: String, required: true },
    expenses: { type: Array, default: () => [] },
    total: { type: Number, default: 0 },
    projects: { type: Array, default: () => [] },
    keys: { type: Array, default: () => [] },
    categories: { type: Object, default: () => ({}) },
});

const target = ref(props.keys.length ? 'key' : 'project');
const form = useForm({
    description: '',
    payee: '',
    payee_cui: '',
    document_no: '',
    incurred_on: new Date().toISOString().slice(0, 10),
    category: 'other',
    amount_net: null,
    amount_vat: null,
    project_id: null,
    allocation_key_id: null,
    file: null,
});
const formError = computed(() => Object.values(form.errors)[0] || null);

watch(target, (value) => {
    if (value === 'project') form.allocation_key_id = null;
    else form.project_id = null;
});

function submit() {
    form.post(route('expenses.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => form.reset('description', 'payee', 'payee_cui', 'document_no', 'amount_net', 'amount_vat', 'file'),
    });
}

function remove(expense) {
    if (!window.confirm('Stergi cheltuiala „' + expense.description + '”?')) return;
    router.delete(route('expenses.destroy', expense.id), { preserveScroll: true });
}

function money(value) {
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'RON', maximumFractionDigits: 2 }).format(Number(value || 0));
}
</script>
