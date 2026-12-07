<script setup>
// An ACR on plain paper: the form only, without the menus, for printing or saving as PDF from the browser.
import { Head } from '@inertiajs/vue3';
import AcrSheet from '@/Components/Acr/AcrSheet.vue';
import { Printer } from 'lucide-vue-next';

defineProps({
    acr: { type: Object, required: true },
});

const print = () => window.print();
</script>

<template>
    <Head :title="`ACR — ${acr.employee.name} — ${acr.period.from} to ${acr.period.to}`" />

    <div class="min-h-screen bg-gray-100 py-6 print:bg-white print:py-0">
        <div class="mx-auto mb-4 flex max-w-4xl items-center justify-between px-4 print:hidden">
            <p class="text-sm text-gray-600">
                {{ acr.status_label }}<template v-if="acr.status !== 'approved'"> — not approved yet</template>
            </p>
            <button type="button" class="inline-flex items-center gap-2 rounded-md bg-indigo-600 px-4 py-2 text-xs font-semibold uppercase tracking-widest text-white hover:bg-indigo-500" @click="print">
                <Printer :size="16" /> Print
            </button>
        </div>
        <div class="mx-auto max-w-4xl bg-white p-8 text-gray-900 shadow print:max-w-none print:p-0 print:shadow-none">
            <AcrSheet :acr="acr" print />
        </div>
    </div>
</template>

<style>
@media print {
    @page {
        size: A4;
        margin: 12mm;
    }
    html.dark,
    html.dark body {
        background: #fff !important;
        color: #111 !important;
    }
}
</style>
