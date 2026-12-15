<template>
    <AppLayout title="Santiere cu mai multe centre de cost">
        <div class="max-w-4xl">
            <h2 class="text-xl font-semibold text-gray-800">Santiere cu mai multe centre de cost</h2>
            <p class="text-sm text-gray-500 mt-1 mb-5">
                Un santier mare, de exemplu un parc cu 11 hale, unde fiecare hala e un centru de cost (un proiect),
                iar costurile comune (proiectare, autorizatii) se impart dupa o cheie.
            </p>

            <div v-if="groups.length" class="space-y-2 mb-6">
                <Link v-for="group in groups" :key="group.id" :href="route('project-groups.show', group.id)" class="flex items-center justify-between rounded-xl border border-gray-200 bg-white px-4 py-3 hover:bg-gray-50">
                    <span class="font-medium text-gray-900">{{ group.name }}</span>
                    <span class="text-sm text-gray-500">{{ group.projects_count }} centre de cost</span>
                </Link>
            </div>

            <section v-if="canManage" class="rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <h3 class="font-semibold text-gray-900">Santier nou</h3>
                <form class="mt-3 space-y-3" @submit.prevent="form.post(route('project-groups.store'))">
                    <input v-model="form.name" type="text" placeholder="Numele santierului, ex. Parc logistic Ploiesti" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm" />
                    <div>
                        <textarea v-model="form.hall_names" rows="5" :placeholder="'Centrele de cost, unul pe linie (optional), ex.:\nHala 1\nHala 2\n...'" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></textarea>
                        <button type="button" class="mt-1 text-xs text-sky-700 hover:underline" @click="fillHalls">Completeaza „Hala 1” ... „Hala 11”</button>
                    </div>
                    <p v-if="form.errors.name" class="text-sm text-red-600">{{ form.errors.name }}</p>
                    <button type="submit" :disabled="form.processing || !form.name" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">Creeaza santierul</button>
                </form>
            </section>
        </div>
    </AppLayout>
</template>

<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    groups: { type: Array, default: () => [] },
    canManage: { type: Boolean, default: false },
});

const form = useForm({ name: '', hall_names: '' });

function fillHalls() {
    form.hall_names = Array.from({ length: 11 }, (_, index) => 'Hala ' + (index + 1)).join('\n');
}
</script>
