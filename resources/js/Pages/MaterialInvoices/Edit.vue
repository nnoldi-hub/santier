<template>
    <AppLayout title="Editeaza factura materiale">
        <div class="max-w-3xl mx-auto">
            <div class="flex items-center justify-between mb-6">
                <div>
                    <h2 class="text-xl font-semibold text-gray-800">Editeaza factura materiale</h2>
                    <p class="text-sm text-gray-500 mt-1">Actualizeaza datele facturii de materiale.</p>
                </div>
                <Link :href="route('material-invoices.index')" class="text-sm text-gray-500 hover:text-gray-700">Inapoi</Link>
            </div>

            <form @submit.prevent="submit" class="bg-white border border-gray-200 rounded-xl p-6 space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Proiect *</label>
                        <select v-model="form.project_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                            <option value="">Selecteaza</option>
                            <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Etapa</label>
                        <select v-model="form.phase_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                            <option value="">Fara etapa</option>
                            <option v-for="phase in availablePhases" :key="phase.id" :value="phase.id">{{ phase.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Material</label>
                        <select v-model="form.material_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                            <option value="">Neselectat</option>
                            <option v-for="material in materials" :key="material.id" :value="material.id">{{ material.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Furnizor (catalog)</label>
                        <select v-model="form.supplier_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" @change="prefillSupplier">
                            <option value="">— Fara furnizor din catalog —</option>
                            <option v-for="supplier in suppliers" :key="supplier.id" :value="supplier.id">{{ supplier.name }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Furnizor (nume afisat)</label>
                        <input v-model="form.supplier_name" type="text" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Numar factura</label>
                        <input v-model="form.invoice_no" type="text" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Status plata *</label>
                        <select v-model="form.payment_status" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                            <option v-for="(label, key) in paymentStatuses" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Ce este factura</label>
                        <select v-model="form.cost_category" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                            <option v-for="(label, key) in costCategories" :key="key" :value="key">{{ label }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Data emitere *</label>
                        <input v-model="form.issue_date" type="date" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Data scadenta</label>
                        <input v-model="form.due_date" type="date" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Suma neta *</label>
                        <input v-model.number="form.amount_net" type="number" step="0.01" min="0" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">TVA *</label>
                        <input v-model.number="form.amount_vat" type="number" step="0.01" min="0" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs text-gray-600 mb-1">Total *</label>
                        <input v-model.number="form.amount_total" type="number" step="0.01" min="0" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-xs text-gray-600 mb-1">Note</label>
                        <textarea v-model="form.notes" rows="3" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    </div>
                </div>

                <div class="flex gap-2 pt-2">
                    <button type="submit" :disabled="form.processing" class="bg-orange-500 text-white px-4 py-2 rounded-lg text-sm font-medium hover:bg-orange-600 disabled:opacity-50">
                        {{ form.processing ? 'Se salveaza...' : 'Salveaza modificari' }}
                    </button>
                    <Link :href="route('material-invoices.index')" class="border border-gray-300 text-gray-600 px-4 py-2 rounded-lg text-sm hover:bg-gray-50">Anuleaza</Link>
                </div>
            </form>

            <div v-if="lines.length || invoice.source === 'efactura_xml'" class="bg-white border border-gray-200 rounded-xl p-6 mt-4">
                <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
                    <h3 class="font-semibold text-sm text-gray-800">Liniile facturii</h3>
                    <a v-if="invoice.original_file_path" :href="route('material-invoices.original', invoice.id)" class="text-xs text-sky-700 hover:underline">Descarca fisierul e-Factura original</a>
                </div>
                <p v-if="invoice.source === 'efactura_xml'" class="text-xs text-gray-500 mb-3">Importata din e-Factura. Totalurile vin din factura; liniile sunt informative.</p>
                <table v-if="lines.length" class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs text-gray-500 border-b">
                            <th class="py-2 pr-3 font-normal">#</th>
                            <th class="py-2 pr-3 font-normal">Produs furnizor</th>
                            <th class="py-2 pr-3 font-normal">Material</th>
                            <th class="py-2 pr-3 font-normal">Cantitate</th>
                            <th class="py-2 pr-3 font-normal">Valoare fara TVA</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="line in lines" :key="line.id" class="border-b last:border-0">
                            <td class="py-2 pr-3 text-gray-500">{{ line.line_no }}</td>
                            <td class="py-2 pr-3">
                                <div>{{ line.description }}</div>
                                <div v-if="line.supplier_code" class="text-xs text-gray-500">cod {{ line.supplier_code }}</div>
                            </td>
                            <td class="py-2 pr-3 text-gray-700">{{ line.material || '-' }}</td>
                            <td class="py-2 pr-3 whitespace-nowrap">{{ line.quantity }} {{ line.unit || '' }}</td>
                            <td class="py-2 pr-3 whitespace-nowrap font-medium">{{ new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'RON' }).format(line.amount_net) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>

<script setup>
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    invoice: Object,
    lines: { type: Array, default: () => [] },
    projects: Array,
    phasesByProject: Object,
    materials: Array,
    paymentStatuses: Object,
    costCategories: { type: Object, default: () => ({ materials: 'Materiale' }) },
    suppliers: { type: Array, default: () => [] },
});

const form = useForm({
    project_id: props.invoice.project_id,
    phase_id: props.invoice.phase_id || '',
    material_id: props.invoice.material_id || '',
    supplier_id: props.invoice.supplier_id || '',
    supplier_name: props.invoice.supplier_name || '',
    invoice_no: props.invoice.invoice_no || '',
    issue_date: props.invoice.issue_date,
    due_date: props.invoice.due_date || '',
    amount_net: Number(props.invoice.amount_net || 0),
    amount_vat: Number(props.invoice.amount_vat || 0),
    amount_total: Number(props.invoice.amount_total || 0),
    payment_status: props.invoice.payment_status,
    cost_category: props.invoice.cost_category || 'materials',
    notes: props.invoice.notes || '',
});

const availablePhases = computed(() => {
    if (!form.project_id) return [];
    return props.phasesByProject?.[form.project_id] || props.phasesByProject?.[String(form.project_id)] || [];
});

function prefillSupplier() {
    const supplier = props.suppliers.find((item) => item.id === Number(form.supplier_id));
    form.supplier_name = supplier?.name ?? '';
}

function submit() {
    form.transform((data) => ({
        ...data,
        _method: 'put',
    })).post(route('material-invoices.update', props.invoice.id));
}
</script>
