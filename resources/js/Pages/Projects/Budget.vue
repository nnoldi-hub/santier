<template>
    <AppLayout :title="'Buget - ' + project.name">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
            <div class="flex items-center gap-3">
                <Link :href="route('projects.show', project.id)" class="text-gray-400 hover:text-gray-600 text-sm">← {{ project.name }}</Link>
                <h2 class="text-xl font-semibold text-gray-800">Buget pe etape</h2>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="canEdit && acceptedQuote"
                    type="button"
                    class="border border-emerald-300 text-emerald-700 bg-emerald-50 px-4 py-2 rounded-lg text-sm font-medium hover:bg-emerald-100 transition"
                    @click="generateFromQuote"
                >
                    {{ budget ? 'Regenereaza din oferta acceptata' : 'Genereaza din oferta acceptata' }}
                </button>
                <Link v-if="canEdit" :href="route('projects.budget.import.show', project.id)" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Importa din Excel</Link>
                <Link :href="route('cost-tracking.show', project.id)" class="text-sm text-gray-500 hover:text-gray-700">Cost Control Center</Link>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-4">
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Buget de cost</div>
                <div class="text-xl font-semibold text-gray-800">{{ budget ? formatCurrency(budget.total) : '-' }}</div>
                <div v-if="budget" class="text-xs text-gray-500 mt-1">v{{ budget.version }} · {{ budget.source_label }}</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Cost real</div>
                <div class="text-xl font-semibold text-gray-800">{{ formatCurrency(actualTotal) }}</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Ramas din buget</div>
                <div class="text-xl font-semibold" :class="remaining < 0 ? 'text-red-600' : 'text-gray-800'">{{ budget ? formatCurrency(remaining) : '-' }}</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Oferta acceptata</div>
                <div class="text-xl font-semibold text-gray-800">{{ acceptedQuote ? formatCurrency(acceptedQuote.total_net) : '-' }}</div>
                <div v-if="acceptedQuote" class="text-xs text-gray-500 mt-1">{{ acceptedQuote.title }} · v{{ acceptedQuote.version }}</div>
            </div>
        </div>

        <div v-if="!budget" class="bg-white border border-gray-200 rounded-xl p-6 mb-4 text-sm text-gray-600">
            <p class="font-medium text-gray-800">Proiectul nu are inca buget pe etape.</p>
            <p class="mt-1">
                Bugetul se genereaza automat cand o oferta cu preturi de cost devine acceptata.
                <span v-if="acceptedQuote && canEdit">Proiectul are deja o oferta acceptata: apasa „Genereaza din oferta acceptata”.</span>
                <span v-else-if="canEdit">Poti adauga si linii de buget manual, mai jos.</span>
            </p>
            <p v-if="project.total_budget" class="mt-2 text-xs text-gray-500">Pana atunci, Cost Control Center foloseste bugetul total al proiectului: {{ formatCurrency(project.total_budget) }}.</p>
        </div>

        <div v-if="unassigned.length" class="bg-amber-50 border border-amber-200 rounded-xl p-4 mb-4">
            <h3 class="font-semibold text-sm text-amber-800">Linii fara etapa</h3>
            <p class="text-xs text-amber-700 mt-1">Aceste costuri din oferta nu au putut fi legate de o etapa a proiectului (numele etapei din oferta nu se potriveste). Alege etapa ca sa intre in bugetul ei.</p>
            <table class="min-w-full text-sm mt-3">
                <tbody>
                    <tr v-for="line in unassigned" :key="line.id" class="border-t border-amber-200">
                        <td class="py-2 pr-3">{{ line.stage_name || 'Fara etapa in oferta' }}</td>
                        <td class="py-2 pr-3">{{ line.category_label }}</td>
                        <td class="py-2 pr-3 font-medium">{{ formatCurrency(line.amount) }}</td>
                        <td class="py-2 pr-3">
                            <select v-if="canEdit" class="border border-amber-300 rounded px-2 py-1 text-xs bg-white" @change="assignPhase(line, $event.target.value)">
                                <option value="">Alege etapa...</option>
                                <option v-for="phase in phases" :key="phase.id" :value="phase.id">{{ phase.name }}</option>
                            </select>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
                <h3 class="font-semibold text-sm text-gray-800">Pe etape si categorii</h3>
                <span class="text-xs text-gray-500">Sume fara TVA. Cost real pentru utilaje si alte costuri nu se inregistreaza inca.</span>
            </div>

            <div v-if="phases.length === 0" class="text-sm text-gray-400">Proiectul nu are etape.</div>

            <div v-for="phase in phases" :key="phase.id" class="border-t border-gray-100 first:border-t-0 py-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div class="font-medium text-gray-800">{{ phase.name }}</div>
                        <div class="text-xs text-gray-500">Progres {{ phase.progress_pct }}%</div>
                    </div>
                    <div class="text-right text-sm">
                        <div>
                            <span class="text-gray-500">Buget</span> <span class="font-medium">{{ formatCurrency(phase.budget) }}</span>
                            <span class="text-gray-300 mx-1">|</span>
                            <span class="text-gray-500">Real</span> <span class="font-medium" :class="phase.budget > 0 && phase.actual > phase.budget ? 'text-red-600' : ''">{{ formatCurrency(phase.actual) }}</span>
                        </div>
                        <div v-if="phase.consumed_pct !== null" class="text-xs text-gray-500">{{ formatPct(phase.consumed_pct) }} din buget consumat</div>
                    </div>
                </div>

                <table v-if="phase.categories.length" class="min-w-full text-sm mt-2">
                    <thead>
                        <tr class="text-left text-xs text-gray-500">
                            <th class="py-1 pr-3 font-normal w-1/4">Categorie</th>
                            <th class="py-1 pr-3 font-normal">Buget</th>
                            <th class="py-1 pr-3 font-normal">Real</th>
                            <th class="py-1 pr-3 font-normal"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in phase.categories" :key="row.category" class="border-t border-gray-50 align-top">
                            <td class="py-1.5 pr-3 text-gray-700">{{ row.label }}</td>
                            <td class="py-1.5 pr-3">
                                <div v-for="line in row.lines" :key="line.id" class="flex items-center gap-2">
                                    <template v-if="editing === line.id">
                                        <input v-model.number="editForm.amount" type="number" min="0" step="0.01" class="w-32 border border-gray-300 rounded px-2 py-1 text-xs" />
                                        <input v-model="editForm.description" type="text" placeholder="Descriere" class="w-40 border border-gray-300 rounded px-2 py-1 text-xs" />
                                        <button type="button" class="text-xs text-emerald-700 hover:underline" @click="saveLine(line, phase.id)">Salveaza</button>
                                        <button type="button" class="text-xs text-gray-500 hover:underline" @click="editing = null">Renunta</button>
                                    </template>
                                    <template v-else>
                                        <span class="font-medium">{{ formatCurrency(line.amount) }}</span>
                                        <span v-if="line.description" class="text-xs text-gray-500">{{ line.description }}</span>
                                        <button v-if="canEdit && budget" type="button" class="text-xs text-sky-700 hover:underline" @click="startEdit(line)">Modifica</button>
                                        <button v-if="canEdit && budget" type="button" class="text-xs text-red-600 hover:underline" @click="deleteLine(line)">Sterge</button>
                                    </template>
                                </div>
                                <span v-if="row.lines.length === 0" class="text-gray-400">-</span>
                            </td>
                            <td class="py-1.5 pr-3" :class="row.actual !== null && row.budget > 0 && row.actual > row.budget ? 'text-red-600 font-medium' : ''">
                                {{ row.actual === null ? '-' : formatCurrency(row.actual) }}
                            </td>
                            <td class="py-1.5 pr-3 text-xs text-gray-500">
                                <span v-if="row.actual !== null && row.budget > 0">{{ formatPct(row.actual / row.budget * 100) }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="text-xs text-gray-400 mt-1">Fara buget si fara costuri pe aceasta etapa.</p>
            </div>
        </div>

        <div class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
                <h3 class="font-semibold text-sm text-gray-800">Subcontractori: contractat vs. facturat</h3>
                <span class="text-xs text-gray-500">Facturat = facturile subcontractorului pe acest proiect, fara TVA. Alerta de la {{ contractNearLimitPct }}% din contract.</span>
            </div>
            <div v-if="subcontractors.length === 0" class="text-sm text-gray-400">
                Niciun subcontractor pe proiect. Adauga-i in Organizare santier sau inregistreaza o factura cu subcontractor in Documente.
            </div>
            <table v-else class="min-w-full text-sm">
                <thead>
                    <tr class="text-left text-xs text-gray-500 border-b">
                        <th class="py-2 pr-3 font-normal">Subcontractor</th>
                        <th class="py-2 pr-3 font-normal">Valoare contractata</th>
                        <th class="py-2 pr-3 font-normal">Facturat</th>
                        <th class="py-2 pr-3 font-normal min-w-[160px]">Consumat din contract</th>
                        <th class="py-2 pr-3 font-normal">Stare</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in subcontractors" :key="row.contractor_id" class="border-b last:border-0 align-top">
                        <td class="py-2 pr-3 font-medium text-gray-800">{{ row.contractor_name }}</td>
                        <td class="py-2 pr-3">
                            <template v-if="editingContractor === row.contractor_id">
                                <input v-model.number="contractValue" type="number" min="0" step="0.01" class="w-32 border border-gray-300 rounded px-2 py-1 text-xs" />
                                <button type="button" class="ml-2 text-xs text-emerald-700 hover:underline" @click="saveContractValue(row)">Salveaza</button>
                                <button type="button" class="ml-2 text-xs text-gray-500 hover:underline" @click="editingContractor = null">Renunta</button>
                            </template>
                            <template v-else>
                                <span>{{ row.contracted === null ? '-' : formatCurrency(row.contracted) }}</span>
                                <button v-if="canEdit" type="button" class="ml-2 text-xs text-sky-700 hover:underline" @click="startContractEdit(row)">{{ row.contracted === null ? 'Adauga' : 'Modifica' }}</button>
                            </template>
                        </td>
                        <td class="py-2 pr-3">{{ formatCurrency(row.invoiced) }}</td>
                        <td class="py-2 pr-3">
                            <template v-if="row.invoiced_pct !== null">
                                <div class="h-2 rounded-full bg-gray-100 mt-1.5">
                                    <div class="h-2 rounded-full" :class="contractBarClass(row.status)" :style="{ width: Math.min(100, row.invoiced_pct) + '%' }" />
                                </div>
                                <div class="text-xs text-gray-600 mt-1">
                                    {{ formatPct(row.invoiced_pct) }} ·
                                    <span :class="row.remaining < 0 ? 'text-red-600' : ''">{{ row.remaining < 0 ? 'depasit cu ' + formatCurrency(Math.abs(row.remaining)) : 'ramas ' + formatCurrency(row.remaining) }}</span>
                                </div>
                            </template>
                            <span v-else class="text-xs text-gray-400">Completeaza valoarea contractata</span>
                        </td>
                        <td class="py-2 pr-3">
                            <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap" :class="contractBadgeClass(row.status)">{{ row.status_label }}</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="canEdit" class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <h3 class="font-semibold text-sm text-gray-800 mb-3">Adauga linie de buget</h3>
            <form class="grid grid-cols-1 md:grid-cols-5 gap-3" @submit.prevent="addLine">
                <select v-model="newLine.phase_id" class="border border-gray-300 rounded-lg px-3 py-2 text-sm">
                    <option value="">Fara etapa</option>
                    <option v-for="phase in phases" :key="phase.id" :value="phase.id">{{ phase.name }}</option>
                </select>
                <select v-model="newLine.category" class="border border-gray-300 rounded-lg px-3 py-2 text-sm">
                    <option v-for="option in categoryOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
                <input v-model="newLine.description" type="text" placeholder="Descriere (optional)" class="border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                <input v-model.number="newLine.amount" type="number" min="0" step="0.01" placeholder="Suma fara TVA" class="border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                <button type="submit" :disabled="newLine.processing" class="rounded-lg bg-slate-900 px-4 py-2 text-white text-sm font-medium hover:bg-slate-800 disabled:opacity-50">Adauga</button>
            </form>
            <p v-if="newLine.errors.amount" class="text-xs text-red-600 mt-2">{{ newLine.errors.amount }}</p>
        </div>

        <div v-if="versions.length > 1" class="bg-white border border-gray-200 rounded-xl p-4">
            <h3 class="font-semibold text-sm text-gray-800 mb-3">Versiuni buget</h3>
            <table class="min-w-full text-sm">
                <tbody>
                    <tr v-for="version in versions" :key="version.id" class="border-t border-gray-100 first:border-t-0">
                        <td class="py-2 pr-3 font-medium">v{{ version.version }}</td>
                        <td class="py-2 pr-3 text-gray-600">{{ version.source_label }}</td>
                        <td class="py-2 pr-3 text-gray-600">{{ version.created_at }}</td>
                        <td class="py-2 pr-3">{{ formatCurrency(version.total) }}</td>
                        <td class="py-2 pr-3 text-right">
                            <span v-if="version.is_active" class="inline-flex rounded-full bg-emerald-50 text-emerald-700 px-2 py-0.5 text-xs font-medium">Activ</span>
                            <button v-else-if="canEdit" type="button" class="text-xs text-sky-700 hover:underline" @click="activateVersion(version)">Activeaza</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AppLayout>
</template>

<script setup>
import { computed, reactive, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    project: { type: Object, required: true },
    budget: { type: Object, default: null },
    phases: { type: Array, default: () => [] },
    unassigned: { type: Array, default: () => [] },
    versions: { type: Array, default: () => [] },
    acceptedQuote: { type: Object, default: null },
    categoryOptions: { type: Array, default: () => [] },
    canEdit: { type: Boolean, default: false },
    subcontractors: { type: Array, default: () => [] },
    contractNearLimitPct: { type: Number, default: 90 },
});

const editingContractor = ref(null);
const contractValue = ref(null);

function startContractEdit(row) {
    editingContractor.value = row.contractor_id;
    contractValue.value = row.contracted;
}

function saveContractValue(row) {
    router.patch(route('projects.budget.contractors.update', [props.project.id, row.contractor_id]), {
        contract_value: contractValue.value === '' ? null : contractValue.value,
    }, {
        preserveScroll: true,
        onSuccess: () => { editingContractor.value = null; },
    });
}

function contractBarClass(status) {
    if (status === 'over') return 'bg-red-500';
    if (status === 'near_limit') return 'bg-amber-500';
    return 'bg-emerald-500';
}

function contractBadgeClass(status) {
    if (status === 'over') return 'bg-red-50 text-red-700';
    if (status === 'near_limit') return 'bg-amber-50 text-amber-700';
    if (status === 'ok') return 'bg-emerald-50 text-emerald-700';
    return 'bg-gray-100 text-gray-600';
}

const actualTotal = computed(() => props.phases.reduce((sum, phase) => sum + Number(phase.actual || 0), 0));
const remaining = computed(() => Number(props.budget?.total || 0) - actualTotal.value);

const editing = ref(null);
const editForm = reactive({ amount: 0, description: '', category: '' });

const newLine = useForm({
    phase_id: '',
    category: 'materials',
    description: '',
    amount: null,
});

function generateFromQuote() {
    const message = props.budget
        ? 'Se creeaza o versiune noua a bugetului din oferta acceptata. Versiunea curenta ramane in istoric si o poti reactiva. Continui?'
        : 'Generezi bugetul pe etape din oferta acceptata?';
    if (!window.confirm(message)) return;
    router.post(route('projects.budget.generate', props.project.id), {}, { preserveScroll: true });
}

function startEdit(line) {
    editing.value = line.id;
    editForm.amount = line.amount;
    editForm.description = line.description || '';
    editForm.category = line.category;
}

function saveLine(line, phaseId) {
    router.patch(route('projects.budget.lines.update', [props.project.id, line.id]), {
        phase_id: phaseId,
        category: editForm.category,
        description: editForm.description,
        amount: editForm.amount,
    }, {
        preserveScroll: true,
        onSuccess: () => { editing.value = null; },
    });
}

function assignPhase(line, phaseId) {
    if (!phaseId) return;
    router.patch(route('projects.budget.lines.update', [props.project.id, line.id]), {
        phase_id: phaseId,
        category: line.category,
        description: line.description,
        amount: line.amount,
    }, { preserveScroll: true });
}

function deleteLine(line) {
    if (!window.confirm('Stergi aceasta linie de buget?')) return;
    router.delete(route('projects.budget.lines.destroy', [props.project.id, line.id]), { preserveScroll: true });
}

function addLine() {
    newLine.post(route('projects.budget.lines.store', props.project.id), {
        preserveScroll: true,
        onSuccess: () => newLine.reset('description', 'amount'),
    });
}

function activateVersion(version) {
    router.post(route('projects.budget.versions.activate', [props.project.id, version.id]), {}, { preserveScroll: true });
}

function formatCurrency(value) {
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'RON', maximumFractionDigits: 2 }).format(value || 0);
}

function formatPct(value) {
    return new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 1 }).format(Number(value || 0)) + '%';
}
</script>
