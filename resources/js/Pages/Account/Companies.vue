<template>
    <AppLayout title="Firme si CUI">
        <div class="max-w-4xl mx-auto space-y-6">
            <section class="rounded-2xl border border-gray-200 bg-white p-5">
                <h2 class="text-lg font-semibold text-gray-900">Firme si CUI</h2>
                <p class="text-sm text-gray-500 mt-1">
                    Firmele contului tau. La importul e-Factura verificam ca factura este emisa catre una dintre ele,
                    ca un cost sa nu ajunga pe santier din greseala de pe factura altei firme.
                </p>

                <form class="mt-4 grid grid-cols-1 md:grid-cols-3 gap-3" @submit.prevent="addCompany">
                    <div>
                        <input v-model="form.name" type="text" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" placeholder="Denumire (ex: Firma Mea SRL)" />
                        <p v-if="form.errors.name" class="text-xs text-red-600 mt-1">{{ form.errors.name }}</p>
                    </div>
                    <div>
                        <input v-model="form.cui" type="text" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm" placeholder="CUI (ex: RO38486600)" />
                        <p v-if="form.errors.cui" class="text-xs text-red-600 mt-1">{{ form.errors.cui }}</p>
                    </div>
                    <div>
                        <button type="submit" :disabled="form.processing" class="rounded-lg bg-slate-900 px-4 py-2 text-white text-sm font-medium hover:bg-slate-800 disabled:opacity-50">Adauga firma</button>
                    </div>
                </form>
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white overflow-hidden">
                <div v-if="companies.length === 0" class="px-5 py-6 text-sm text-gray-500">
                    Nu ai adaugat inca nicio firma. Pana atunci, importul e-Factura nu poate verifica destinatarul facturii.
                </div>
                <table v-else class="min-w-full text-sm">
                    <thead class="bg-gray-50">
                        <tr class="text-left text-xs text-gray-600 uppercase tracking-wide">
                            <th class="px-4 py-3">Firma</th>
                            <th class="px-4 py-3">CUI</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="company in companies" :key="company.id" class="border-t border-gray-100">
                            <td class="px-4 py-3 font-medium text-gray-800">{{ company.name }}</td>
                            <td class="px-4 py-3 text-gray-700">{{ company.cui }}</td>
                            <td class="px-4 py-3 text-right">
                                <button type="button" class="text-xs text-red-600 hover:underline" @click="removeCompany(company)">Sterge</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>
    </AppLayout>
</template>

<script setup>
import { router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    companies: { type: Array, default: () => [] },
});

const form = useForm({ name: '', cui: '' });

function addCompany() {
    form.post(route('account.companies.store'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function removeCompany(company) {
    if (!window.confirm('Stergi firma ' + company.name + ' (CUI ' + company.cui + ')?')) return;
    router.delete(route('account.companies.destroy', company.id), { preserveScroll: true });
}
</script>
