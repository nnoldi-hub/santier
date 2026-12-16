<template>
    <AppLayout :title="`Acte si autorizare - ${scope.name}`">
        <div class="mb-5">
            <Link :href="backUrl" class="text-sm text-gray-500 hover:text-gray-700">&larr; {{ scope.name }}</Link>
            <h2 class="text-xl font-semibold text-gray-800 mt-1">Documentatie si autorizare</h2>
            <p class="text-sm text-gray-500">
                {{ scope.name }}<span v-if="scope.type === 'group'"> · o singura lista pentru toate cele {{ scope.halls }} hale</span>
                · actele, avizele si taxele de dinainte de inceperea lucrarilor
            </p>
        </div>

        <!-- Nothing yet -->
        <section v-if="!items.length" class="rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-700">
            <p class="mb-2">Pregatesc pentru tine:</p>
            <ul class="mb-4 list-disc pl-5 text-gray-600">
                <li>etapa <strong>Documentatie si autorizare</strong>, prima in lista de etape{{ scope.type === 'group' ? ', pe fiecare hala' : '' }};</li>
                <li>lista obisnuita de acte: certificat de urbanism, topo, geotehnic, avize (apa, energie, gaze, mediu, ISU, DSP), proiect, autorizatie, taxe, anunt de incepere; o modifici cum vrei;</li>
                <li>costurile de servicii si taxe deja inregistrate (de ex. topografia impartita pe hale) se muta pe aceasta etapa.</li>
            </ul>
            <div v-if="canEdit" class="flex flex-wrap gap-2">
                <button v-if="projectGroup" type="button" class="rounded-lg bg-sky-600 px-4 py-2 font-medium text-white hover:bg-sky-700" @click="router.post(route('permits.group.start', projectGroup.id))">
                    Pregateste pentru tot santierul „{{ projectGroup.name }}” (recomandat)
                </button>
                <button type="button" :class="projectGroup ? 'rounded-lg border border-gray-300 px-4 py-2 text-gray-700 hover:bg-gray-50' : 'rounded-lg bg-sky-600 px-4 py-2 font-medium text-white hover:bg-sky-700'" @click="start">
                    {{ projectGroup ? 'Doar pentru acest proiect' : 'Pregateste etapa si lista de acte' }}
                </button>
            </div>
            <p v-else class="text-gray-500">Nu ai drept de modificare pe acest santier.</p>
        </section>

        <template v-else>
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
                <div class="rounded-xl border border-gray-200 bg-white p-4">
                    <div class="text-xs uppercase tracking-wider text-gray-400">Acte rezolvate</div>
                    <div class="text-lg font-semibold text-gray-800">{{ summary.done }} din {{ summary.total }}</div>
                    <div class="mt-2 h-1.5 rounded bg-gray-100"><div class="h-1.5 rounded bg-emerald-500" :style="{ width: `${Math.round(100 * summary.done / summary.total)}%` }"></div></div>
                </div>
                <div class="rounded-xl border border-gray-200 bg-white p-4">
                    <div class="text-xs uppercase tracking-wider text-gray-400">Inceperea lucrarilor</div>
                    <div class="text-lg font-semibold" :class="summary.ready_to_start ? 'text-emerald-700' : 'text-amber-700'">
                        {{ summary.ready_to_start ? 'Se poate incepe' : `Lipsesc ${summary.missing_before_start}` }}
                    </div>
                    <div v-if="!summary.ready_to_start && summary.expired.length" class="text-xs text-red-600">{{ summary.expired.length }} expirate</div>
                </div>
                <div class="rounded-xl border border-gray-200 bg-white p-4">
                    <div class="text-xs uppercase tracking-wider text-gray-400">Cost estimat</div>
                    <div class="text-lg font-semibold text-gray-800">{{ money(summary.estimated || null) }}</div>
                    <div class="text-xs text-gray-500">fara TVA, din lista</div>
                </div>
                <div class="rounded-xl border border-gray-200 bg-white p-4">
                    <div class="text-xs uppercase tracking-wider text-gray-400">Cost real pe etapa</div>
                    <div class="text-lg font-semibold" :class="summary.estimated > 0 && phase.actual > summary.estimated ? 'text-red-600' : 'text-gray-800'">{{ money(phase.actual) }}</div>
                    <div class="text-xs text-gray-500">{{ scope.type === 'group' ? 'toate halele, ' : '' }}facturi si cheltuieli pe etapa</div>
                </div>
            </div>

            <div v-if="!phase.ready && canEdit" class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                <span>Etapa Documentatie si autorizare lipseste pe {{ scope.type === 'group' ? `${scope.halls - phase.with_phase} hale` : 'proiect' }} (de ex. o hala adaugata ulterior).</span>
                <button type="button" class="font-medium underline" @click="start">Adauga etapa</button>
            </div>

            <section class="rounded-xl border border-gray-200 bg-white p-4 mb-4">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                    <h3 class="font-semibold text-sm text-gray-800">Lista de acte</h3>
                    <label class="flex items-center gap-2 text-xs text-gray-600">
                        <input v-model="hideDone" type="checkbox" class="rounded border-gray-300" /> ascunde actele rezolvate
                    </label>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead>
                            <tr class="text-left text-xs text-gray-500 border-b">
                                <th class="py-2 pr-3 font-medium">Act / taxa</th>
                                <th class="py-2 pr-3 font-medium">Stare</th>
                                <th class="py-2 pr-3 font-medium">Expira</th>
                                <th class="py-2 pr-3 font-medium text-right">Estimat</th>
                                <th class="py-2 pr-3 font-medium text-right">Real</th>
                                <th class="py-2 pr-3"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="item in visibleItems" :key="item.id">
                                <tr class="border-b" :class="item.status === 'not_needed' ? 'text-gray-400' : ''">
                                    <td class="py-2 pr-3">
                                        <div class="font-medium" :class="item.status === 'not_needed' ? 'line-through' : 'text-gray-800'">{{ item.name }}</div>
                                        <div class="text-xs text-gray-500">
                                            <span v-if="item.authority">{{ item.authority }}</span>
                                            <span v-if="item.document_no"> · nr. {{ item.document_no }}</span>
                                            <span v-if="item.obtained_on"> · obtinut {{ item.obtained_on }}</span>
                                            <span v-else-if="item.submitted_on"> · depus {{ item.submitted_on }}</span>
                                            <span v-if="!item.required_before_start"> · nu blocheaza inceperea</span>
                                        </div>
                                    </td>
                                    <td class="py-2 pr-3">
                                        <select v-if="canEdit" :value="item.status" class="rounded-lg border px-2 py-1 text-sm" :class="statusClass(item.status)" @change="save(item, { status: $event.target.value })">
                                            <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                                        </select>
                                        <span v-else class="rounded-full px-2 py-0.5 text-xs" :class="statusClass(item.status)">{{ statuses[item.status] }}</span>
                                    </td>
                                    <td class="py-2 pr-3 whitespace-nowrap" :class="expiryClass(item)">{{ item.expires_on || '-' }}</td>
                                    <td class="py-2 pr-3 text-right whitespace-nowrap">{{ money(item.estimated_cost) }}</td>
                                    <td class="py-2 pr-3 text-right whitespace-nowrap" :class="item.actual_cost !== null && item.estimated_cost !== null && item.actual_cost > item.estimated_cost ? 'text-red-600' : ''">{{ money(item.actual_cost) }}</td>
                                    <td class="py-2 pr-3 text-right whitespace-nowrap">
                                        <button v-if="canEdit" type="button" class="text-sky-700 hover:underline text-xs" @click="toggle(item)">{{ editing === item.id ? 'Inchide' : 'Detalii' }}</button>
                                    </td>
                                </tr>
                                <tr v-if="editing === item.id" class="border-b bg-gray-50">
                                    <td colspan="6" class="p-3">
                                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 text-sm">
                                            <label class="block sm:col-span-2"><span class="text-xs text-gray-600">Nume</span>
                                                <input v-model="editForm.name" type="text" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                                            <label class="block sm:col-span-2"><span class="text-xs text-gray-600">Institutie / furnizor</span>
                                                <input v-model="editForm.authority" type="text" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                                            <label class="block"><span class="text-xs text-gray-600">Depus pe</span>
                                                <input v-model="editForm.submitted_on" type="date" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                                            <label class="block"><span class="text-xs text-gray-600">Obtinut pe</span>
                                                <input v-model="editForm.obtained_on" type="date" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                                            <label class="block"><span class="text-xs text-gray-600">Valabil pana la</span>
                                                <input v-model="editForm.expires_on" type="date" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                                            <label class="block"><span class="text-xs text-gray-600">Nr. act / aviz</span>
                                                <input v-model="editForm.document_no" type="text" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                                            <label class="block"><span class="text-xs text-gray-600">Cost estimat (lei, fara TVA{{ scope.type === 'group' ? ', tot santierul' : '' }})</span>
                                                <input v-model="editForm.estimated_cost" type="number" min="0" step="0.01" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                                            <label class="block sm:col-span-2 lg:col-span-3"><span class="text-xs text-gray-600">Factura / cheltuiala care il plateste (costul real)</span>
                                                <select v-model="editForm.cost_source" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5">
                                                    <option value="">- nelegat -</option>
                                                    <option v-for="option in costOptions" :key="option.value" :value="option.value">{{ option.label }} · {{ money(option.amount) }}</option>
                                                </select></label>
                                            <label class="block sm:col-span-2 lg:col-span-3"><span class="text-xs text-gray-600">Note</span>
                                                <input v-model="editForm.notes" type="text" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                                            <label class="flex items-center gap-2 self-end pb-2 text-xs text-gray-700">
                                                <input v-model="editForm.required_before_start" type="checkbox" class="rounded border-gray-300" /> necesar inainte de inceperea lucrarilor
                                            </label>
                                        </div>
                                        <div class="mt-3 flex flex-wrap items-center gap-3">
                                            <button type="button" class="rounded-lg bg-sky-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-sky-700 disabled:opacity-50" :disabled="editForm.processing" @click="saveEdit(item)">Salveaza</button>
                                            <button type="button" class="text-xs text-red-600 hover:underline" @click="remove(item)">Scoate din lista</button>
                                            <span v-if="Object.keys(editForm.errors).length" class="text-xs text-red-600">{{ Object.values(editForm.errors)[0] }}</span>
                                        </div>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <form v-if="canEdit" class="mt-4 flex flex-wrap items-end gap-2 text-sm" @submit.prevent="add">
                    <label class="block grow"><span class="text-xs text-gray-600">Adauga un act sau o taxa</span>
                        <input v-model="addForm.name" type="text" placeholder="ex. Aviz Transelectrica, Taxa racord" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                    <label class="block"><span class="text-xs text-gray-600">Cost estimat</span>
                        <input v-model="addForm.estimated_cost" type="number" min="0" step="0.01" class="mt-1 w-32 rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                    <button type="submit" class="rounded-lg border border-gray-300 px-3 py-1.5 text-gray-700 hover:bg-gray-50" :disabled="addForm.processing || !addForm.name">Adauga</button>
                    <span v-if="addForm.errors.name" class="text-xs text-red-600">{{ addForm.errors.name }}</span>
                </form>
            </section>

            <section v-if="canEdit" class="rounded-xl border border-gray-200 bg-white p-4 text-sm">
                <h3 class="font-semibold text-gray-800 mb-1">Buget pentru etapa</h3>
                <p class="text-gray-600 mb-3">
                    Pune costul estimat din lista ({{ money(summary.estimated || null) }}) in bugetul de cost al etapei Documentatie si autorizare<span v-if="scope.type === 'group'">, impartit pe hale dupa o cheie</span>.
                    Se face o versiune noua de buget; restul liniilor raman la fel. Daca o refaci, linia se inlocuieste.
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <select v-if="scope.type === 'group'" v-model="budgetForm.allocation_key_id" class="rounded-lg border border-gray-300 px-2 py-1.5">
                        <option value="">Alege cheia de impartire...</option>
                        <option v-for="key in keys" :key="key.id" :value="key.id">{{ key.name }}</option>
                    </select>
                    <button type="button" class="rounded-lg bg-sky-600 px-3 py-1.5 font-medium text-white hover:bg-sky-700 disabled:opacity-50"
                        :disabled="budgetForm.processing || !summary.estimated || (scope.type === 'group' && !budgetForm.allocation_key_id)" @click="putInBudget">
                        Pune in buget
                    </button>
                    <span v-if="budgetForm.errors.allocation_key_id" class="text-xs text-red-600">{{ budgetForm.errors.allocation_key_id }}</span>
                </div>
            </section>
        </template>
    </AppLayout>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    scope: { type: Object, required: true },
    items: { type: Array, default: () => [] },
    summary: { type: Object, default: null },
    phase: { type: Object, default: () => ({ ready: true, with_phase: 0, actual: 0 }) },
    costOptions: { type: Array, default: () => [] },
    statuses: { type: Object, default: () => ({}) },
    keys: { type: Array, default: () => [] },
    projectGroup: { type: Object, default: null },
    backUrl: { type: String, required: true },
    canEdit: { type: Boolean, default: false },
});

const owner = computed(() => (props.scope.type === 'group' ? { project_group_id: props.scope.id } : { project_id: props.scope.id }));

const hideDone = ref(false);
const visibleItems = computed(() => props.items.filter((item) => !hideDone.value || !['obtained', 'not_needed'].includes(item.status)));

const editing = ref(null);
const editForm = useForm({
    name: '', authority: '', submitted_on: '', obtained_on: '', expires_on: '', document_no: '',
    estimated_cost: '', cost_source: '', notes: '', required_before_start: true,
});
const addForm = useForm({ name: '', estimated_cost: '' });
const budgetForm = useForm({ allocation_key_id: props.keys.length === 1 ? props.keys[0].id : '' });

function start() {
    router.post(props.scope.type === 'group' ? route('permits.group.start', props.scope.id) : route('permits.project.start', props.scope.id));
}

function toggle(item) {
    if (editing.value === item.id) {
        editing.value = null;
        return;
    }
    editing.value = item.id;
    const fields = {
        name: item.name,
        authority: item.authority || '',
        submitted_on: item.submitted_on || '',
        obtained_on: item.obtained_on || '',
        expires_on: item.expires_on || '',
        document_no: item.document_no || '',
        estimated_cost: item.estimated_cost ?? '',
        cost_source: item.cost_source || '',
        notes: item.notes || '',
        required_before_start: item.required_before_start,
    };
    editForm.defaults(fields);
    editForm.reset();
    editForm.clearErrors();
}

function clean(data) {
    const out = {};
    Object.entries(data).forEach(([key, value]) => { out[key] = value === '' ? null : value; });
    return out;
}

function save(item, data) {
    router.patch(route('permits.items.update', item.id), data, { preserveScroll: true });
}

function saveEdit(item) {
    editForm.transform((data) => clean(data)).patch(route('permits.items.update', item.id), {
        preserveScroll: true,
        onSuccess: () => { editing.value = null; },
    });
}

function remove(item) {
    if (!window.confirm(`Scot „${item.name}” din lista?`)) return;
    router.delete(route('permits.items.destroy', item.id), { preserveScroll: true, onSuccess: () => { editing.value = null; } });
}

function add() {
    addForm.transform((data) => ({ ...clean(data), ...owner.value })).post(route('permits.items.store'), {
        preserveScroll: true,
        onSuccess: () => addForm.reset(),
    });
}

function putInBudget() {
    budgetForm.transform((data) => ({ ...clean(data), ...owner.value })).post(route('permits.budget'), { preserveScroll: true });
}

function statusClass(status) {
    return {
        todo: 'border-gray-300 bg-white text-gray-700',
        submitted: 'border-sky-300 bg-sky-50 text-sky-800',
        obtained: 'border-emerald-300 bg-emerald-50 text-emerald-800',
        not_needed: 'border-gray-200 bg-gray-50 text-gray-400',
    }[status] || '';
}

function expiryClass(item) {
    if (!item.expires_on || item.status === 'not_needed') return 'text-gray-500';
    const days = (new Date(item.expires_on) - new Date(new Date().toDateString())) / 86400000;
    if (days < 0) return 'text-red-600 font-medium';
    if (days <= 30) return 'text-amber-700 font-medium';
    return 'text-gray-700';
}

function money(value) {
    if (value === null || value === undefined || value === '') return '-';
    return `${Number(value).toLocaleString('ro-RO', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} RON`;
}
</script>
