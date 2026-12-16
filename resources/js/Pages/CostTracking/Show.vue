<template>
    <AppLayout :title="'Cost Control Center - ' + project.name">
        <div class="flex flex-wrap items-start justify-between gap-3 mb-6">
            <div>
                <Link :href="route('cost-tracking.index')" class="text-sm text-gray-500 hover:text-gray-700">&larr; Toate proiectele</Link>
                <h2 class="text-xl font-semibold text-gray-800 mt-1">{{ project.name }}</h2>
                <p class="text-sm text-gray-500">
                    <span v-if="project.client">{{ project.client }} · </span>Cost Control Center · sume fara TVA
                </p>
            </div>
            <div class="flex items-center gap-2">
                <span class="inline-flex items-center rounded-full px-3 py-1 text-sm font-medium" :class="badgeClass(summary.status)">{{ summary.status_label }}</span>
                <Link :href="route('projects.budget.show', project.id)" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Buget pe etape</Link>
                <Link :href="route('projects.stock.show', project.id)" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Stoc santier</Link>
                <Link :href="group ? route('contractor-offers.group', group.id) : route('contractor-offers.project', project.id)" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Oferte constructori</Link>
                <Link :href="permits?.url || route('permits.project', project.id)" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">Acte si autorizare</Link>
                <Link v-if="group" :href="route('project-groups.show', group.id)" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">{{ group.name }}</Link>
            </div>
        </div>

        <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-4">
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Vandut</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(summary.sold) }}</div>
                <div class="text-xs text-gray-500">oferte acceptate</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Buget de cost</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(summary.budget) }}</div>
                <div class="text-xs text-gray-500">
                    <template v-if="summary.budget !== null">{{ summary.budget_source_label }}</template>
                    <Link v-else-if="canEdit" :href="route('projects.budget.import.show', project.id)" class="text-sky-700 hover:underline">importa din Excel</Link>
                    <template v-else>fara buget</template>
                </div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Cost real</div>
                <div class="text-lg font-semibold" :class="summary.budget !== null && summary.actual > summary.budget ? 'text-red-600' : 'text-gray-800'">{{ money(summary.actual) }}</div>
                <div class="text-xs text-gray-500">
                    <template v-if="summary.consumed_pct !== null">{{ pct(summary.consumed_pct) }} din buget</template>
                    <template v-if="summary.progress_pct !== null"> · progres {{ summary.progress_pct }}%</template>
                </div>
                <div v-if="euro && euro.eur" class="text-xs text-gray-600 mt-1" :title="`Fiecare cost la cursul BNR din ziua lui; curs mediu ${euro.avg_rate}`">
                    ≈ {{ euro_(euro.eur) }}<span v-if="euro.area"> · {{ euro_(euro.per_sqm_eur, 2) }}/m² · {{ money(euro.per_sqm) }}/m²</span>
                </div>
                <div v-else-if="euro && euro.missing > 0 && summary.actual > 0" class="text-xs text-gray-400 mt-1">euro: lipsesc cursurile BNR pentru {{ euro.missing }} costuri</div>
                <div v-else-if="euro && euro.area && summary.actual > 0" class="text-xs text-gray-600 mt-1">{{ money(euro.per_sqm) }}/m²</div>
            </div>
            <div class="bg-white border rounded-xl p-4" :class="summary.forecast_vs_budget > 0 ? 'border-red-200 bg-red-50/40' : 'border-gray-200'">
                <div class="text-xs uppercase tracking-wider text-gray-400">Estimat la final</div>
                <div class="text-lg font-semibold" :class="summary.forecast_vs_budget > 0 ? 'text-red-600' : 'text-gray-800'">{{ money(summary.forecast) }}</div>
                <div class="text-xs text-gray-500">
                    <template v-if="summary.forecast !== null">
                        {{ summary.forecast_label }}<template v-if="summary.forecast_vs_budget !== null"> · {{ summary.forecast_vs_budget > 0 ? '+' + money(summary.forecast_vs_budget) + ' peste buget' : 'in buget' }}</template>
                    </template>
                    <template v-else-if="summary.status === 'missing_costs'">nu se poate estima: lipsesc costuri</template>
                    <template v-else>nu se poate estima inca</template>
                </div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400">Marja</div>
                <div class="text-lg font-semibold" :class="marginClass(summary.forecast_margin ?? summary.margin)">{{ money(summary.forecast_margin ?? summary.margin) }}</div>
                <div class="text-xs text-gray-500">
                    {{ summary.forecast_margin !== null ? 'estimata la final' : 'pana acum' }}
                    · planificata {{ money(summary.planned_margin) }}
                </div>
            </div>
        </div>

        <PermitsBanner v-if="permits?.summary" :summary="permits.summary" :url="permits.url" :scope="permits.scope" />

        <div v-if="summary.unassigned_actual > 0" class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
            {{ money(summary.unassigned_actual) }} cost real nu este pus pe nicio etapa, asa ca etapele par mai ieftine decat sunt.
            <button type="button" class="font-medium underline" @click="select('none')">Vezi costurile fara etapa</button>
        </div>

        <section class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                <h3 class="font-semibold text-sm text-gray-800">Pe etape</h3>
                <span class="text-xs text-gray-500">Apasa pe o etapa ca sa vezi costurile din spatele cifrei. Bara: buget consumat; linia neagra: progresul lucrarii. Estimat final: de la 20% progres la ritmul de pana acum, inainte restul lucrarii la buget.</span>
            </div>

            <div v-if="rows.length === 0" class="text-sm text-gray-400">Proiectul nu are etape si nici costuri.</div>

            <div v-else class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs text-gray-500 border-b">
                            <th class="py-2 pr-3 font-medium">Etapa</th>
                            <th class="py-2 pr-3 font-medium text-right">Vandut</th>
                            <th class="py-2 pr-3 font-medium text-right">Buget</th>
                            <th class="py-2 pr-3 font-medium text-right">Real</th>
                            <th class="py-2 pr-3 font-medium text-right">Estimat final</th>
                            <th class="py-2 pr-3 font-medium w-48">Consum vs. progres</th>
                            <th class="py-2 pr-3 font-medium text-right">Marja</th>
                            <th class="py-2 pr-3 font-medium">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in rows"
                            :key="row.key"
                            class="border-b last:border-0 cursor-pointer align-top"
                            :class="[selected === row.key ? 'bg-sky-50' : 'hover:bg-gray-50', row.key === 'none' ? 'text-amber-900' : '']"
                            @click="select(row.key)"
                        >
                            <td class="py-2 pr-3">
                                <div class="font-medium">{{ row.name }}</div>
                                <div v-if="row.progress_pct !== null" class="text-xs text-gray-500">progres {{ row.progress_pct }}%</div>
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">{{ money(row.sold) }}</td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">
                                {{ money(row.budget) }}
                                <div v-if="row.budget !== null && row.budget_source_label && !hasActiveBudget" class="text-xs text-gray-400">{{ row.budget_source_label }}</div>
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap font-medium" :class="row.budget !== null && row.actual > row.budget ? 'text-red-600' : ''">
                                {{ money(row.actual) }}
                                <div class="text-xs font-normal text-gray-400">{{ categorySummary(row.actual_by_category) }}</div>
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap">
                                <template v-if="row.forecast !== null">
                                    <span :class="row.forecast_vs_budget > 0 ? 'text-red-600 font-medium' : ''">{{ money(row.forecast) }}</span>
                                    <div v-if="row.forecast_vs_budget > 0" class="text-xs text-red-600">+{{ money(row.forecast_vs_budget) }}</div>
                                </template>
                                <span v-else class="text-gray-400">-</span>
                            </td>
                            <td class="py-2 pr-3">
                                <template v-if="row.consumed_pct !== null">
                                    <div class="relative h-2 rounded-full bg-gray-100 mt-1.5">
                                        <div class="absolute inset-y-0 left-0 rounded-full" :class="barClass(row.status)" :style="{ width: clamp(row.consumed_pct) + '%' }" />
                                        <div v-if="row.progress_pct !== null" class="absolute -top-1 -bottom-1 w-0.5 bg-gray-700" :style="{ left: clamp(row.progress_pct) + '%' }" />
                                    </div>
                                    <div class="text-xs mt-1" :class="row.remaining < 0 ? 'text-red-600' : 'text-gray-500'">
                                        {{ pct(row.consumed_pct) }} · {{ row.remaining < 0 ? 'depasit cu ' + money(-row.remaining) : 'ramas ' + money(row.remaining) }}
                                    </div>
                                </template>
                                <span v-else class="text-xs text-gray-400">fara buget</span>
                            </td>
                            <td class="py-2 pr-3 text-right whitespace-nowrap font-medium" :class="marginClass(row.margin)">{{ money(row.margin) }}</td>
                            <td class="py-2 pr-3">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap" :class="badgeClass(row.status)">{{ row.status_label }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                <h3 class="font-semibold text-sm text-gray-800">
                    Costuri: {{ selectedRow ? selectedRow.name : 'tot proiectul' }}
                    <span class="font-normal text-gray-500">· {{ money(filteredTotal) }} in {{ filteredEntries.length }} inregistrari</span>
                </h3>
                <div class="flex flex-wrap gap-1.5">
                    <button v-if="selected" type="button" class="rounded-full border border-gray-200 px-2.5 py-1 text-xs text-gray-600 hover:bg-gray-50" @click="select(null)">Tot proiectul</button>
                    <button
                        v-for="(label, key) in usedCategories"
                        :key="key"
                        type="button"
                        class="rounded-full border px-2.5 py-1 text-xs"
                        :class="category === key ? 'bg-slate-900 text-white border-slate-900' : 'border-gray-200 text-gray-600 hover:bg-gray-50'"
                        @click="category = category === key ? null : key"
                    >{{ label }}</button>
                </div>
            </div>

            <div v-if="filteredEntries.length === 0" class="text-sm text-gray-400">Nicio inregistrare de cost.</div>
            <div v-else class="overflow-x-auto max-h-[28rem] overflow-y-auto">
                <table class="min-w-full text-sm">
                    <thead class="sticky top-0 bg-white">
                        <tr class="text-left text-xs text-gray-500 border-b">
                            <th class="py-2 pr-3 font-medium">Data</th>
                            <th class="py-2 pr-3 font-medium">Descriere</th>
                            <th class="py-2 pr-3 font-medium">Categorie</th>
                            <th v-if="!selected" class="py-2 pr-3 font-medium">Etapa</th>
                            <th class="py-2 pr-3 font-medium text-right">Suma</th>
                            <th class="py-2 pr-3 font-medium"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="entry in filteredEntries" :key="entry.id" class="border-b last:border-0 align-top">
                            <td class="py-1.5 pr-3 text-gray-500 whitespace-nowrap">{{ entry.date || '-' }}</td>
                            <td class="py-1.5 pr-3">
                                <div class="text-gray-800">{{ entry.description || entry.source_label }}</div>
                                <div class="text-xs text-gray-400">{{ entry.source_label }}</div>
                            </td>
                            <td class="py-1.5 pr-3 text-gray-600">{{ categoryLabels[entry.category] || entry.category }}</td>
                            <td v-if="!selected" class="py-1.5 pr-3 text-gray-600">{{ phaseName(entry.phase_key) }}</td>
                            <td class="py-1.5 pr-3 text-right whitespace-nowrap font-medium" :class="entry.amount < 0 ? 'text-purple-700' : ''">{{ money(entry.amount) }}</td>
                            <td class="py-1.5 pr-3 text-right whitespace-nowrap">
                                <select
                                    v-if="canEdit && entry.assignable && entry.phase_key === 'none' && phaseOptions.length"
                                    class="border border-gray-300 rounded px-2 py-1 text-xs mr-2"
                                    @change="assign(entry, $event.target.value)"
                                >
                                    <option value="">Pune pe etapa...</option>
                                    <option v-for="phase in phaseOptions" :key="phase.id" :value="phase.id">{{ phase.name }}</option>
                                </select>
                                <select
                                    v-if="canEdit && allocationKeys.length && entry.source_key && !entry.split"
                                    class="border border-gray-300 rounded px-2 py-1 text-xs mr-2"
                                    @change="split(entry, $event.target.value); $event.target.value = ''"
                                >
                                    <option value="">Imparte pe...</option>
                                    <option v-for="key in allocationKeys" :key="key.id" :value="key.id">{{ key.name }}</option>
                                </select>
                                <button v-if="canEdit && entry.split && entry.source_key !== 'expense'" type="button" class="text-xs text-gray-500 hover:underline mr-2" @click="unsplit(entry)">anuleaza impartirea</button>
                                <a v-if="entry.url" :href="entry.url" class="text-xs text-sky-700 hover:underline">Deschide</a>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="entriesTotal > entries.length" class="text-xs text-gray-400 mt-2">Sunt afisate cele mai recente {{ entriesLimit }} din {{ entriesTotal }} inregistrari; totalurile de mai sus includ tot.</p>
        </section>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-4">
            <section class="bg-white border border-gray-200 rounded-xl p-4">
                <h3 class="font-semibold text-sm text-gray-800 mb-3">Pe categorii</h3>
                <div v-if="categories.length === 0" class="text-sm text-gray-400">Fara buget si fara costuri.</div>
                <div v-for="row in categories" :key="row.category" class="py-2 border-t border-gray-100 first:border-t-0">
                    <div class="flex items-center justify-between text-sm">
                        <span class="text-gray-700">{{ row.label }}</span>
                        <span>
                            <span class="font-medium" :class="row.budget && row.actual > row.budget ? 'text-red-600' : 'text-gray-800'">{{ money(row.actual) }}</span>
                            <span v-if="row.budget !== null" class="text-gray-400"> / {{ money(row.budget) }}</span>
                        </span>
                    </div>
                    <div v-if="row.consumed_pct !== null" class="h-1.5 rounded-full bg-gray-100 mt-1.5">
                        <div class="h-1.5 rounded-full" :class="row.consumed_pct > 100 ? 'bg-red-500' : 'bg-sky-500'" :style="{ width: clamp(row.consumed_pct) + '%' }" />
                    </div>
                    <div v-if="!row.tracked" class="text-xs text-gray-400 mt-1">Costul real pentru aceasta categorie nu se inregistreaza inca.</div>
                </div>
                <div v-if="stock && stock.has_movements" class="mt-3 rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600">
                    Din materialele facturate: {{ money(stock.consumed_value) }} consumate pe etape, {{ money(stock.on_site_value) }} inca pe santier.
                    <Link :href="route('projects.stock.show', project.id)" class="text-sky-700 hover:underline">Stoc santier</Link>
                </div>
            </section>

            <section class="bg-white border border-gray-200 rounded-xl p-4">
                <h3 class="font-semibold text-sm text-gray-800 mb-3">Cost real pe luni</h3>
                <div class="flex items-end gap-1 h-36">
                    <div v-for="month in months" :key="month.month" class="flex-1 flex flex-col items-center justify-end h-full" :title="month.month + ': ' + money(month.amount) + ' (cumulat ' + money(month.cumulative) + ')'">
                        <div class="w-full rounded-t bg-sky-500" :class="month.amount < 0 ? 'bg-purple-400' : ''" :style="{ height: barHeight(month.amount) + '%' }" />
                        <div class="text-[10px] text-gray-400 mt-1">{{ month.month.slice(5) }}</div>
                    </div>
                </div>
                <p class="text-xs text-gray-500 mt-2">
                    Ultimele {{ months.length }} luni. Cumulat la zi: {{ money(months.length ? months[months.length - 1].cumulative : 0) }}<template v-if="summary.budget !== null"> din {{ money(summary.budget) }}</template>.
                </p>
            </section>
        </div>

        <section v-if="contracts && contracts.length" class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <h3 class="font-semibold text-sm text-gray-800 mb-3">Contracte cu constructorii<span v-if="group" class="font-normal text-gray-500"> · cota acestei hale</span></h3>
            <table class="min-w-full text-sm">
                <tbody>
                    <tr v-for="row in contracts" :key="row.id" class="border-t border-gray-100 first:border-t-0">
                        <td class="py-1.5 pr-3 text-gray-800">{{ row.work }} <span class="text-xs text-gray-500">· {{ row.contractor }}</span></td>
                        <td class="py-1.5 pr-3 text-right whitespace-nowrap">{{ money(row.invoiced) }} <span class="text-gray-400">/ {{ money(row.contracted) }}</span></td>
                        <td class="py-1.5 pr-3 text-right whitespace-nowrap text-xs" :class="row.over ? 'font-medium text-red-700' : 'text-gray-600'">
                            {{ row.over ? `depasit cu ${money(-row.remaining)}` : `ramas ${money(row.remaining)}` }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section v-if="subcontractors.length" class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <h3 class="font-semibold text-sm text-gray-800 mb-3">Subcontractori: contractat vs. facturat</h3>
            <table class="min-w-full text-sm">
                <tbody>
                    <tr v-for="row in subcontractors" :key="row.contractor_id" class="border-t border-gray-100 first:border-t-0">
                        <td class="py-1.5 pr-3 text-gray-800">{{ row.contractor_name }}</td>
                        <td class="py-1.5 pr-3 text-right whitespace-nowrap">{{ money(row.invoiced) }} <span class="text-gray-400">/ {{ money(row.contracted) }}</span></td>
                        <td class="py-1.5 pr-3 text-right">
                            <span class="rounded-full px-2 py-0.5 text-xs" :class="contractClass(row.status)">{{ row.status_label }}</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>
    </AppLayout>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PermitsBanner from '@/Components/PermitsBanner.vue';

const props = defineProps({
    project: { type: Object, required: true },
    summary: { type: Object, required: true },
    phases: { type: Array, default: () => [] },
    unassigned: { type: Object, default: null },
    categories: { type: Array, default: () => [] },
    months: { type: Array, default: () => [] },
    entries: { type: Array, default: () => [] },
    entriesTotal: { type: Number, default: 0 },
    entriesLimit: { type: Number, default: 500 },
    subcontractors: { type: Array, default: () => [] },
    hasActiveBudget: { type: Boolean, default: false },
    phaseOptions: { type: Array, default: () => [] },
    canEdit: { type: Boolean, default: false },
    categoryLabels: { type: Object, default: () => ({}) },
    stock: { type: Object, default: null },
    allocationKeys: { type: Array, default: () => [] },
    group: { type: Object, default: null },
    permits: { type: Object, default: null },
    euro: { type: Object, default: null },
    contracts: { type: Array, default: () => [] },
});

const selected = ref(null);
const category = ref(null);

const rows = computed(() => (props.unassigned ? [...props.phases, props.unassigned] : props.phases));
const selectedRow = computed(() => rows.value.find((row) => row.key === selected.value) || null);

const filteredEntries = computed(() => props.entries.filter((entry) =>
    (selected.value === null || entry.phase_key === selected.value)
    && (category.value === null || entry.category === category.value)));

const filteredTotal = computed(() => filteredEntries.value.reduce((sum, entry) => sum + Number(entry.amount || 0), 0));

const usedCategories = computed(() => {
    const used = {};
    props.entries.forEach((entry) => { used[entry.category] = props.categoryLabels[entry.category] || entry.category; });
    return used;
});

const maxMonth = computed(() => Math.max(1, ...props.months.map((month) => Math.abs(Number(month.amount || 0)))));

function select(key) {
    selected.value = selected.value === key ? null : key;
    category.value = null;
}

function phaseName(key) {
    return rows.value.find((row) => row.key === key)?.name || '-';
}

function assign(entry, phaseId) {
    if (!phaseId) return;
    router.post(route('cost-tracking.entries.phase', [props.project.id, entry.id]), { phase_id: Number(phaseId) }, { preserveScroll: true });
}

function split(entry, keyId) {
    if (!keyId) return;
    const key = props.allocationKeys.find((item) => String(item.id) === String(keyId));
    if (!window.confirm('Imparti tot costul „' + (entry.description || entry.source_label) + '” pe centrele de cost dupa cheia „' + (key?.name || '') + '”?')) return;
    router.post(route('cost-allocations.store'), { type: entry.source_key, id: entry.source_id, allocation_key_id: Number(keyId) }, { preserveScroll: true });
}

function unsplit(entry) {
    if (!window.confirm('Anulezi impartirea? Tot costul revine pe proiectul documentului.')) return;
    router.delete(route('cost-allocations.destroy'), { data: { type: entry.source_key, id: entry.source_id }, preserveScroll: true });
}

function categorySummary(byCategory) {
    const parts = Object.entries(byCategory || {})
        .filter(([, value]) => Number(value) !== 0)
        .map(([key, value]) => (props.categoryLabels[key] || key).slice(0, 4) + '. ' + compact(value));
    return parts.join(' · ');
}

function barHeight(amount) {
    return Math.max(Number(amount) !== 0 ? 3 : 0, Math.round(Math.abs(Number(amount || 0)) / maxMonth.value * 100));
}

function euro_(value, decimals = 0) {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'EUR', minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(value);
}

function money(value) {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'RON', maximumFractionDigits: 0 }).format(value);
}

function compact(value) {
    return new Intl.NumberFormat('ro-RO', { notation: 'compact', maximumFractionDigits: 1 }).format(value);
}

function pct(value) {
    return new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 1 }).format(Number(value || 0)) + '%';
}

function clamp(value) {
    return Math.max(0, Math.min(100, Number(value || 0)));
}

function barClass(status) {
    if (status === 'over_budget') return 'bg-red-500';
    if (status === 'at_risk') return 'bg-amber-500';
    if (status === 'missing_costs') return 'bg-sky-500';
    return 'bg-emerald-500';
}

function badgeClass(status) {
    if (status === 'over_budget') return 'bg-red-50 text-red-700';
    if (status === 'at_risk') return 'bg-amber-50 text-amber-700';
    if (status === 'missing_costs') return 'bg-sky-50 text-sky-700';
    if (status === 'on_track') return 'bg-emerald-50 text-emerald-700';
    return 'bg-gray-100 text-gray-600';
}

function contractClass(status) {
    if (status === 'over') return 'bg-red-50 text-red-700';
    if (status === 'near_limit') return 'bg-amber-50 text-amber-700';
    if (status === 'ok') return 'bg-emerald-50 text-emerald-700';
    return 'bg-gray-100 text-gray-600';
}

function marginClass(value) {
    if (value === null || value === undefined) return 'text-gray-500';
    return Number(value) < 0 ? 'text-red-600' : 'text-green-700';
}
</script>
