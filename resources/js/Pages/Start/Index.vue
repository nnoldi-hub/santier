<template>
    <AppLayout title="Start rapid">
        <div class="max-w-5xl">
            <h2 class="text-xl font-semibold text-gray-800">Start rapid: costurile santierelor din facturi</h2>
            <p class="text-sm text-gray-500 mt-1 mb-6">
                Cinci pasi, fara alta configurare. La final vezi cat ai cheltuit pe fiecare santier, din facturile tale reale.
            </p>

            <!-- 1. Firma -->
            <section class="bg-white border border-gray-200 rounded-xl p-4 sm:p-5 mb-3">
                <StepTitle :number="1" :done="companies.length > 0" title="Firma ta" />
                <div v-if="companies.length" class="text-sm text-gray-600 mt-2">
                    <span v-for="(company, index) in companies" :key="company.id">{{ index ? ', ' : '' }}{{ company.name }} (CUI {{ company.cui }})</span>
                    <Link :href="route('account.companies.index')" class="ml-2 text-sky-700 hover:underline">modifica</Link>
                </div>
                <form v-else-if="canManage" class="mt-3 grid sm:grid-cols-[1fr_12rem_auto] gap-2" @submit.prevent="addCompany">
                    <input v-model="companyForm.name" type="text" placeholder="Denumirea firmei" class="border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    <input v-model="companyForm.cui" type="text" placeholder="CUI, ex. RO12345678" class="border border-gray-300 rounded-lg px-3 py-2 text-sm" />
                    <button type="submit" :disabled="companyForm.processing" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">Salveaza</button>
                    <p class="sm:col-span-3 text-xs text-gray-500">Facturile se verifica dupa acest CUI: cele emise catre alta firma nu intra pe santierele tale.</p>
                    <p v-if="companyForm.errors.cui || companyForm.errors.name" class="sm:col-span-3 text-sm text-red-600">{{ companyForm.errors.cui || companyForm.errors.name }}</p>
                </form>
                <p v-else class="text-sm text-gray-500 mt-2">Administratorul contului adauga firma si CUI-ul ei.</p>
            </section>

            <!-- 2. Facturi -->
            <section class="bg-white border border-gray-200 rounded-xl p-4 sm:p-5 mb-3">
                <StepTitle :number="2" :done="counts.to_allocate > 0 || counts.imported > 0" title="Facturile de la furnizori" />
                <div class="mt-3 grid md:grid-cols-2 gap-3">
                    <div class="rounded-lg border border-gray-200 p-3">
                        <div class="font-medium text-sm text-gray-800">Direct din SPV (recomandat)</div>
                        <template v-if="anaf.connected">
                            <p class="text-sm text-gray-600 mt-1">Conectat. Facturile noi vin singure in fiecare ora.<span v-if="anaf.last_synced_at"> Ultima verificare: {{ anaf.last_synced_at }}.</span></p>
                            <p v-if="counts.pending" class="text-xs text-gray-500 mt-1">{{ counts.pending }} facturi se descarca inca.</p>
                            <button type="button" :disabled="syncing" class="mt-2 rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="syncNow">
                                {{ syncing ? 'Se verifica SPV...' : 'Verifica acum' }}
                            </button>
                            <p v-if="anaf.last_error" class="text-xs text-red-600 mt-2 whitespace-pre-line">{{ anaf.last_error }}</p>
                        </template>
                        <template v-else-if="!anaf.configured">
                            <p class="text-sm text-gray-500 mt-1">Conectarea la ANAF nu este inca activata pe server. Pana atunci, incarca fisierele alaturi.</p>
                        </template>
                        <template v-else-if="canManage">
                            <p class="text-sm text-gray-600 mt-1">Te autentifici o data cu certificatul digital (tokenul USB). Aducem facturile primite in ultimele 60 de zile.</p>
                            <a :href="route('anaf.connect', { inapoi: 'start' })" class="mt-2 inline-block rounded-lg bg-orange-500 px-4 py-2 text-sm font-medium text-white hover:bg-orange-600">Conecteaza SPV</a>
                        </template>
                        <p v-else class="text-sm text-gray-500 mt-1">Administratorul contului conecteaza SPV-ul.</p>
                    </div>

                    <form class="rounded-lg border border-gray-200 p-3" @submit.prevent="uploadFiles">
                        <div class="font-medium text-sm text-gray-800">Sau incarca fisierele</div>
                        <p class="text-sm text-gray-600 mt-1">XML-uri e-Factura sau arhivele ZIP din SPV, pana la {{ maxUploadFiles }} odata. Le gasesti si in programul tau de facturare, la facturi primite.</p>
                        <input ref="fileInput" type="file" accept=".xml,.zip" multiple class="mt-2 block w-full text-sm" @change="uploadForm.files = Array.from($event.target.files || [])" />
                        <button type="submit" :disabled="uploadForm.processing || !uploadForm.files.length" class="mt-2 rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50">
                            {{ uploadForm.processing ? 'Se citesc...' : 'Incarca ' + (uploadForm.files.length || '') + ' fisiere' }}
                        </button>
                        <p v-if="uploadError" class="text-sm text-red-600 mt-2">{{ uploadError }}</p>
                    </form>
                </div>
            </section>

            <!-- 3. Santiere -->
            <section class="bg-white border border-gray-200 rounded-xl p-4 sm:p-5 mb-3">
                <StepTitle :number="3" :done="projects.length > 0" title="Santierele tale" />
                <div v-if="projects.length" class="flex flex-wrap gap-1.5 mt-3">
                    <span v-for="project in projects" :key="project.id" class="rounded-full bg-gray-100 px-3 py-1 text-sm text-gray-700">{{ project.name }}</span>
                </div>
                <form class="mt-3" @submit.prevent="addProjects">
                    <textarea v-model="projectsForm.names" rows="3" :placeholder="'Un santier pe linie, de exemplu:\nBloc Rezidential Str. Florilor\nHala Depozit Chitila'" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm"></textarea>
                    <div class="flex flex-wrap items-center gap-3 mt-2">
                        <button type="submit" :disabled="projectsForm.processing || !projectsForm.names.trim()" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50">Adauga santierele</button>
                        <span class="text-xs text-gray-500">Doar numele. Etapele, bugetul si echipa le completezi cand ai nevoie.</span>
                    </div>
                    <p v-if="projectsForm.errors.names" class="text-sm text-red-600 mt-1">{{ projectsForm.errors.names }}</p>
                </form>
            </section>

            <!-- 4. Alocare -->
            <section class="bg-white border border-gray-200 rounded-xl p-4 sm:p-5 mb-3">
                <StepTitle :number="4" :done="counts.imported > 0 && counts.to_allocate === 0" :title="'Pune facturile pe santiere' + (counts.to_allocate ? ' (' + counts.to_allocate + ')' : '')" />

                <p v-if="!invoices.length" class="text-sm text-gray-500 mt-2">
                    <template v-if="counts.imported">Toate facturile sunt puse pe santiere.</template>
                    <template v-else>Facturile apar aici dupa pasul 2.</template>
                </p>

                <template v-else>
                    <div v-if="!projects.length" class="mt-2 text-sm text-amber-700">Adauga intai santierele (pasul 3).</div>
                    <div v-else class="mt-3 flex flex-wrap items-center gap-2 text-sm">
                        <span class="text-gray-600">Pune toate pe:</span>
                        <select v-model="bulkProject" class="border border-gray-300 rounded-lg px-2 py-1.5 text-sm">
                            <option :value="null">alege santierul</option>
                            <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
                        </select>
                        <button type="button" :disabled="!bulkProject" class="rounded-lg border border-slate-300 px-3 py-1.5 text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="applyBulk">Aplica</button>
                    </div>

                    <div class="mt-3 divide-y divide-gray-100 border-t border-gray-100">
                        <div v-for="invoice in invoices" :key="invoice.id" class="py-2.5 grid grid-cols-1 sm:grid-cols-[1fr_auto_14rem] gap-2 sm:items-center">
                            <div class="min-w-0">
                                <div class="font-medium text-sm text-gray-800 truncate">{{ invoice.supplier_name || 'Furnizor necunoscut' }}</div>
                                <div class="text-xs text-gray-500">
                                    {{ invoice.invoice_no || '-' }}<span v-if="invoice.issue_date"> · {{ invoice.issue_date }}</span>
                                    <span v-if="invoice.is_credit_note" class="ml-1 rounded bg-purple-50 px-1 text-purple-700">storno</span>
                                    <span v-if="!invoice.from_spv" class="ml-1 text-gray-400">incarcata</span>
                                </div>
                                <div v-if="invoice.other_customer" class="text-xs text-red-600">Emisa catre CUI {{ invoice.customer_cui }}, nu catre firma ta: nu se va importa.</div>
                            </div>
                            <div class="text-sm font-medium text-gray-800 sm:text-right whitespace-nowrap">{{ money(invoice.total, invoice.currency) }}</div>
                            <select v-model="choices[invoice.id]" :disabled="!projects.length || invoice.other_customer" class="border border-gray-300 rounded-lg px-2 py-2 text-sm w-full">
                                <option :value="null">Santier...</option>
                                <option v-for="project in projects" :key="project.id" :value="project.id">{{ project.name }}</option>
                            </select>
                        </div>
                    </div>

                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <button type="button" :disabled="allocating || chosenCount === 0" class="rounded-lg bg-orange-500 px-4 py-2 text-sm font-medium text-white hover:bg-orange-600 disabled:opacity-50" @click="allocate">
                            {{ allocating ? 'Se importa...' : 'Pune ' + chosenCount + ' facturi pe santiere' }}
                        </button>
                        <span class="text-xs text-gray-500">Liniile primesc materialele confirmate deja la acel furnizor; restul le poti completa oricand din factura.</span>
                    </div>
                </template>

                <p v-if="counts.errors" class="text-xs text-red-600 mt-2">
                    {{ counts.errors }} fisiere nu au putut fi citite.
                    <Link :href="route('material-invoices.inbox', { filtru: 'de-importat' })" class="underline">Vezi detalii</Link>
                </p>
            </section>

            <!-- 5. Rezultat -->
            <section class="bg-white border border-gray-200 rounded-xl p-4 sm:p-5 mb-6">
                <StepTitle :number="5" :done="spentTotal > 0" title="Cat ai cheltuit pe fiecare santier" />
                <p v-if="spentTotal === 0" class="text-sm text-gray-500 mt-2">Apare aici dupa ce pui primele facturi pe santiere.</p>
                <div v-else class="mt-3 space-y-2">
                    <Link v-for="project in projectsWithCost" :key="project.id" :href="route('cost-tracking.show', project.id)" class="block rounded-lg border border-gray-100 px-3 py-2 hover:bg-gray-50">
                        <div class="flex items-center justify-between text-sm">
                            <span class="font-medium text-gray-800">{{ project.name }}</span>
                            <span class="font-semibold text-gray-900">{{ money(project.cost) }}</span>
                        </div>
                        <div class="h-1.5 rounded-full bg-gray-100 mt-1.5">
                            <div class="h-1.5 rounded-full bg-sky-500" :style="{ width: Math.max(2, Math.round(project.cost / maxCost * 100)) + '%' }" />
                        </div>
                    </Link>
                    <div class="flex flex-wrap items-center gap-3 pt-2">
                        <Link :href="route('cost-tracking.index')" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white">Deschide Cost Control Center</Link>
                        <span class="text-xs text-gray-500">Urmatorul pas util: bugetul fiecarui santier, ca sa vezi si marja.</span>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>

<script setup>
import { computed, h, reactive, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    companies: { type: Array, default: () => [] },
    anaf: { type: Object, required: true },
    canManage: { type: Boolean, default: false },
    projects: { type: Array, default: () => [] },
    invoices: { type: Array, default: () => [] },
    counts: { type: Object, required: true },
    maxUploadFiles: { type: Number, default: 50 },
});

const StepTitle = (stepProps) => h('div', { class: 'flex items-center gap-2' }, [
    h('span', {
        class: 'flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-bold '
            + (stepProps.done ? 'bg-emerald-500 text-white' : 'bg-gray-200 text-gray-700'),
    }, stepProps.done ? '✓' : String(stepProps.number)),
    h('h3', { class: 'font-semibold text-gray-900' }, stepProps.title),
]);
StepTitle.props = ['number', 'done', 'title'];

const companyForm = useForm({ name: '', cui: '' });
const uploadForm = useForm({ files: [] });
const projectsForm = useForm({ names: '' });
const fileInput = ref(null);
const syncing = ref(false);
const allocating = ref(false);
const bulkProject = ref(null);
const choices = reactive({});

const uploadError = computed(() => Object.values(uploadForm.errors)[0] || null);
const chosenCount = computed(() => props.invoices.filter((invoice) => choices[invoice.id] && !invoice.other_customer).length);
const projectsWithCost = computed(() => props.projects.filter((project) => project.entries > 0).sort((a, b) => b.cost - a.cost));
const spentTotal = computed(() => projectsWithCost.value.reduce((sum, project) => sum + project.cost, 0));
const maxCost = computed(() => Math.max(1, ...projectsWithCost.value.map((project) => Math.abs(project.cost))));

function addCompany() {
    companyForm.post(route('account.companies.store'), { preserveScroll: true, onSuccess: () => companyForm.reset() });
}

function uploadFiles() {
    uploadForm.post(route('start.upload'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            uploadForm.reset();
            if (fileInput.value) fileInput.value.value = '';
        },
    });
}

function addProjects() {
    projectsForm.post(route('start.projects'), { preserveScroll: true, onSuccess: () => projectsForm.reset() });
}

function syncNow() {
    router.post(route('material-invoices.inbox.sync'), {}, {
        preserveScroll: true,
        onStart: () => { syncing.value = true; },
        onFinish: () => { syncing.value = false; },
    });
}

function applyBulk() {
    props.invoices.forEach((invoice) => {
        if (!invoice.other_customer) choices[invoice.id] = bulkProject.value;
    });
}

function allocate() {
    const rows = props.invoices
        .filter((invoice) => choices[invoice.id] && !invoice.other_customer)
        .map((invoice) => ({ message_id: invoice.id, project_id: choices[invoice.id] }));

    router.post(route('start.allocate'), { rows }, {
        preserveScroll: true,
        onStart: () => { allocating.value = true; },
        onFinish: () => { allocating.value = false; },
        onSuccess: () => { Object.keys(choices).forEach((key) => delete choices[key]); },
    });
}

function money(value, currency = 'RON') {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: currency || 'RON', maximumFractionDigits: 0 }).format(value);
}
</script>
