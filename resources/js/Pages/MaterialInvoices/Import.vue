<template>
    <AppLayout title="Import e-Factura">
        <div class="flex items-center gap-3 mb-6">
            <Link :href="route('material-invoices.index')" class="text-gray-400 hover:text-gray-600 text-sm">← Facturi materiale</Link>
            <h2 class="text-xl font-semibold text-gray-800">Import e-Factura</h2>
        </div>

        <div class="bg-white border border-gray-200 rounded-xl p-5 mb-4">
            <h3 class="font-semibold text-sm text-gray-800">1. Incarca factura</h3>
            <p class="text-sm text-gray-500 mt-1">
                Fisierul XML al facturii sau arhiva ZIP descarcata din SPV (o factura per fisier).
                O gasesti in SPV sau in programul tau de facturare, la facturile primite de la furnizori.
            </p>
            <form class="mt-3 flex flex-wrap items-center gap-3" @submit.prevent="upload">
                <input type="file" accept=".xml,.zip" class="text-sm" @change="uploadForm.file = $event.target.files[0]" />
                <button type="submit" :disabled="!uploadForm.file || uploadForm.processing" class="rounded-lg bg-slate-900 px-4 py-2 text-white text-sm font-medium hover:bg-slate-800 disabled:opacity-50">
                    {{ uploadForm.processing ? 'Se citeste...' : 'Citeste factura' }}
                </button>
            </form>
            <p v-if="uploadForm.errors.file" class="text-xs text-red-600 mt-2">{{ uploadForm.errors.file }}</p>
        </div>

        <template v-if="preview">
            <div class="bg-white border border-gray-200 rounded-xl p-5 mb-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="font-semibold text-sm text-gray-800">
                            2. Verifica {{ invoice.document_type === 'credit_note' ? 'nota de credit' : 'factura' }} {{ invoice.invoice_no }}
                        </h3>
                        <p class="text-xs text-gray-500 mt-1">{{ preview.file_name }}</p>
                    </div>
                    <span v-if="invoice.document_type === 'credit_note'" class="inline-flex rounded-full bg-sky-50 text-sky-700 px-2 py-0.5 text-xs font-medium">Nota de credit: scade costul</span>
                </div>

                <div v-if="preview.problems.length" class="mt-3 bg-red-50 border border-red-200 text-red-700 rounded-lg px-4 py-3 text-sm">
                    <p v-for="problem in preview.problems" :key="problem">{{ problem }}</p>
                    <Link v-if="preview.duplicate_invoice_id" :href="route('material-invoices.edit', preview.duplicate_invoice_id)" class="inline-block mt-1 font-medium underline">Deschide factura deja inregistrata</Link>
                </div>
                <div v-if="preview.warnings?.length" class="mt-3 bg-amber-50 border border-amber-200 text-amber-800 rounded-lg px-4 py-3 text-sm">
                    <p v-for="warning in preview.warnings" :key="warning">{{ warning }}</p>
                    <Link :href="route('account.companies.index')" class="inline-block mt-1 font-medium underline">Adauga CUI-ul firmei</Link>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mt-4 text-sm">
                    <div>
                        <div class="text-xs text-gray-500">Furnizor</div>
                        <div class="font-medium text-gray-800">{{ invoice.supplier.name || '-' }}</div>
                        <div class="text-xs text-gray-500">CUI {{ invoice.supplier.cui || '-' }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500">Client</div>
                        <div class="font-medium text-gray-800">{{ invoice.customer.name || '-' }}</div>
                        <div class="text-xs text-gray-500">CUI {{ invoice.customer.cui || '-' }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500">Data / scadenta</div>
                        <div class="font-medium text-gray-800">{{ invoice.issue_date || '-' }}</div>
                        <div class="text-xs text-gray-500">scadenta {{ invoice.due_date || '-' }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-gray-500">Total ({{ invoice.currency }})</div>
                        <div class="font-medium text-gray-800">{{ formatMoney(invoice.totals.total) }}</div>
                        <div class="text-xs text-gray-500">fara TVA {{ formatMoney(invoice.totals.net) }} · TVA {{ formatMoney(invoice.totals.vat) }}</div>
                    </div>
                </div>
            </div>

            <form v-if="!preview.problems.length" class="space-y-4" @submit.prevent="importInvoice">
                <div v-if="Object.keys(importForm.errors).length" class="bg-red-50 border border-red-200 text-red-700 rounded-lg px-4 py-3 text-sm">
                    <p class="font-medium">Factura nu a fost importata:</p>
                    <p v-for="(message, field) in importForm.errors" :key="field">{{ message }}</p>
                </div>

                <div class="bg-white border border-gray-200 rounded-xl p-5">
                    <h3 class="font-semibold text-sm text-gray-800 mb-3">3. Pe ce proiect intra costul</h3>
                    <div class="mb-3 flex flex-wrap items-center gap-2 text-sm">
                        <label class="text-gray-600">Ce este factura:</label>
                        <select v-model="importForm.cost_category" class="border border-gray-300 rounded-lg px-3 py-2 text-sm">
                            <option v-for="(label, key) in costCategories" :key="key" :value="key">{{ label }}</option>
                        </select>
                        <span v-if="importForm.cost_category !== 'materials'" class="text-xs text-gray-500">Liniile raman ca text si nu intra pe stocul santierului.</span>
                    </div>
                    <div v-if="allocationKeys.length" class="mb-3 flex flex-wrap items-center gap-3 text-sm">
                        <label class="flex items-center gap-2"><input v-model="shared" type="checkbox" /> Cheltuiala comuna: o impart pe centre de cost</label>
                        <select v-if="shared" v-model="importForm.allocation_key_id" class="border border-gray-300 rounded-lg px-3 py-2 text-sm">
                            <option value="">Alege cheia</option>
                            <option v-for="key in allocationKeys" :key="key.id" :value="key.id">{{ key.group }}: {{ key.name }}</option>
                        </select>
                        <span v-if="shared" class="text-xs text-gray-500">Liniile nu intra pe stocul vreunei hale.</span>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        <div v-if="!shared">
                            <label class="block text-xs text-gray-600 mb-1">Proiect *</label>
                            <select v-model="importForm.project_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" @change="importForm.phase_id = ''">
                                <option value="">Alege proiectul</option>
                                <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
                            </select>
                            <p v-if="importForm.errors.project_id" class="text-xs text-red-600 mt-1">{{ importForm.errors.project_id }}</p>
                        </div>
                        <div v-if="!shared">
                            <label class="block text-xs text-gray-600 mb-1">Etapa</label>
                            <select v-model="importForm.phase_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" :disabled="!selectedProject">
                                <option value="">Fara etapa</option>
                                <option v-for="phase in selectedProject?.phases || []" :key="phase.id" :value="phase.id">{{ phase.name }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs text-gray-600 mb-1">Status plata</label>
                            <select v-model="importForm.payment_status" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                                <option v-for="option in paymentStatusOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="bg-white border border-gray-200 rounded-xl p-5">
                    <h3 class="font-semibold text-sm text-gray-800">4. Liniile facturii</h3>
                    <p class="text-xs text-gray-500 mt-1">Alege materialul din aplicatie pentru fiecare linie. Alegerea se retine pentru urmatoarele facturi de la acest furnizor. Liniile fara material (transport, servicii) raman ca text.</p>
                    <div class="overflow-x-auto mt-3">
                        <table class="min-w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs text-gray-500 border-b">
                                    <th class="py-2 pr-3 font-normal">#</th>
                                    <th class="py-2 pr-3 font-normal">Produs furnizor</th>
                                    <th class="py-2 pr-3 font-normal">Cantitate</th>
                                    <th class="py-2 pr-3 font-normal">Pret unitar</th>
                                    <th class="py-2 pr-3 font-normal">Valoare fara TVA</th>
                                    <th class="py-2 pr-3 font-normal min-w-[240px]">Material in aplicatie</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="line in invoice.lines" :key="line.line_no" class="border-b last:border-0 align-top">
                                    <td class="py-2 pr-3 text-gray-500">{{ line.line_no }}</td>
                                    <td class="py-2 pr-3">
                                        <div class="text-gray-800">{{ line.description }}</div>
                                        <div v-if="line.supplier_code" class="text-xs text-gray-500">cod {{ line.supplier_code }}</div>
                                    </td>
                                    <td class="py-2 pr-3 whitespace-nowrap">{{ formatNumber(line.quantity) }} {{ line.unit || '' }}</td>
                                    <td class="py-2 pr-3 whitespace-nowrap">{{ formatMoney(line.unit_price) }}</td>
                                    <td class="py-2 pr-3 whitespace-nowrap font-medium">{{ formatMoney(line.amount_net) }}</td>
                                    <td class="py-2 pr-3">
                                        <select v-model="importForm.line_materials[line.line_no]" class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-sm">
                                            <option value="">Fara material</option>
                                            <option v-for="material in materials" :key="material.id" :value="material.id">{{ material.name }}{{ material.unit ? ' (' + material.unit + ')' : '' }}</option>
                                        </select>
                                        <div v-if="suggestionFor(line).match_label" class="text-xs mt-1" :class="suggestionFor(line).match === 'similar' ? 'text-amber-700' : 'text-emerald-700'">
                                            {{ suggestionFor(line).match_label }}
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="flex items-center gap-3">
                    <button type="submit" :disabled="importForm.processing || (shared ? !importForm.allocation_key_id : !importForm.project_id)" class="rounded-lg bg-orange-500 px-5 py-2 text-white text-sm font-medium hover:bg-orange-600 disabled:opacity-50">
                        {{ importForm.processing ? 'Se importa...' : 'Importa factura' }}
                    </button>
                    <span class="text-xs text-gray-500">Costul intra imediat in Cost Control Center si in bugetul pe etape.</span>
                </div>
            </form>
        </template>
    </AppLayout>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    preview: { type: Object, default: null },
    projects: { type: Array, default: () => [] },
    allocationKeys: { type: Array, default: () => [] },
    costCategories: { type: Object, default: () => ({ materials: 'Materiale' }) },
    materials: { type: Array, default: () => [] },
    paymentStatusOptions: { type: Array, default: () => [] },
});

const invoice = computed(() => props.preview?.invoice || null);

const uploadForm = useForm({ file: null });

function upload() {
    // preserveState: false rebuilds the page for the uploaded invoice, so the
    // confirmation form below starts from that invoice, not from the empty page.
    uploadForm.post(route('material-invoices.import.upload'), { forceFormData: true, preserveState: false });
}

const shared = ref(false);

const importForm = useForm({
    token: '',
    allocation_key_id: '',
    cost_category: 'materials',
    project_id: '',
    phase_id: '',
    payment_status: 'unpaid',
    line_materials: {},
});

/**
 * Fills the confirmation form from the invoice on screen: its file token and
 * the suggested material of each line. Runs again whenever another invoice
 * is shown; a failed confirmation of the same invoice keeps the user's choices.
 */
watch(
    () => props.preview?.token,
    (token) => {
        const lineMaterials = {};
        (props.preview?.invoice?.lines || []).forEach((line) => {
            lineMaterials[line.line_no] = props.preview?.suggestions?.[line.line_no]?.material_id ?? '';
        });

        importForm.token = token || '';
        importForm.line_materials = lineMaterials;
        importForm.clearErrors();
    },
    { immediate: true },
);

const selectedProject = computed(() => props.projects.find((project) => project.id === importForm.project_id) || null);

function suggestionFor(line) {
    return props.preview?.suggestions?.[line.line_no] || {};
}

function importInvoice() {
    importForm
        .transform((data) => ({
            ...data,
            token: props.preview?.token || data.token,
            allocation_key_id: shared.value ? data.allocation_key_id : '',
            project_id: shared.value ? '' : data.project_id,
        }))
        .post(route('material-invoices.import.store'), { preserveScroll: true });
}

function formatMoney(value) {
    return new Intl.NumberFormat('ro-RO', { minimumFractionDigits: 2, maximumFractionDigits: 4 }).format(Number(value || 0));
}

function formatNumber(value) {
    return new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 3 }).format(Number(value || 0));
}
</script>
