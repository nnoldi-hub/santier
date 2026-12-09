<template>
    <AppLayout :title="'Stoc santier - ' + project.name">
        <div class="flex flex-wrap items-start justify-between gap-3 mb-6">
            <div>
                <Link :href="route('cost-tracking.show', project.id)" class="text-sm text-gray-500 hover:text-gray-700">&larr; Cost Control Center</Link>
                <h2 class="text-xl font-semibold text-gray-800 mt-1">Stoc santier: {{ project.name }}</h2>
                <p class="text-sm text-gray-500">Intrarile vin din facturile de materiale cu material ales pe linii. Consumul se trece pe etapa, cu bon de consum. Sume fara TVA.</p>
            </div>
        </div>

        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Intrat din facturi</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(summary.received_value) }}</div>
                <div v-if="summary.transferred_in_value" class="text-xs text-gray-500">+ {{ money(summary.transferred_in_value) }} transferat de la alte santiere</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Consumat</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(summary.consumed_value) }}</div>
                <div class="text-xs text-gray-500">pus in opera, pe etape</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Pe santier acum</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(summary.on_site_value) }}</div>
                <div class="text-xs text-gray-500">la pretul mediu de intrare</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Iesit altfel</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(summary.returned_value + summary.transferred_out_value) }}</div>
                <div class="text-xs text-gray-500">retururi {{ money(summary.returned_value) }} · transferuri {{ money(summary.transferred_out_value) }}</div>
            </div>
        </div>

        <div v-if="summary.negative_count > 0" class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            La {{ summary.negative_count }} {{ summary.negative_count === 1 ? 'material' : 'materiale' }} s-a consumat mai mult decat a intrat din facturi. Probabil lipseste o factura sau materialul nu e ales pe linia facturii.
        </div>

        <section class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <h3 class="font-semibold text-sm text-gray-800 mb-3">Materiale pe santier</h3>
            <div v-if="rows.length === 0" class="text-sm text-gray-500">
                Nu a intrat inca niciun material. Stocul se umple cand importi facturi e-Factura si alegi materialul pe fiecare linie.
                <Link :href="route('material-invoices.import.create')" class="text-sky-700 hover:underline">Import e-Factura</Link>
            </div>
            <div v-else class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs text-gray-500 border-b">
                            <th class="py-2 pr-3 font-medium">Material</th>
                            <th class="py-2 pr-3 font-medium text-right">Intrat</th>
                            <th class="py-2 pr-3 font-medium text-right">Consumat</th>
                            <th class="py-2 pr-3 font-medium text-right">Retur / transfer</th>
                            <th class="py-2 pr-3 font-medium text-right">Pe santier</th>
                            <th class="py-2 pr-3 font-medium text-right">Pret mediu</th>
                            <th class="py-2 pr-3 font-medium text-right">Valoare stoc</th>
                            <th class="py-2 pr-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="row.material_id + '|' + row.unit" class="border-b last:border-0 align-top" :class="row.negative ? 'bg-amber-50/60' : ''">
                            <td class="py-2 pr-3">
                                <div class="font-medium text-gray-800">{{ row.material }}</div>
                                <div class="text-xs text-gray-400">
                                    <span v-if="row.code">{{ row.code }} · </span>unitate {{ row.unit || '-' }}
                                    <span v-if="row.catalogue_unit && row.unit && row.catalogue_unit.toLowerCase() !== row.unit" class="text-amber-700">(in catalog: {{ row.catalogue_unit }})</span>
                                </div>
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">
                                {{ qty(row.received + row.transferred_in) }}
                                <div v-if="row.transferred_in" class="text-xs text-gray-400">din care {{ qty(row.transferred_in) }} transfer</div>
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">{{ qty(row.consumed) }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">{{ qty(row.returned + row.transferred_out) }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap font-medium" :class="row.negative ? 'text-amber-700' : 'text-gray-800'">{{ qty(row.on_site) }} {{ row.unit }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap text-gray-600">{{ row.average_price !== null ? money(row.average_price, 2) : '-' }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">{{ row.on_site_value !== null ? money(row.on_site_value) : '-' }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">
                                <button v-if="canEdit && phases.length" type="button" class="text-xs text-sky-700 hover:underline" @click="addConsumption(row)">+ consum</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <div v-if="canEdit && rows.length" class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-4">
            <section class="bg-white border border-gray-200 rounded-xl p-4">
                <h3 class="font-semibold text-sm text-gray-800 mb-3">Bon de consum</h3>
                <p v-if="!phases.length" class="text-sm text-gray-500">Proiectul nu are etape. Adauga etape ca sa poti trece consumul pe ele.</p>
                <form v-else class="space-y-3" @submit.prevent="submitConsumption">
                    <div class="grid grid-cols-2 gap-3">
                        <label class="text-sm">
                            <span class="text-gray-600">Etapa</span>
                            <select v-model="consumption.phase_id" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                                <option :value="null" disabled>Alege etapa</option>
                                <option v-for="phase in phases" :key="phase.id" :value="phase.id">{{ phase.name }}</option>
                            </select>
                        </label>
                        <label class="text-sm">
                            <span class="text-gray-600">Data</span>
                            <input v-model="consumption.date" type="date" class="mt-1 w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                        </label>
                    </div>

                    <div v-for="(line, index) in consumption.rows" :key="index" class="flex items-center gap-2">
                        <select v-model="line.key" class="flex-1 border border-gray-300 rounded-lg px-3 py-2 text-sm">
                            <option value="" disabled>Material</option>
                            <option v-for="row in rows" :key="row.material_id + '|' + row.unit" :value="row.material_id + '|' + row.unit">
                                {{ row.material }} ({{ qty(row.on_site) }} {{ row.unit }} pe santier)
                            </option>
                        </select>
                        <input v-model.number="line.quantity" type="number" min="0" step="0.001" placeholder="Cantitate" class="w-32 border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                        <button type="button" class="text-xs text-red-600 hover:underline" @click="consumption.rows.splice(index, 1)">Sterge</button>
                    </div>
                    <button type="button" class="text-sm text-sky-700 hover:underline" @click="consumption.rows.push({ key: '', quantity: null })">+ inca un material</button>

                    <input v-model="consumption.notes" type="text" placeholder="Observatii (optional)" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />

                    <div v-if="Object.keys(consumption.errors).length" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                        <div v-for="(message, key) in consumption.errors" :key="key">{{ message }}</div>
                    </div>

                    <button type="submit" :disabled="consumption.processing" class="rounded-lg bg-orange-500 px-4 py-2 text-sm font-medium text-white hover:bg-orange-600 disabled:opacity-50">Salveaza bonul de consum</button>
                </form>
            </section>

            <section class="bg-white border border-gray-200 rounded-xl p-4">
                <h3 class="font-semibold text-sm text-gray-800 mb-3">Retur sau transfer</h3>
                <form class="space-y-3" @submit.prevent="submitMove">
                    <div class="flex gap-4 text-sm">
                        <label class="flex items-center gap-2"><input v-model="move.type" type="radio" value="transfer" /> Transfer catre alt santier</label>
                        <label class="flex items-center gap-2"><input v-model="move.type" type="radio" value="return" /> Retur la furnizor / depozit</label>
                    </div>
                    <select v-model="move.key" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                        <option value="" disabled>Material</option>
                        <option v-for="row in rows" :key="row.material_id + '|' + row.unit" :value="row.material_id + '|' + row.unit">
                            {{ row.material }} ({{ qty(row.on_site) }} {{ row.unit }} pe santier)
                        </option>
                    </select>
                    <div class="grid grid-cols-2 gap-3">
                        <input v-model.number="move.quantity" type="number" min="0" step="0.001" placeholder="Cantitate" class="border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                        <input v-model="move.date" type="date" class="border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    </div>
                    <select v-if="move.type === 'transfer'" v-model="move.target_project_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                        <option :value="null" disabled>Catre santierul...</option>
                        <option v-for="other in otherProjects" :key="other.id" :value="other.id">{{ other.name }}</option>
                    </select>
                    <input v-model="move.notes" type="text" placeholder="Observatii (optional)" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    <p class="text-xs text-gray-500">
                        <template v-if="move.type === 'transfer'">Costul materialului trece de pe acest proiect pe santierul ales.</template>
                        <template v-else>Costul scade cand importi factura storno de la furnizor.</template>
                    </p>
                    <div v-if="Object.keys(move.errors).length" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">
                        <div v-for="(message, key) in move.errors" :key="key">{{ message }}</div>
                    </div>
                    <button type="submit" :disabled="move.processing" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50">Inregistreaza</button>
                </form>
            </section>
        </div>

        <section v-if="phases.some((phase) => phase.consumed_value)" class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <h3 class="font-semibold text-sm text-gray-800 mb-3">Consum pe etape</h3>
            <div v-for="phase in phases" :key="phase.id" class="flex justify-between border-t border-gray-100 first:border-t-0 py-1.5 text-sm">
                <span class="text-gray-700">{{ phase.name }}</span>
                <span class="font-medium text-gray-800">{{ money(phase.consumed_value) }}</span>
            </div>
        </section>

        <section class="bg-white border border-gray-200 rounded-xl p-4">
            <h3 class="font-semibold text-sm text-gray-800 mb-3">Istoric miscari</h3>
            <div v-if="movements.length === 0" class="text-sm text-gray-400">Nicio miscare.</div>
            <div v-else class="overflow-x-auto max-h-[28rem] overflow-y-auto">
                <table class="min-w-full text-sm">
                    <tbody>
                        <tr v-for="movement in movements" :key="movement.id" class="border-b last:border-0 align-top">
                            <td class="py-1.5 pr-3 text-gray-500 whitespace-nowrap">{{ movement.date }}</td>
                            <td class="py-1.5 pr-3">
                                <div class="text-gray-800">{{ movement.type_label }}<span v-if="movement.counterpart">: {{ movement.counterpart }}</span><span v-if="movement.phase"> · {{ movement.phase }}</span></div>
                                <div class="text-xs text-gray-400">{{ movement.notes }}<span v-if="movement.by"> · {{ movement.by }}</span></div>
                            </td>
                            <td class="py-1.5 pr-3 text-gray-700">{{ movement.material }}</td>
                            <td class="py-1.5 pr-3 text-right whitespace-nowrap" :class="movement.quantity < 0 ? 'text-gray-600' : 'text-green-700'">{{ movement.quantity > 0 ? '+' : '' }}{{ qty(movement.quantity) }} {{ movement.unit }}</td>
                            <td class="py-1.5 pr-3 text-right whitespace-nowrap text-gray-600">{{ money(movement.amount) }}</td>
                            <td class="py-1.5 pr-3 text-right">
                                <button v-if="canEdit && movement.deletable" type="button" class="text-xs text-red-600 hover:underline" @click="removeMovement(movement)">Sterge</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AppLayout>
</template>

<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    project: { type: Object, required: true },
    rows: { type: Array, default: () => [] },
    summary: { type: Object, required: true },
    phases: { type: Array, default: () => [] },
    otherProjects: { type: Array, default: () => [] },
    movements: { type: Array, default: () => [] },
    canEdit: { type: Boolean, default: false },
    today: { type: String, required: true },
});

const consumption = useForm({
    phase_id: null,
    date: props.today,
    notes: '',
    rows: [{ key: '', quantity: null }],
});

const move = useForm({
    type: 'transfer',
    key: '',
    quantity: null,
    date: props.today,
    target_project_id: null,
    notes: '',
});

function splitKey(key) {
    const index = String(key).indexOf('|');
    return { material_id: Number(String(key).slice(0, index)), unit: String(key).slice(index + 1) };
}

function addConsumption(row) {
    const key = row.material_id + '|' + row.unit;
    const empty = consumption.rows.find((line) => !line.key);
    if (empty) {
        empty.key = key;
    } else if (!consumption.rows.some((line) => line.key === key)) {
        consumption.rows.push({ key, quantity: null });
    }
}

function submitConsumption() {
    consumption
        .transform((data) => ({
            phase_id: data.phase_id,
            date: data.date,
            notes: data.notes,
            rows: data.rows.filter((line) => line.key).map((line) => ({ ...splitKey(line.key), quantity: line.quantity })),
        }))
        .post(route('projects.stock.consume', props.project.id), {
            preserveScroll: true,
            onSuccess: () => consumption.reset('rows', 'notes'),
        });
}

function submitMove() {
    move
        .transform((data) => ({ ...data, ...splitKey(data.key) }))
        .post(route('projects.stock.move', props.project.id), {
            preserveScroll: true,
            onSuccess: () => move.reset('key', 'quantity', 'notes'),
        });
}

function removeMovement(movement) {
    if (!window.confirm('Stergi aceasta miscare' + (movement.counterpart ? ' (si perechea ei de pe celalalt santier)' : '') + '?')) return;
    router.delete(route('projects.stock.destroy', [props.project.id, movement.id]), { preserveScroll: true });
}

function money(value, digits = 0) {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'RON', maximumFractionDigits: digits, minimumFractionDigits: digits }).format(value);
}

function qty(value) {
    return new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 3 }).format(Number(value || 0));
}
</script>
