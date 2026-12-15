<template>
    <AppLayout title="Facturi din SPV">
        <div class="flex items-center gap-3 mb-6">
            <Link :href="route('material-invoices.index')" class="text-sm text-gray-500 hover:text-gray-700">&larr; Facturi materiale</Link>
            <h2 class="text-xl font-semibold text-gray-800">Facturi din SPV</h2>
            <Link :href="route('start.index')" class="text-sm text-sky-700 hover:underline">Pune mai multe facturi pe santiere deodata</Link>
        </div>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 mb-4">
            <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-4">
                <div class="text-sm">
                    <h3 class="font-semibold text-gray-900">Conexiune ANAF</h3>

                    <p v-if="!configured" class="text-gray-500 mt-1">
                        Integrarea ANAF nu este configurata pe server. Administratorul aplicatiei trebuie sa completeze
                        ANAF_CLIENT_ID si ANAF_CLIENT_SECRET.
                    </p>

                    <template v-else-if="connection">
                        <p class="text-gray-600 mt-1">
                            Conectat<span v-if="connection.connected_by"> de {{ connection.connected_by }}</span>
                            la {{ connection.connected_at }}.
                            <span v-if="connection.expires_at">Autorizarea se reinnoieste automat (urmatoarea pana la {{ connection.expires_at }}).</span>
                        </p>
                        <p class="text-gray-500 mt-1">
                            Ultima verificare: {{ connection.last_synced_at || 'inca nu' }}. Facturile noi se descarca automat in fiecare ora.
                        </p>
                    </template>

                    <p v-else class="text-gray-500 mt-1 max-w-2xl">
                        Conecteaza contul ANAF o singura data, cu certificatul digital calificat (tokenul USB) al unei persoane
                        care are drepturi in SPV pentru firma. Dupa aceea, facturile primite de la furnizori apar aici automat,
                        fara sa mai descarci XML-uri.
                    </p>

                    <p class="text-gray-500 mt-2">
                        Firme verificate:
                        <template v-if="companies.length">
                            <span v-for="(company, index) in companies" :key="company.cui">{{ index ? ', ' : '' }}{{ company.name }} ({{ company.cui }})</span>
                        </template>
                        <span v-else class="text-amber-700">niciuna. Adauga firma in Cont &gt; Firme si CUI.</span>
                    </p>
                </div>

                <div class="flex flex-wrap gap-2 shrink-0">
                    <button
                        v-if="connection"
                        type="button"
                        :disabled="syncing"
                        class="rounded-lg bg-orange-500 px-4 py-2 text-white text-sm font-medium hover:bg-orange-600 disabled:opacity-50"
                        @click="syncNow"
                    >
                        {{ syncing ? 'Se verifica SPV...' : 'Sincronizeaza acum' }}
                    </button>
                    <a
                        v-if="configured && canManage"
                        :href="route('anaf.connect')"
                        class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                    >
                        {{ connection ? 'Reconecteaza' : 'Conecteaza ANAF' }}
                    </a>
                    <button
                        v-if="connection && canManage"
                        type="button"
                        class="rounded-lg px-3 py-2 text-sm text-red-600 hover:underline"
                        @click="disconnect"
                    >
                        Deconecteaza
                    </button>
                </div>
            </div>

            <div v-if="connection?.last_error" class="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 whitespace-pre-line">
                {{ connection.last_error }}
            </div>
        </section>

        <div class="flex flex-wrap gap-2 mb-3">
            <Link
                v-for="tab in tabs"
                :key="tab.key"
                :href="route('material-invoices.inbox', { filtru: tab.key })"
                preserve-scroll
                class="rounded-full px-3 py-1.5 text-sm border"
                :class="filter === tab.key ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-gray-600 border-gray-200 hover:bg-gray-50'"
            >
                {{ tab.label }} <span class="opacity-70">{{ counts[tab.key] ?? 0 }}</span>
            </Link>
        </div>

        <section class="rounded-2xl border border-gray-200 bg-white overflow-hidden">
            <div v-if="messages.data.length === 0" class="px-5 py-8 text-sm text-gray-500 text-center">
                <template v-if="filter === 'de-importat'">Nicio factura de importat.</template>
                <template v-else>Nicio factura in aceasta lista.</template>
            </div>

            <div v-else class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50">
                        <tr class="text-left text-xs text-gray-600 uppercase tracking-wide">
                            <th class="px-4 py-3">Primita in SPV</th>
                            <th class="px-4 py-3">Furnizor</th>
                            <th class="px-4 py-3">Factura</th>
                            <th class="px-4 py-3 text-right">Total</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="message in messages.data" :key="message.id" class="border-t border-gray-100 align-top">
                            <td class="px-4 py-3 text-gray-600 whitespace-nowrap">
                                {{ message.received_at || '-' }}
                                <div class="text-xs text-gray-400">pentru CUI {{ message.cui }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="font-medium text-gray-800">{{ message.supplier_name || 'Necunoscut inca' }}</div>
                                <div v-if="message.supplier_cui" class="text-xs text-gray-400">CUI {{ message.supplier_cui }}</div>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <div class="text-gray-800">
                                    {{ message.invoice_no || '-' }}
                                    <span v-if="message.is_credit_note" class="ml-1 rounded bg-purple-50 px-1.5 py-0.5 text-xs text-purple-700">storno</span>
                                </div>
                                <div v-if="message.issue_date" class="text-xs text-gray-400">din {{ message.issue_date }}</div>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap font-medium text-gray-800">
                                <template v-if="message.total !== null">{{ money(message.total) }} {{ message.currency || 'RON' }}</template>
                                <template v-else>-</template>
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="statusClass(message.status)">{{ message.status_label }}</span>
                                <div v-if="message.status === 'error' && message.error" class="text-xs text-red-600 mt-1 max-w-xs">{{ message.error }}</div>
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap space-x-3">
                                <button v-if="message.status === 'new'" type="button" class="text-sm font-medium text-orange-600 hover:underline" @click="importMessage(message)">Importa</button>
                                <Link v-if="message.status === 'imported' && message.material_invoice_id" :href="route('material-invoices.edit', message.material_invoice_id)" class="text-sm text-slate-700 hover:underline">Vezi factura</Link>
                                <button v-if="message.status === 'new' || message.status === 'pending'" type="button" class="text-xs text-gray-500 hover:underline" @click="post('material-invoices.inbox.ignore', message)">Ignora</button>
                                <button v-if="message.status === 'ignored'" type="button" class="text-xs text-gray-500 hover:underline" @click="post('material-invoices.inbox.restore', message)">Restaureaza</button>
                                <button v-if="message.status === 'error'" type="button" class="text-xs text-gray-500 hover:underline" @click="post('material-invoices.inbox.restore', message)">Reincearca</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="messages.last_page > 1" class="flex flex-wrap gap-1 border-t border-gray-100 px-4 py-3">
                <template v-for="link in messages.links" :key="link.label">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        preserve-scroll
                        class="rounded px-3 py-1 text-sm"
                        :class="link.active ? 'bg-slate-900 text-white' : 'text-gray-600 hover:bg-gray-100'"
                        v-html="link.label"
                    />
                    <span v-else class="rounded px-3 py-1 text-sm text-gray-300" v-html="link.label" />
                </template>
            </div>
        </section>

        <p class="text-xs text-gray-400 mt-3">
            Doar facturile in RON, emise catre firmele contului, pot fi importate. Storno-urile se importa cu valori negative.
            ANAF pastreaza facturile pentru descarcare 60 de zile.
        </p>
    </AppLayout>
</template>

<script setup>
import { ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    filter: { type: String, default: 'de-importat' },
    counts: { type: Object, default: () => ({}) },
    messages: { type: Object, required: true },
    connection: { type: Object, default: null },
    configured: { type: Boolean, default: false },
    canManage: { type: Boolean, default: false },
    companies: { type: Array, default: () => [] },
});

const tabs = [
    { key: 'de-importat', label: 'De importat' },
    { key: 'importate', label: 'Importate' },
    { key: 'ignorate', label: 'Ignorate' },
    { key: 'toate', label: 'Toate' },
];

const syncing = ref(false);

function syncNow() {
    router.post(route('material-invoices.inbox.sync'), {}, {
        preserveScroll: true,
        onStart: () => { syncing.value = true; },
        onFinish: () => { syncing.value = false; },
    });
}

function disconnect() {
    if (!window.confirm('Deconectezi contul ANAF? Facturile noi nu se mai descarca automat.')) return;
    router.delete(route('anaf.disconnect'), { preserveScroll: true });
}

function importMessage(message) {
    router.post(route('material-invoices.inbox.import', message.id));
}

function post(name, message) {
    router.post(route(name, message.id), {}, { preserveScroll: true });
}

function money(value) {
    return Number(value).toLocaleString('ro-RO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function statusClass(status) {
    return {
        new: 'bg-orange-50 text-orange-700',
        pending: 'bg-gray-100 text-gray-600',
        imported: 'bg-green-50 text-green-700',
        ignored: 'bg-gray-100 text-gray-500',
        error: 'bg-red-50 text-red-700',
    }[status] || 'bg-gray-100 text-gray-600';
}
</script>
