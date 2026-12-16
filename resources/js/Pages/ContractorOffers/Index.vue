<template>
    <AppLayout :title="`Oferte constructori - ${scope.name}`">
        <div class="mb-5">
            <Link :href="backUrl" class="text-sm text-gray-500 hover:text-gray-700">&larr; {{ scope.name }}</Link>
            <h2 class="text-xl font-semibold text-gray-800 mt-1">Oferte si contracte cu constructorii</h2>
            <p class="text-sm text-gray-500">
                {{ scope.name }}<span v-if="scope.type === 'group'"> · {{ scope.halls }} hale</span><span v-if="area"> · {{ number(area) }} m²</span>
                · compari ofertele pe aceeasi lucrare; cea acceptata devine contract si bugetul etapei
            </p>
        </div>

        <!-- Benchmark per m2 -->
        <section class="mb-4 grid gap-3 lg:grid-cols-3">
            <div class="rounded-xl border border-gray-200 bg-white p-4 lg:col-span-2">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Reper pe m² (pentru ce nu are inca oferta)</div>
                <div class="flex flex-wrap items-end gap-3 text-sm">
                    <template v-if="canEdit">
                        <label class="block"><span class="text-xs text-gray-600">EUR/m², toata investitia</span>
                            <input v-model="benchmarkForm.benchmark_eur_sqm" type="number" min="0" step="0.01" placeholder="ex. 350" class="mt-1 w-32 rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                        <button type="button" class="rounded-lg border border-gray-300 px-3 py-1.5 text-gray-700 hover:bg-gray-50" :disabled="benchmarkForm.processing" @click="saveBenchmark">Salveaza reperul</button>
                    </template>
                    <span v-else class="text-lg font-semibold text-gray-800">{{ benchmark.eur_sqm ? `${eur(benchmark.eur_sqm, 2)}/m²` : 'fara reper' }}</span>
                    <div v-if="benchmark.eur_sqm" class="text-gray-700">
                        Real acum: <strong>{{ eur(benchmark.real_eur_sqm, 2) }}/m²</strong>
                        <span v-if="benchmark.pct !== null"> = {{ benchmark.pct }}% din reper</span>
                        <span v-if="benchmark.total_eur" class="text-gray-500"> · reper total {{ eur(benchmark.total_eur) }}</span>
                    </div>
                </div>
                <div v-if="benchmark.pct !== null" class="mt-2 h-1.5 rounded bg-gray-100"><div class="h-1.5 rounded" :class="benchmark.pct > 100 ? 'bg-red-500' : 'bg-sky-500'" :style="{ width: `${Math.min(100, benchmark.pct)}%` }"></div></div>
                <p class="mt-2 text-xs text-gray-500">Ex.: costul pe m² al ultimei hale terminate, sau tinta stabilita de investitor. Nu e buget: arata doar cat din reper s-a cheltuit.</p>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4">
                <div class="text-xs uppercase tracking-wider text-gray-400 mb-1">Contractat</div>
                <div class="text-lg font-semibold text-gray-800">{{ money(benchmark.contracted_ron) }}</div>
                <div class="text-xs text-gray-500">fara TVA, contractele acceptate (cu acte aditionale)</div>
            </div>
        </section>

        <!-- New offer -->
        <section v-if="canEdit" class="mb-4 rounded-xl border border-gray-200 bg-white p-4">
            <button v-if="!showForm" type="button" class="rounded-lg bg-sky-600 px-4 py-2 text-sm font-medium text-white hover:bg-sky-700" @click="openNew">+ Adauga o oferta</button>
            <template v-else>
                <h3 class="font-semibold text-sm text-gray-800 mb-3">{{ editingId ? 'Modifica oferta' : 'Oferta noua' }}</h3>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 text-sm">
                    <label class="block sm:col-span-2"><span class="text-xs text-gray-600">Lucrarea *</span>
                        <input v-model="form.work" list="works-list" type="text" placeholder="ex. Structura metalica, Acoperis, Instalatii electrice" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" />
                        <datalist id="works-list"><option v-for="group in works" :key="group.work" :value="group.work" /></datalist>
                        <span class="text-[11px] text-gray-500">Ofertele cu aceeasi lucrare se compara intre ele.</span></label>
                    <label class="block"><span class="text-xs text-gray-600">Constructor *</span>
                        <input v-model="form.contractor_name" type="text" placeholder="ex. Metal Construct SRL" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                    <label class="block"><span class="text-xs text-gray-600">CUI constructor</span>
                        <input v-model="form.contractor_cui" type="text" placeholder="ex. RO12345678" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" />
                        <span class="text-[11px] text-gray-500">Facturile lui se leaga singure de contract.</span></label>
                    <label class="block"><span class="text-xs text-gray-600">Valoare fara TVA *</span>
                        <div class="mt-1 flex gap-1">
                            <input v-model="form.amount" type="number" min="0" step="0.01" class="w-full rounded-lg border border-gray-300 px-2 py-1.5" />
                            <select v-model="form.currency" class="rounded-lg border border-gray-300 px-2 py-1.5"><option>RON</option><option>EUR</option></select>
                        </div>
                        <span v-if="form.currency === 'EUR'" class="text-[11px] text-gray-500">Se transforma in lei la cursul BNR din data ofertei.</span></label>
                    <label class="block"><span class="text-xs text-gray-600">Data ofertei</span>
                        <input v-model="form.offer_date" type="date" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                    <label class="block"><span class="text-xs text-gray-600">Valabila pana la</span>
                        <input v-model="form.valid_until" type="date" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                    <label class="block"><span class="text-xs text-gray-600">Etapa din buget</span>
                        <input v-model="form.phase_name" type="text" :placeholder="form.work || 'ca lucrarea'" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                    <label class="block"><span class="text-xs text-gray-600">Categorie de cost</span>
                        <select v-model="form.category" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5">
                            <option v-for="(label, key) in categories" :key="key" :value="key">{{ label }}</option>
                        </select></label>
                    <label v-if="scope.type === 'group'" class="block sm:col-span-2"><span class="text-xs text-gray-600">Cum se imparte pe hale</span>
                        <select v-model="form.allocation_key_id" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5">
                            <option value="">Alege cheia (obligatoriu la acceptare)</option>
                            <option v-for="key in keys" :key="key.id" :value="key.id">{{ key.name }}</option>
                        </select></label>
                    <label class="block"><span class="text-xs text-gray-600">Nr. contract</span>
                        <input v-model="form.contract_no" type="text" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                    <label class="block"><span class="text-xs text-gray-600">Oferta (PDF, Excel, poza)</span>
                        <input type="file" class="mt-1 w-full text-xs" @change="form.file = $event.target.files[0]" /></label>
                    <label class="block sm:col-span-2 lg:col-span-4"><span class="text-xs text-gray-600">Note (ce include / ce nu include)</span>
                        <input v-model="form.notes" type="text" class="mt-1 w-full rounded-lg border border-gray-300 px-2 py-1.5" /></label>
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <button type="button" class="rounded-lg bg-sky-600 px-4 py-1.5 text-sm font-medium text-white hover:bg-sky-700 disabled:opacity-50" :disabled="form.processing" @click="submit">{{ editingId ? 'Salveaza' : 'Adauga oferta' }}</button>
                    <button type="button" class="text-sm text-gray-600 hover:underline" @click="closeForm">Renunta</button>
                    <span v-if="Object.keys(form.errors).length" class="text-xs text-red-600">{{ Object.values(form.errors)[0] }}</span>
                </div>
            </template>
        </section>

        <p v-if="!works.length" class="rounded-xl border border-dashed border-gray-300 bg-white p-6 text-sm text-gray-500">
            Nicio oferta inca. Adauga ofertele primite (de ex. 3 oferte pentru structura metalica) si le vezi una langa alta, cu pretul pe m².
        </p>

        <!-- One card per work -->
        <section v-for="group in works" :key="group.work" class="mb-4 rounded-xl border border-gray-200 bg-white p-4">
            <h3 class="font-semibold text-gray-800 mb-3">{{ group.work }} <span class="text-xs font-normal text-gray-500">· {{ group.offers.length }} {{ group.offers.length === 1 ? 'oferta' : 'oferte' }}</span></h3>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs text-gray-500 border-b">
                            <th class="py-2 pr-3 font-medium">Constructor</th>
                            <th class="py-2 pr-3 font-medium text-right">Valoare fara TVA</th>
                            <th class="py-2 pr-3 font-medium text-right">EUR</th>
                            <th class="py-2 pr-3 font-medium text-right">EUR/m²</th>
                            <th class="py-2 pr-3 font-medium">Data / valabila</th>
                            <th class="py-2 pr-3 font-medium">Stare</th>
                            <th class="py-2 pr-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="(offer, index) in group.offers" :key="offer.id">
                            <tr class="border-b" :class="offer.status === 'rejected' ? 'text-gray-400' : ''">
                                <td class="py-2 pr-3">
                                    <div class="font-medium" :class="offer.status === 'rejected' ? '' : 'text-gray-800'">{{ offer.contractor_name }}</div>
                                    <div class="text-xs text-gray-500">
                                        <span v-if="offer.contractor_cui">CUI {{ offer.contractor_cui }}</span>
                                        <span v-if="offer.file_url"> · <a :href="offer.file_url" class="text-sky-700 hover:underline">{{ offer.file_name || 'oferta' }}</a></span>
                                        <span v-if="offer.notes"> · {{ offer.notes }}</span>
                                    </div>
                                </td>
                                <td class="py-2 pr-3 text-right whitespace-nowrap">
                                    {{ money(offer.amount_ron) }}
                                    <div v-if="offer.currency === 'EUR'" class="text-xs text-gray-500">{{ eur(offer.amount) }} × {{ offer.exchange_rate }}</div>
                                    <div v-if="group.offers.length > 1 && index === 0 && offer.status !== 'rejected'" class="text-xs text-emerald-700">cea mai mica</div>
                                    <div v-else-if="group.offers.length > 1 && index > 0" class="text-xs text-gray-500">+{{ pct(offer.amount_ron, group.offers[0].amount_ron) }}%</div>
                                </td>
                                <td class="py-2 pr-3 text-right whitespace-nowrap">{{ eur(offer.amount_eur) }}</td>
                                <td class="py-2 pr-3 text-right whitespace-nowrap">{{ eur(offer.per_sqm_eur, 2) }}</td>
                                <td class="py-2 pr-3 whitespace-nowrap text-xs">
                                    {{ offer.offer_date || '-' }}
                                    <div v-if="offer.valid_until" :class="isPast(offer.valid_until) && offer.status === 'received' ? 'text-red-600' : 'text-gray-500'">pana la {{ offer.valid_until }}</div>
                                </td>
                                <td class="py-2 pr-3"><span class="rounded-full px-2 py-0.5 text-xs whitespace-nowrap" :class="statusClass(offer.status)">{{ statuses[offer.status] }}</span></td>
                                <td class="py-2 pr-3 text-right whitespace-nowrap text-xs">
                                    <template v-if="canEdit">
                                        <button v-if="offer.status !== 'accepted'" type="button" class="mr-2 rounded-lg bg-emerald-600 px-2 py-1 font-medium text-white hover:bg-emerald-700" @click="accept(offer)">Accepta</button>
                                        <button v-if="offer.status === 'accepted'" type="button" class="mr-2 text-amber-700 hover:underline" @click="post('contractor-offers.withdraw', offer, 'Oferta nu mai e contract si bugetul etapei se scoate. Continui?')">Nu mai e contract</button>
                                        <button v-if="offer.status === 'received'" type="button" class="mr-2 text-gray-600 hover:underline" @click="post('contractor-offers.reject', offer)">Respinge</button>
                                        <button v-if="offer.status === 'rejected'" type="button" class="mr-2 text-gray-600 hover:underline" @click="post('contractor-offers.reject', offer)">Repune</button>
                                        <button type="button" class="mr-2 text-sky-700 hover:underline" @click="edit(offer)">Modifica</button>
                                        <button type="button" class="text-red-600 hover:underline" @click="remove(offer)">Sterge</button>
                                    </template>
                                </td>
                            </tr>

                            <!-- Contract -->
                            <tr v-if="offer.status === 'accepted'" class="border-b bg-emerald-50/40">
                                <td colspan="7" class="p-3">
                                    <div class="grid gap-4 lg:grid-cols-3 text-sm">
                                        <div>
                                            <div class="text-xs uppercase tracking-wider text-gray-500 mb-1">Contract<span v-if="offer.contract_no"> nr. {{ offer.contract_no }}</span><span v-if="offer.accepted_on"> din {{ offer.accepted_on }}</span></div>
                                            <div class="text-gray-800">Valoare: <strong>{{ money(offer.contract_value) }}</strong></div>
                                            <div class="text-xs text-gray-500">buget pe etapa „{{ offer.phase_name }}”{{ scope.type === 'group' ? ', impartit pe hale' : '' }}</div>
                                            <ul v-if="offer.amendments.length" class="mt-2 space-y-1 text-xs">
                                                <li v-for="amendment in offer.amendments" :key="amendment.id" class="flex items-center gap-2">
                                                    <span>{{ amendment.signed_on || '' }} {{ amendment.description }}: <strong>{{ amendment.amount > 0 ? '+' : '' }}{{ money(amendment.amount_ron) }}</strong></span>
                                                    <button v-if="canEdit" type="button" class="text-red-600 hover:underline" @click="removeAmendment(amendment)">sterge</button>
                                                </li>
                                            </ul>
                                            <form v-if="canEdit" class="mt-2 flex flex-wrap items-end gap-1 text-xs" @submit.prevent="addAmendment(offer)">
                                                <input v-model="amendmentFor(offer.id).description" type="text" placeholder="Act aditional nr. 1 - lucrari suplimentare" class="w-48 rounded border border-gray-300 px-2 py-1" />
                                                <input v-model="amendmentFor(offer.id).amount" type="number" step="0.01" :placeholder="`suma (${offer.currency}), minus pt. reducere`" class="w-36 rounded border border-gray-300 px-2 py-1" />
                                                <input v-model="amendmentFor(offer.id).signed_on" type="date" class="rounded border border-gray-300 px-2 py-1" />
                                                <button type="submit" class="rounded border border-gray-300 px-2 py-1 hover:bg-white">+ act aditional</button>
                                            </form>
                                        </div>
                                        <div>
                                            <div class="text-xs uppercase tracking-wider text-gray-500 mb-1">Facturat</div>
                                            <div :class="offer.over ? 'text-red-700' : 'text-gray-800'">
                                                <strong>{{ money(offer.invoiced) }}</strong> din {{ money(offer.contract_value) }}<span v-if="offer.invoiced_pct !== null"> ({{ offer.invoiced_pct }}%)</span>
                                            </div>
                                            <div class="mt-1 h-1.5 rounded bg-gray-100"><div class="h-1.5 rounded" :class="offer.over ? 'bg-red-500' : 'bg-emerald-500'" :style="{ width: `${Math.min(100, offer.invoiced_pct || 0)}%` }"></div></div>
                                            <div class="mt-1 text-xs" :class="offer.over ? 'font-medium text-red-700' : 'text-gray-600'">
                                                {{ offer.over ? `Facturile depasesc contractul cu ${money(-offer.remaining)}!` : `Ramas de facturat: ${money(offer.remaining)}` }}
                                            </div>
                                        </div>
                                        <div class="text-xs">
                                            <div class="uppercase tracking-wider text-gray-500 mb-1">Facturile constructorului</div>
                                            <p v-if="!offer.linked.length && !offer.unlinked.length" class="text-gray-500">
                                                Nicio factura inca.<span v-if="offer.contractor_cui"> Cele cu CUI {{ offer.contractor_cui }} se leaga singure.</span><span v-else> Completeaza CUI-ul ca sa se lege singure.</span>
                                            </p>
                                            <ul class="space-y-1">
                                                <li v-for="source in offer.linked" :key="source.value" class="flex items-center justify-between gap-2">
                                                    <span>{{ source.date }} · {{ source.label }}</span>
                                                    <span class="whitespace-nowrap">{{ money(source.amount) }}
                                                        <button v-if="canEdit" type="button" class="ml-1 text-gray-500 hover:underline" @click="link(offer, source, true)">dezleaga</button></span>
                                                </li>
                                            </ul>
                                            <div v-if="offer.unlinked.length" class="mt-2 rounded border border-amber-200 bg-amber-50 p-2">
                                                <div class="mb-1 text-amber-800">Facturi ale acestui constructor, nelegate (are mai multe contracte pe aceleasi hale):</div>
                                                <div v-for="source in offer.unlinked" :key="source.value" class="flex items-center justify-between gap-2">
                                                    <span>{{ source.date }} · {{ source.label }} · {{ money(source.amount) }}</span>
                                                    <button v-if="canEdit" type="button" class="text-sky-700 hover:underline" @click="link(offer, source, false)">leaga</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </section>
    </AppLayout>
</template>

<script setup>
import { reactive, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

const props = defineProps({
    scope: { type: Object, required: true },
    works: { type: Array, default: () => [] },
    area: { type: Number, default: null },
    benchmark: { type: Object, default: () => ({}) },
    latestRate: { type: Object, default: null },
    keys: { type: Array, default: () => [] },
    categories: { type: Object, default: () => ({}) },
    statuses: { type: Object, default: () => ({}) },
    backUrl: { type: String, required: true },
    canEdit: { type: Boolean, default: false },
});

const owner = () => (props.scope.type === 'group' ? { project_group_id: props.scope.id } : { project_id: props.scope.id });

const blank = () => ({
    work: '', contractor_name: '', contractor_cui: '', currency: 'RON', amount: '', offer_date: new Date().toISOString().slice(0, 10),
    valid_until: '', phase_name: '', category: 'subcontractors', allocation_key_id: props.keys.length === 1 ? props.keys[0].id : '',
    contract_no: '', notes: '', file: null,
});

const form = useForm(blank());
const showForm = ref(false);
const editingId = ref(null);
const benchmarkForm = useForm({ benchmark_eur_sqm: props.benchmark.eur_sqm ?? '' });

const amendmentForms = reactive({});
function amendmentFor(id) {
    if (!amendmentForms[id]) amendmentForms[id] = { description: '', amount: '', signed_on: '' };
    return amendmentForms[id];
}

function openNew() {
    editingId.value = null;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
    showForm.value = true;
}

function edit(offer) {
    editingId.value = offer.id;
    const values = {
        work: offer.work, contractor_name: offer.contractor_name, contractor_cui: offer.contractor_cui || '', currency: offer.currency,
        amount: offer.amount, offer_date: offer.offer_date || '', valid_until: offer.valid_until || '',
        phase_name: offer.phase_name === offer.work ? '' : offer.phase_name, category: offer.category,
        allocation_key_id: offer.allocation_key_id || '', contract_no: offer.contract_no || '', notes: offer.notes || '', file: null,
    };
    form.defaults(values);
    form.reset();
    form.clearErrors();
    showForm.value = true;
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function closeForm() {
    showForm.value = false;
    editingId.value = null;
}

function clean(data) {
    const out = {};
    Object.entries(data).forEach(([key, value]) => {
        if (key === 'file' && !value) return;
        out[key] = value === '' ? null : value;
    });
    return out;
}

function submit() {
    const options = { preserveScroll: true, forceFormData: true, onSuccess: () => closeForm() };
    if (editingId.value) {
        form.transform((data) => clean(data)).post(route('contractor-offers.update', editingId.value), options);
    } else {
        form.transform((data) => ({ ...clean(data), ...owner() })).post(route('contractor-offers.store'), options);
    }
}

function accept(offer) {
    if (props.scope.type === 'group' && !offer.allocation_key_id) {
        edit(offer);
        form.setError('allocation_key_id', 'Alege cum se imparte contractul pe hale, salveaza, apoi accepta.');
        return;
    }
    if (!window.confirm(`Accepti oferta ${offer.contractor_name} (${money(offer.amount_ron)}) ca si contract? Celelalte oferte pentru „${offer.work}” se marcheaza respinse, iar valoarea intra in bugetul etapei „${offer.phase_name}”.`)) return;
    router.post(route('contractor-offers.accept', offer.id), {}, { preserveScroll: true });
}

function post(name, offer, question = null) {
    if (question && !window.confirm(question)) return;
    router.post(route(name, offer.id), {}, { preserveScroll: true });
}

function remove(offer) {
    if (!window.confirm(`Stergi oferta ${offer.contractor_name}?${offer.status === 'accepted' ? ' Este contract: bugetul etapei se scoate.' : ''}`)) return;
    router.delete(route('contractor-offers.destroy', offer.id), { preserveScroll: true });
}

function addAmendment(offer) {
    const data = amendmentFor(offer.id);
    router.post(route('contractor-offers.amendments.store', offer.id), clean(data), {
        preserveScroll: true,
        onSuccess: () => { amendmentForms[offer.id] = { description: '', amount: '', signed_on: '' }; },
    });
}

function removeAmendment(amendment) {
    if (!window.confirm(`Stergi „${amendment.description}”?`)) return;
    router.delete(route('contractor-offers.amendments.destroy', amendment.id), { preserveScroll: true });
}

function link(offer, source, unlink) {
    router.post(route('contractor-offers.link', offer.id), { source: source.value, unlink }, { preserveScroll: true });
}

function saveBenchmark() {
    const name = props.scope.type === 'group' ? 'contractor-offers.benchmark.group' : 'contractor-offers.benchmark.project';
    benchmarkForm.transform((data) => ({ benchmark_eur_sqm: data.benchmark_eur_sqm === '' ? null : data.benchmark_eur_sqm }))
        .patch(route(name, props.scope.id), { preserveScroll: true });
}

function statusClass(status) {
    return { received: 'bg-sky-50 text-sky-800', accepted: 'bg-emerald-100 text-emerald-800', rejected: 'bg-gray-100 text-gray-500' }[status] || '';
}

function isPast(date) {
    return new Date(date) < new Date(new Date().toDateString());
}

function pct(value, base) {
    return base ? Math.round(100 * (value - base) / base) : 0;
}

function money(value) {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'RON', maximumFractionDigits: 0 }).format(value);
}

function eur(value, decimals = 0) {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('ro-RO', { style: 'currency', currency: 'EUR', minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(value);
}

function number(value) {
    return new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 2 }).format(value || 0);
}
</script>
