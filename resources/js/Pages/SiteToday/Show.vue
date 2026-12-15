<template>
    <AppLayout :title="'Azi - ' + project.name">
        <div class="max-w-xl pb-10">
            <Link :href="route('site-today.index')" class="text-sm text-gray-500">&larr; Santiere</Link>
            <h2 class="text-xl font-semibold text-gray-800 mt-1">{{ project.name }}</h2>
            <div class="mt-2 flex items-center gap-2">
                <input :value="date" type="date" class="rounded-lg border border-gray-300 px-3 py-2.5 text-base" @change="changeDate($event.target.value)" />
                <span v-if="isToday" class="text-sm text-gray-500">azi</span>
                <button v-else type="button" class="text-sm text-sky-700 underline" @click="changeDate(null)">inapoi la azi</button>
            </div>

            <!-- Pontaj -->
            <section class="mt-5 rounded-xl border border-gray-200 bg-white p-4">
                <h3 class="text-base font-semibold text-gray-900">Pontaj</h3>
                <p v-if="!plans.length" class="mt-2 text-sm text-gray-500">
                    Santierul nu are echipe planificate.
                    <Link :href="route('site-organization.index', project.id)" class="text-sky-700 underline">Adauga personal in Organizare santier</Link>.
                </p>

                <div v-for="plan in plans" :key="plan.id" class="mt-4 border-t border-gray-100 pt-4 first:border-0 first:pt-0">
                    <div class="font-medium text-gray-900">{{ plan.label }}</div>
                    <div v-if="plan.phase" class="text-sm text-gray-500">{{ plan.phase }}</div>

                    <div v-if="plan.entries.length" class="mt-2 space-y-1">
                        <div v-for="entry in plan.entries" :key="entry.id" class="flex items-center justify-between rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                            <span>Inregistrat: {{ number(entry.hours) }} h<span v-if="entry.notes" class="text-emerald-600"> ({{ entry.notes }})</span></span>
                            <button v-if="canEdit" type="button" class="px-2 py-1 text-red-600" @click="removeEntry(plan, entry)">Sterge</button>
                        </div>
                    </div>

                    <div v-if="canEdit" class="mt-3 grid grid-cols-2 gap-3">
                        <Stepper v-model="sheet[plan.id].people" label="Oameni" :step="1" :min="0" />
                        <Stepper v-model="sheet[plan.id].hours" label="Ore fiecare" :step="0.5" :min="0" :max="24" />
                    </div>
                    <div v-if="canEdit" class="mt-1 text-sm text-gray-500">Total: {{ number(sheet[plan.id].people * sheet[plan.id].hours) }} ore</div>
                </div>

                <button
                    v-if="canEdit && plans.length"
                    type="button"
                    :disabled="savingSheet || totalHours === 0"
                    class="mt-4 w-full rounded-xl bg-orange-500 py-3.5 text-base font-semibold text-white active:bg-orange-600 disabled:opacity-50"
                    @click="saveTimesheet"
                >
                    {{ savingSheet ? 'Se salveaza...' : 'Salveaza pontajul (' + number(totalHours) + ' h)' }}
                </button>
            </section>

            <!-- Bon de consum -->
            <section class="mt-4 rounded-xl border border-gray-200 bg-white p-4">
                <h3 class="text-base font-semibold text-gray-900">Bon de consum</h3>

                <div v-if="consumption.length" class="mt-2 space-y-1">
                    <div v-for="item in consumption" :key="item.id" class="rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-900">
                        {{ number(item.quantity) }} {{ item.unit }} {{ item.material }}<span v-if="item.phase" class="text-sky-700"> · {{ item.phase }}</span>
                    </div>
                </div>

                <p v-if="!stock.length" class="mt-2 text-sm text-gray-500">
                    Nu e niciun material pe stocul santierului. Materialele intra din facturile cu material ales pe linii.
                </p>
                <p v-else-if="!phases.length" class="mt-2 text-sm text-gray-500">Proiectul nu are etape: adauga etape ca sa poti trece consumul.</p>

                <template v-else-if="canEdit">
                    <label class="mt-3 block text-sm text-gray-600">Etapa</label>
                    <select v-model="bon.phase_id" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-3 text-base">
                        <option :value="null" disabled>Alege etapa</option>
                        <option v-for="phase in phases" :key="phase.id" :value="phase.id">{{ phase.name }}</option>
                    </select>

                    <div v-for="(line, index) in bon.rows" :key="index" class="mt-3 rounded-lg border border-gray-200 p-3">
                        <select v-model="line.key" class="w-full rounded-lg border border-gray-300 px-3 py-3 text-base">
                            <option value="" disabled>Material</option>
                            <option v-for="item in stock" :key="item.key" :value="item.key">{{ item.material }} ({{ number(item.on_site) }} {{ item.unit }})</option>
                        </select>
                        <div class="mt-2 flex items-center gap-2">
                            <input v-model.number="line.quantity" type="number" inputmode="decimal" min="0" step="any" placeholder="Cantitate" class="w-full rounded-lg border border-gray-300 px-3 py-3 text-base" />
                            <span class="w-12 text-sm text-gray-500">{{ unitOf(line.key) }}</span>
                            <button v-if="bon.rows.length > 1" type="button" class="px-2 py-3 text-sm text-red-600" @click="bon.rows.splice(index, 1)">Sterge</button>
                        </div>
                    </div>

                    <button type="button" class="mt-3 w-full rounded-xl border border-dashed border-gray-300 py-3 text-sm text-gray-600" @click="bon.rows.push({ key: '', quantity: null })">+ inca un material</button>

                    <p v-if="bonError" class="mt-2 text-sm text-red-600">{{ bonError }}</p>

                    <button
                        type="button"
                        :disabled="bon.processing || !bonReady"
                        class="mt-3 w-full rounded-xl bg-slate-900 py-3.5 text-base font-semibold text-white disabled:opacity-50"
                        @click="saveBon"
                    >
                        {{ bon.processing ? 'Se salveaza...' : 'Salveaza bonul de consum' }}
                    </button>
                </template>
            </section>

            <div class="mt-4 flex flex-wrap gap-3 text-sm">
                <Link :href="route('projects.stock.show', project.id)" class="text-sky-700 underline">Stoc santier</Link>
                <Link :href="route('cost-tracking.show', project.id)" class="text-sky-700 underline">Cost Control Center</Link>
            </div>
        </div>
    </AppLayout>
</template>

<script setup>
import { computed, h, reactive, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    project: { type: Object, required: true },
    date: { type: String, required: true },
    isToday: { type: Boolean, default: true },
    plans: { type: Array, default: () => [] },
    stock: { type: Array, default: () => [] },
    phases: { type: Array, default: () => [] },
    consumption: { type: Array, default: () => [] },
    canEdit: { type: Boolean, default: false },
});

// Big +/- buttons: easier with a finger (and gloves) than a number field.
const Stepper = (stepProps, { emit }) => {
    const value = Number(stepProps.modelValue || 0);
    const set = (next) => emit('update:modelValue', Math.min(stepProps.max ?? 9999, Math.max(stepProps.min ?? 0, Math.round(next * 2) / 2)));
    const button = (text, delta) => h('button', {
        type: 'button',
        class: 'h-12 w-12 shrink-0 rounded-lg border border-gray-300 text-xl font-semibold text-gray-700 active:bg-gray-100',
        onClick: () => set(value + delta),
    }, text);

    return h('div', [
        h('div', { class: 'text-sm text-gray-600 mb-1' }, stepProps.label),
        h('div', { class: 'flex items-center gap-1.5' }, [
            button('−', -stepProps.step),
            h('input', {
                type: 'number',
                inputmode: 'decimal',
                value,
                class: 'h-12 w-full min-w-0 rounded-lg border border-gray-300 text-center text-lg',
                onChange: (event) => set(Number(event.target.value || 0)),
            }),
            button('+', stepProps.step),
        ]),
    ]);
};
Stepper.props = ['modelValue', 'label', 'step', 'min', 'max'];
Stepper.emits = ['update:modelValue'];

const sheet = reactive({});
function resetSheet() {
    props.plans.forEach((plan) => {
        sheet[plan.id] = { people: plan.entries.length ? 0 : plan.headcount, hours: 8 };
    });
}
resetSheet();
watch(() => props.plans, resetSheet);

const savingSheet = ref(false);
const totalHours = computed(() => props.plans.reduce((sum, plan) => sum + (sheet[plan.id]?.people || 0) * (sheet[plan.id]?.hours || 0), 0));

function saveTimesheet() {
    router.post(route('site-today.timesheet', props.project.id), {
        date: props.date,
        rows: props.plans.map((plan) => ({ staff_plan_id: plan.id, people: sheet[plan.id].people, hours: sheet[plan.id].hours })),
    }, {
        preserveScroll: true,
        onStart: () => { savingSheet.value = true; },
        onFinish: () => { savingSheet.value = false; },
    });
}

function removeEntry(plan, entry) {
    if (!window.confirm('Stergi pontajul de ' + number(entry.hours) + ' h?')) return;
    router.delete(route('site-organization.staff-plans.time-entries.destroy', [props.project.id, plan.id, entry.id]), { preserveScroll: true });
}

const bon = useForm({ phase_id: null, rows: [{ key: '', quantity: null }] });
const bonError = computed(() => Object.values(bon.errors)[0] || null);
const bonReady = computed(() => bon.phase_id && bon.rows.some((line) => line.key && Number(line.quantity) > 0));

function unitOf(key) {
    return props.stock.find((item) => item.key === key)?.unit || '';
}

function saveBon() {
    bon.transform((data) => ({
        phase_id: data.phase_id,
        date: props.date,
        rows: data.rows
            .filter((line) => line.key && Number(line.quantity) > 0)
            .map((line) => {
                const item = props.stock.find((stockItem) => stockItem.key === line.key);
                return { material_id: item.material_id, unit: item.unit, quantity: Number(line.quantity) };
            }),
    })).post(route('projects.stock.consume', props.project.id), {
        preserveScroll: true,
        onSuccess: () => bon.reset('rows'),
    });
}

function changeDate(value) {
    router.get(route('site-today.show', props.project.id), value ? { data: value } : {}, { preserveScroll: false });
}

function number(value) {
    return new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 2 }).format(Number(value || 0));
}
</script>
