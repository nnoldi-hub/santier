<template>
    <AppLayout title="Cost Control Center">
        <div class="flex items-center justify-between mb-6">
            <div>
                <h2 class="text-xl font-semibold text-gray-800">Cost Control Center</h2>
                <Link :href="route('start.index')" class="ml-3 text-sm font-normal text-sky-700 hover:underline">Start rapid din facturi</Link>
                <p class="text-sm text-gray-500 mt-1">Buget, oferta acceptata si cost real pentru fiecare proiect. Apasa pe un proiect ca sa vezi etapele si costurile din spatele cifrelor. Toate sumele sunt fara TVA.</p>
            </div>
            <Link :href="route('exports.index')" class="text-sm text-gray-500 hover:text-gray-700">Vezi exporturi</Link>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-5 gap-4 mb-4">
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Proiecte</div>
                <div class="text-xl font-semibold text-gray-800">{{ summary.projects_count }}</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Buget total</div>
                <div class="text-xl font-semibold text-gray-800">{{ formatCurrency(summary.budget_total) }}</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Oferte acceptate</div>
                <div class="text-xl font-semibold text-gray-800">{{ formatCurrency(summary.accepted_total) }}</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Cost real</div>
                <div class="text-xl font-semibold text-gray-800">{{ formatCurrency(summary.actual_total) }}</div>
                <div v-if="summary.forecast_total" class="text-xs text-gray-500 mt-1">estimat la final {{ formatCurrency(summary.forecast_total) }}</div>
                <div v-if="summary.euro && summary.euro.eur" class="text-xs text-gray-500" :title="`Fiecare cost la cursul BNR din ziua lui; curs mediu ${summary.euro.avg_rate}`">≈ {{ formatEuro(summary.euro.eur) }} la cursul BNR al fiecarui cost</div>
            </div>
            <div class="bg-white border border-gray-200 rounded-xl p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Necesita atentie</div>
                <div class="text-xl font-semibold" :class="attentionCount > 0 ? 'text-red-600' : 'text-gray-800'">{{ attentionCount }}</div>
                <div class="text-xs text-gray-500 mt-1">{{ summary.over_budget_count || 0 }} peste buget · {{ summary.at_risk_count || 0 }} de verificat · {{ summary.missing_costs_count || 0 }} costuri lipsa</div>
            </div>
        </div>

        <div class="bg-white border border-gray-200 rounded-xl p-4 mb-4">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
                <h3 class="font-semibold text-sm text-gray-800">Proiecte dupa riscul de buget</h3>
                <span class="text-xs text-gray-500">Cost real = facturi materiale + facturi subcontractori + pontaj</span>
            </div>
            <div v-if="projects.length === 0" class="text-sm text-gray-400">Nu exista proiecte pentru tracking.</div>
            <div v-else class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-gray-500 border-b">
                            <th class="py-2 pr-3">Proiect</th>
                            <th class="py-2 pr-3">Buget</th>
                            <th class="py-2 pr-3">Acceptat</th>
                            <th class="py-2 pr-3">Cost real</th>
                            <th class="py-2 pr-3 min-w-[220px]">Buget consumat vs. progres</th>
                            <th class="py-2 pr-3">Estimat la final</th>
                            <th class="py-2 pr-3">Stare</th>
                            <th class="py-2 pr-3">Marja</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in sortedProjects" :key="String(row.project_id)" class="border-b last:border-0 align-top">
                            <td class="py-2 pr-3">
                                <Link :href="route('cost-tracking.show', row.project_id)" class="font-medium text-gray-800 hover:text-sky-700 hover:underline">{{ row.project_name }}</Link>
                                <div class="text-xs text-gray-500">
                                    {{ pluralize(row.quotes_count, 'oferta', 'oferte') }} ·
                                    <Link :href="route('projects.budget.show', row.project_id)" class="hover:text-sky-700 hover:underline">buget pe etape</Link>
                                </div>
                            </td>
                            <td class="py-2 pr-3">
                                <div>{{ formatDiff(row.budget) }}</div>
                                <div v-if="row.budget_source_label && row.budget !== null" class="text-xs text-gray-500">{{ row.budget_source_label }}</div>
                            </td>
                            <td class="py-2 pr-3">{{ formatCurrency(row.accepted_total_net) }}</td>
                            <td class="py-2 pr-3">
                                <div>{{ formatCurrency(row.actual_total) }}</div>
                                <div class="text-xs text-gray-500">{{ breakdown(row) }}</div>
                            </td>
                            <td class="py-2 pr-3">
                                <template v-if="row.budget_consumed_pct !== null && row.budget_consumed_pct !== undefined">
                                    <div class="relative h-2 rounded-full bg-gray-100 mt-1.5">
                                        <div class="absolute inset-y-0 left-0 rounded-full" :class="barClass(row.budget_status)" :style="{ width: clampPct(row.budget_consumed_pct) + '%' }" />
                                        <div v-if="row.progress_pct !== null && row.progress_pct !== undefined" class="absolute -top-1 -bottom-1 w-0.5 bg-gray-700" :style="{ left: clampPct(row.progress_pct) + '%' }" :title="'Progres ' + row.progress_pct + '%'" />
                                    </div>
                                    <div class="text-xs text-gray-600 mt-1.5">
                                        {{ formatPct(row.budget_consumed_pct) }} consumat ·
                                        <span v-if="row.progress_pct !== null && row.progress_pct !== undefined">progres {{ row.progress_pct }}%</span>
                                        <span v-else>fara etape</span>
                                    </div>
                                    <div class="text-xs mt-0.5" :class="Number(row.budget_remaining) < 0 ? 'text-red-600' : 'text-gray-500'">
                                        {{ Number(row.budget_remaining) < 0 ? 'Depasit cu ' + formatCurrency(Math.abs(row.budget_remaining)) : 'Ramas ' + formatCurrency(row.budget_remaining) }}
                                    </div>
                                </template>
                                <span v-else class="text-xs text-gray-400">Seteaza bugetul proiectului</span>
                            </td>
                            <td class="py-2 pr-3 whitespace-nowrap">
                                <template v-if="row.forecast_total !== null && row.forecast_total !== undefined">
                                    <div class="font-medium" :class="Number(row.forecast_vs_budget) > 0 ? 'text-red-600' : 'text-gray-800'">{{ formatCurrency(row.forecast_total) }}</div>
                                    <div v-if="row.forecast_vs_budget !== null && row.forecast_vs_budget !== undefined" class="text-xs" :class="Number(row.forecast_vs_budget) > 0 ? 'text-red-600' : 'text-gray-500'">
                                        {{ Number(row.forecast_vs_budget) > 0 ? '+' + formatCurrency(row.forecast_vs_budget) + ' peste buget' : 'in buget' }}
                                    </div>
                                </template>
                                <span v-else class="text-gray-400">-</span>
                            </td>
                            <td class="py-2 pr-3">
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap" :class="badgeClass(row.budget_status)">{{ row.budget_status_label }}</span>
                                <div v-if="row.subcontractors_over_count > 0" class="text-xs text-red-600 mt-1 whitespace-nowrap">{{ row.subcontractors_over_count }} subcontr. peste contract</div>
                            </td>
                            <td class="py-2 pr-3 font-medium" :class="marginClass(row.margin_net)">
                                {{ formatDiff(row.margin_net) }}
                                <div v-if="row.forecast_margin !== null && row.forecast_margin !== undefined" class="text-xs font-normal" :class="marginClass(row.forecast_margin)">la final {{ formatDiff(row.forecast_margin) }}</div>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p class="text-xs text-gray-500 mt-3">
                    Bara arata cat din buget s-a cheltuit, iar linia neagra progresul lucrarilor (media etapelor).
                    „Estimat la final” = de la {{ summary.forecast_pace_min_progress || 20 }}% progres, costul de pana acum impartit la progres (acelasi ritm); inainte, costul de pana acum plus bugetul lucrarii ramase.
                    „De verificat” = costul estimat la final depaseste bugetul cu cel putin {{ summary.at_risk_tolerance_pts || 15 }}% (etapele neincepute nu intra aici).
                    „Costuri lipsa?” = progresul e cu cel putin {{ summary.missing_costs_gap_pts || 30 }} de puncte inaintea costurilor: probabil lipsesc facturi sau pontaj.
                </p>
            </div>
        </div>
    </AppLayout>
</template>

<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { pluralize } from '@/utils/pluralize';

const props = defineProps({
    projects: Array,
    filters: Object,
    summary: Object,
});

const statusOrder = { over_budget: 0, at_risk: 1, missing_costs: 2, on_track: 3, no_budget: 4 };

const attentionCount = computed(() => Number(props.summary?.over_budget_count || 0) + Number(props.summary?.at_risk_count || 0) + Number(props.summary?.missing_costs_count || 0));

const sortedProjects = computed(() => {
    return [...props.projects].sort((left, right) => {
        const byStatus = (statusOrder[left.budget_status] ?? 9) - (statusOrder[right.budget_status] ?? 9);
        if (byStatus !== 0) return byStatus;
        const gapLeft = Math.abs(Number(left.budget_gap_pts ?? 0));
        const gapRight = Math.abs(Number(right.budget_gap_pts ?? 0));
        return gapRight - gapLeft;
    });
});

function formatCurrency(value) {
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'RON', maximumFractionDigits: 2 }).format(value || 0);
}

function formatEuro(value) {
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'EUR', maximumFractionDigits: 0 }).format(value || 0);
}

function breakdown(row) {
    const parts = [
        ['Mat.', row.actual_materials],
        ['Subcontr.', row.actual_subcontractors],
        ['Manopera', row.actual_labor],
        ['Utilaje', row.actual_equipment],
        ['Alte costuri', row.actual_other],
    ].filter(([, value]) => Number(value || 0) !== 0);

    return parts.map(([label, value]) => `${label} ${formatCurrency(value)}`).join(' · ');
}

function formatDiff(value) {
    if (value === null || value === undefined || value === '') return '-';
    return formatCurrency(value);
}

function formatPct(value) {
    return new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 1 }).format(Number(value || 0)) + '%';
}

function clampPct(value) {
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

function marginClass(value) {
    if (value === null || value === undefined) return 'text-gray-500';
    return Number(value) < 0 ? 'text-red-600' : 'text-green-600';
}
</script>
