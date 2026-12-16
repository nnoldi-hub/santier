<template>
    <AppLayout :title="group.name">
        <div class="flex flex-wrap items-start justify-between gap-3 mb-5">
            <div>
                <Link :href="route('project-groups.index')" class="text-sm text-gray-500 hover:text-gray-700">&larr; Santiere</Link>
                <h2 class="text-xl font-semibold text-gray-800 mt-1">{{ group.name }}</h2>
                <p class="text-sm text-gray-500">{{ projects.length }} centre de cost · sume fara TVA</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Link :href="route('contractor-offers.group', group.id)" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Oferte constructori</Link>
                <Link :href="route('permits.group', group.id)" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Acte si autorizare</Link>
                <Link :href="route('expenses.index')" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Cheltuieli comune</Link>
            </div>
        </div>

        <PermitsBanner v-if="permits" :summary="permits" :url="route('permits.group', group.id)" />
        <div v-else-if="canManage && projects.length" class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900">
            <span>Pregateste etapa <strong>Documentatie si autorizare</strong> pe toate cele {{ projects.length }} hale: lista de acte (certificat de urbanism, avize, autorizatie, taxe) si costurile lor pe etapa.</span>
            <button type="button" class="rounded-lg bg-sky-600 px-3 py-1.5 font-medium text-white hover:bg-sky-700" @click="router.post(route('permits.group.start', group.id))">Pregateste etapa</button>
        </div>

        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
            <div class="rounded-xl border border-gray-200 bg-white p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Vandut</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(totals.sold) }}</div>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Buget de cost</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(totals.budget) }}</div>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Cost real</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(totals.actual) }}</div>
                <div v-if="euro && euro.eur" class="text-xs text-gray-600 mt-1" :title="`Fiecare cost la cursul BNR din ziua lui; curs mediu ${euro.avg_rate}`">
                    ≈ {{ eur(euro.eur) }}<span v-if="euro.area"> · {{ eur(euro.per_sqm_eur, 2) }}/m² pe {{ number(euro.area) }} m²</span>
                </div>
                <div v-else-if="euro && euro.missing > 0 && totals.actual > 0" class="text-xs text-gray-400 mt-1">euro: lipsesc cursurile BNR pentru {{ euro.missing }} costuri</div>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Estimat la final</div>
                <div class="text-lg font-semibold" :class="totals.budget !== null && totals.forecast > totals.budget ? 'text-red-600' : 'text-gray-800'">{{ money(totals.forecast) }}</div>
            </div>
        </div>

        <section class="rounded-xl border border-gray-200 bg-white p-4 mb-4">
            <h3 class="font-semibold text-sm text-gray-800 mb-3">Centre de cost</h3>
            <p v-if="!projects.length" class="text-sm text-gray-500">Santierul nu are inca centre de cost.</p>
            <div v-else class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs text-gray-500 border-b">
                            <th class="py-2 pr-3 font-medium">Centru de cost</th>
                            <th class="py-2 pr-3 font-medium">Cod contabil</th>
                            <th class="py-2 pr-3 font-medium">Suprafata m²</th>
                            <th class="py-2 pr-3 font-medium text-right">Buget</th>
                            <th class="py-2 pr-3 font-medium text-right">Real</th>
                            <th class="py-2 pr-3 font-medium text-right">Real EUR</th>
                            <th class="py-2 pr-3 font-medium text-right">EUR/m²</th>
                            <th class="py-2 pr-3 font-medium text-right">Estimat final</th>
                            <th class="py-2 pr-3 font-medium">Status</th>
                            <th class="py-2 pr-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="project in projects" :key="project.id" class="border-b last:border-0">
                            <td class="py-2 pr-3">
                                <Link :href="route('cost-tracking.show', project.id)" class="font-medium text-gray-800 hover:text-sky-700 hover:underline">{{ project.name }}</Link>
                                <div v-if="project.progress_pct !== null" class="text-xs text-gray-500">progres {{ project.progress_pct }}%</div>
                            </td>
                            <td class="py-2 pr-3">
                                <input v-if="canManage" v-model="codesForm.codes[project.id]" type="text" maxlength="50" placeholder="ex. H01" class="w-24 rounded-lg border border-gray-300 px-2 py-1 text-sm" />
                                <span v-else class="text-gray-700">{{ project.cost_center_code || '-' }}</span>
                            </td>
                            <td class="py-2 pr-3">
                                <input v-if="canManage" v-model="codesForm.areas[project.id]" type="number" min="0" step="0.01" placeholder="ex. 590" class="w-24 rounded-lg border border-gray-300 px-2 py-1 text-sm" />
                                <span v-else class="text-gray-700">{{ project.area_sqm ?? '-' }}</span>
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">{{ money(project.budget) }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">
                                {{ money(project.actual) }}
                                <div v-if="project.per_sqm" class="text-xs text-gray-500">{{ money(project.per_sqm) }}/m²</div>
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">{{ eur(project.actual_eur) }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">{{ eur(project.per_sqm_eur, 2) }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap" :class="project.forecast_vs_budget > 0 && ['over_budget', 'at_risk'].includes(project.status) ? 'text-red-600 font-medium' : ''">{{ money(project.forecast) }}</td>
                            <td class="py-2 pr-3"><span class="rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap" :class="badgeClass(project.status)">{{ project.status_label }}</span></td>
                            <td class="py-2 pr-3 text-right">
                                <button v-if="canManage" type="button" class="text-xs text-gray-500 hover:text-red-600" @click="detach(project)">scoate</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="canManage && projects.length" class="mt-3 flex flex-wrap items-center gap-3">
                <button type="button" :disabled="codesForm.processing || !codesChanged" class="rounded-lg bg-slate-900 px-3 py-1.5 text-sm font-medium text-white disabled:opacity-50" @click="saveCodes">Salveaza codurile si suprafetele</button>
                <button type="button" class="text-xs text-sky-700 hover:underline" @click="fillCodes">Completeaza H01, H02 ... in ordinea de mai sus</button>
                <span class="text-xs text-gray-500">Codul din programul de contabilitate; apare in exportul pentru contabil.</span>
                <span v-if="latestRate" class="text-xs text-gray-500">Euro: fiecare cost la cursul BNR din ziua lui (ultimul curs: {{ latestRate.rate }} lei, {{ latestRate.date }}).</span>
                <p v-if="codesForm.errors.codes" class="w-full text-sm text-red-600">{{ codesForm.errors.codes }}</p>
                <p v-if="Object.keys(codesForm.errors).some((key) => key.startsWith('areas'))" class="w-full text-sm text-red-600">{{ Object.entries(codesForm.errors).find(([key]) => key.startsWith('areas'))[1] }}</p>
            </div>

            <form v-if="canManage" class="mt-4 grid gap-3 md:grid-cols-2" @submit.prevent="attachForm.post(route('project-groups.projects.attach', group.id), { preserveScroll: true, onSuccess: () => attachForm.reset() })">
                <div v-if="freeProjects.length">
                    <label class="text-xs text-gray-500">Adauga proiecte existente</label>
                    <select v-model="attachForm.project_ids" multiple class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1 text-sm h-28">
                        <option v-for="project in freeProjects" :key="project.id" :value="project.id">{{ project.name }}</option>
                    </select>
                </div>
                <div>
                    <label class="text-xs text-gray-500">Sau creeaza centre de cost noi, unul pe linie</label>
                    <textarea v-model="attachForm.hall_names" rows="4" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></textarea>
                </div>
                <div class="md:col-span-2">
                    <button type="submit" :disabled="attachForm.processing" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50">Adauga pe santier</button>
                </div>
            </form>
        </section>

        <section class="rounded-xl border border-gray-200 bg-white p-4">
            <h3 class="font-semibold text-sm text-gray-800">Chei de repartizare</h3>
            <p class="text-xs text-gray-500 mt-1 mb-3">Dupa ele se impart cheltuielile comune. O cheltuiala impartita pastreaza procentele de la data impartirii, chiar daca schimbi cheia dupa.</p>

            <div v-for="key in keys" :key="key.id" class="mb-3 rounded-lg border border-gray-100 p-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <span class="font-medium text-gray-900">{{ key.name }}</span>
                        <span class="ml-2 text-xs text-gray-500">{{ key.method_label }}</span>
                    </div>
                    <div v-if="canManage" class="flex gap-3 text-xs">
                        <button type="button" class="text-sky-700 hover:underline" @click="editKey(key)">modifica</button>
                        <button type="button" class="text-red-600 hover:underline" @click="removeKey(key)">sterge</button>
                    </div>
                </div>
                <div class="mt-2 flex flex-wrap gap-1.5">
                    <span v-for="project in projects.filter((item) => key.shares[item.id] !== undefined)" :key="project.id" class="rounded-full bg-gray-100 px-2.5 py-1 text-xs text-gray-700">
                        {{ project.name }}: {{ percent(key.shares[project.id]) }}
                        <span v-if="key.method === 'area'" class="text-gray-400">({{ number(key.weights[project.id]) }} m²)</span>
                    </span>
                </div>
            </div>

            <form v-if="canManage && projects.length >= 2" class="mt-4 rounded-lg bg-gray-50 p-3" @submit.prevent="saveKey">
                <div class="font-medium text-sm text-gray-800 mb-2">{{ keyForm.id ? 'Modifica cheia' : 'Cheie noua' }}</div>
                <div class="grid gap-2 sm:grid-cols-2">
                    <input v-model="keyForm.name" type="text" placeholder="Nume, ex. Dupa suprafata" class="rounded-lg border border-gray-300 px-3 py-2 text-sm" />
                    <select v-model="keyForm.method" class="rounded-lg border border-gray-300 px-3 py-2 text-sm" @change="methodChanged">
                        <option v-for="(label, method) in methods" :key="method" :value="method">{{ label }}</option>
                    </select>
                </div>

                <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    <label v-for="project in projects" :key="project.id" class="flex items-center gap-2 text-sm">
                        <span class="w-32 truncate text-gray-700" :title="project.name">{{ project.name }}</span>
                        <template v-if="keyForm.method === 'equal'">
                            <input v-model="keyForm.included[project.id]" type="checkbox" />
                        </template>
                        <template v-else>
                            <input v-model.number="keyForm.weights[project.id]" type="number" min="0" step="any" class="w-28 rounded-lg border border-gray-300 px-2 py-1.5 text-sm" />
                            <span class="text-xs text-gray-500">{{ keyForm.method === 'area' ? 'm²' : '%' }}</span>
                        </template>
                        <span class="text-xs text-gray-400">{{ preview[project.id] !== undefined ? percent(preview[project.id]) : '' }}</span>
                    </label>
                </div>
                <div v-if="keyForm.method !== 'equal'" class="mt-2 flex flex-wrap items-center gap-3 text-xs">
                    <button type="button" class="text-sky-700 hover:underline" @click="sameAreaForAll">
                        Copiaza valoarea primei hale la toate celelalte
                    </button>
                    <span v-if="keyForm.method === 'percent'" :class="Math.abs(percentTotal - 100) < 0.01 ? 'text-emerald-700' : 'text-amber-700'">
                        Total: {{ number(percentTotal) }}% din 100%
                    </span>
                </div>
                <p v-if="keyError" class="mt-2 text-sm text-red-600">{{ keyError }}</p>
                <div class="mt-3 flex gap-2">
                    <button type="submit" :disabled="keyForm.processing" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">Salveaza cheia</button>
                    <button v-if="keyForm.id" type="button" class="rounded-lg px-3 py-2 text-sm text-gray-600" @click="resetKey">Renunta</button>
                </div>
            </form>
        </section>
    </AppLayout>
</template>

<script setup>
import { computed, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PermitsBanner from '@/Components/PermitsBanner.vue';

const props = defineProps({
    group: { type: Object, required: true },
    projects: { type: Array, default: () => [] },
    totals: { type: Object, required: true },
    keys: { type: Array, default: () => [] },
    methods: { type: Object, default: () => ({}) },
    freeProjects: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
    permits: { type: Object, default: null },
    euro: { type: Object, default: null },
    latestRate: { type: Object, default: null },
});

function eur(value, decimals = 0) {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'EUR', minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(value);
}

const attachForm = useForm({ project_ids: [], hall_names: '' });

const codesForm = useForm({ codes: {}, areas: {} });
function loadCodes() {
    const codes = {};
    const areas = {};
    props.projects.forEach((project) => {
        codes[project.id] = project.cost_center_code || '';
        areas[project.id] = project.area_sqm ?? '';
    });
    codesForm.codes = codes;
    codesForm.areas = areas;
    codesForm.defaults({ codes: { ...codes }, areas: { ...areas } });
}
loadCodes();
watch(() => props.projects, loadCodes);

const codesChanged = computed(() => props.projects.some((project) => (codesForm.codes[project.id] || '') !== (project.cost_center_code || '')
    || String(codesForm.areas[project.id] ?? '') !== String(project.area_sqm ?? '')));

function fillCodes() {
    props.projects.forEach((project, index) => {
        codesForm.codes[project.id] = 'H' + String(index + 1).padStart(2, '0');
    });
}

function saveCodes() {
    codesForm.transform((data) => ({
        codes: data.codes,
        areas: Object.fromEntries(Object.entries(data.areas).map(([id, area]) => [id, area === '' || area === null ? null : Number(area)])),
    })).patch(route('project-groups.codes.update', props.group.id), { preserveScroll: true });
}
const keyForm = useForm({ id: null, name: 'Dupa suprafata', method: 'area', weights: {}, included: {} });

const keyError = computed(() => Object.values(keyForm.errors)[0] || null);

const preview = computed(() => {
    const weights = {};
    props.projects.forEach((project) => {
        const weight = keyForm.method === 'equal' ? (keyForm.included[project.id] ? 1 : 0) : Number(keyForm.weights[project.id] || 0);
        if (weight > 0) weights[project.id] = weight;
    });
    const sum = Object.values(weights).reduce((total, weight) => total + weight, 0);
    const result = {};
    if (sum > 0) Object.entries(weights).forEach(([id, weight]) => { result[id] = weight / sum * 100; });
    return result;
});

function resetKey() {
    keyForm.reset();
    keyForm.clearErrors();
    keyForm.weights = {};
    keyForm.included = {};
    props.projects.forEach((project) => { keyForm.included[project.id] = true; });
}
resetKey();

function editKey(key) {
    keyForm.id = key.id;
    keyForm.name = key.name;
    keyForm.method = key.method;
    keyForm.weights = { ...key.weights };
    keyForm.included = {};
    props.projects.forEach((project) => { keyForm.included[project.id] = key.weights[project.id] !== undefined; });
}

const percentTotal = computed(() => props.projects.reduce((sum, project) => sum + Number(keyForm.weights[project.id] || 0), 0));

// Copies the first hall's value to every other hall (the different one is
// then changed by hand).
function sameAreaForAll() {
    const first = props.projects[0];
    const value = first ? keyForm.weights[first.id] : null;
    if (!value) return;
    props.projects.forEach((project) => { keyForm.weights[project.id] = value; });
    keyForm.clearErrors();
}

// m2 and percentages are different numbers: start the new method empty.
function methodChanged() {
    keyForm.weights = {};
    // By area: the areas of the halls, when they are filled in.
    if (keyForm.method === 'area') {
        props.projects.forEach((project) => {
            if (project.area_sqm) keyForm.weights[project.id] = project.area_sqm;
        });
    }
    keyForm.clearErrors();
}

function saveKey() {
    const transform = (data) => ({
        name: data.name,
        method: data.method,
        weights: Object.fromEntries(props.projects.map((project) => [
            project.id,
            data.method === 'equal' ? (data.included[project.id] ? 1 : 0) : Number(data.weights[project.id] || 0),
        ])),
    });

    const options = { preserveScroll: true, onSuccess: () => resetKey() };
    if (keyForm.id) {
        keyForm.transform(transform).patch(route('project-groups.keys.update', [props.group.id, keyForm.id]), options);
    } else {
        keyForm.transform(transform).post(route('project-groups.keys.store', props.group.id), options);
    }
}

function removeKey(key) {
    if (!window.confirm('Stergi cheia „' + key.name + '”? Costurile impartite deja cu ea raman asa.')) return;
    router.delete(route('project-groups.keys.destroy', [props.group.id, key.id]), { preserveScroll: true });
}

function detach(project) {
    if (!window.confirm('Scoti ' + project.name + ' de pe santier? Proiectul ramane, iar costurile impartite deja nu se schimba.')) return;
    router.delete(route('project-groups.projects.detach', [props.group.id, project.id]), { preserveScroll: true });
}

function money(value) {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'RON', maximumFractionDigits: 0 }).format(value);
}

function number(value) {
    return new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 2 }).format(Number(value || 0));
}

function percent(value) {
    return new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 2 }).format(Number(value || 0)) + '%';
}

function badgeClass(status) {
    if (status === 'over_budget') return 'bg-red-50 text-red-700';
    if (status === 'at_risk') return 'bg-amber-50 text-amber-700';
    if (status === 'missing_costs') return 'bg-sky-50 text-sky-700';
    if (status === 'on_track') return 'bg-emerald-50 text-emerald-700';
    if (status === 'benchmark') return 'bg-sky-50 text-sky-700';
    if (status === 'benchmark_over') return 'bg-red-50 text-red-700';
    return 'bg-gray-100 text-gray-600';
}
</script>
