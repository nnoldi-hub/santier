<template>
    <AppLayout title="Pe santier azi">
        <div class="max-w-xl">
            <h2 class="text-xl font-semibold text-gray-800">Pe santier azi</h2>
            <p class="text-sm text-gray-500 mt-1 mb-4">Alege santierul. Pontajul si bonul de consum se fac de pe telefon, din aceeasi pagina.</p>

            <div v-if="!projects.length" class="rounded-xl border border-gray-200 bg-white p-5 text-sm text-gray-500">Nu ai santiere active.</div>

            <div class="space-y-2">
                <Link
                    v-for="project in projects"
                    :key="project.id"
                    :href="route('site-today.show', project.id)"
                    class="flex items-center justify-between rounded-xl border border-gray-200 bg-white px-4 py-4 active:bg-gray-50"
                >
                    <div class="min-w-0">
                        <div class="font-semibold text-gray-900 truncate">{{ project.name }}</div>
                        <div v-if="project.address" class="text-sm text-gray-500 truncate">{{ project.address }}</div>
                    </div>
                    <span class="text-2xl text-gray-300">&rsaquo;</span>
                </Link>
            </div>
        </div>
    </AppLayout>
</template>

<script setup>
import { Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    projects: { type: Array, default: () => [] },
});
</script>
