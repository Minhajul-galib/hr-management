<script setup>
// ACR (Performance Appraisal): the ACRs the person reaches, with where each stands, and the way to start one.
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import Pagination from '@/Components/MasterData/Pagination.vue';
import { BadgeCheck, CheckCircle2, FileText, Hourglass, Plus, Search, Users, X } from 'lucide-vue-next';
import { formatPoints, statusClass, statusLabel } from '@/composables/acrScore';

const props = defineProps({
    rows: { type: Array, default: () => [] },
    pagination: { type: Object, required: true },
    filters: { type: Object, required: true },
    options: { type: Object, required: true },
    stats: { type: Object, required: true },
    // The departments the person is an authorized person of; null for HR / full access (everyone).
    scope: { type: Array, default: null },
    can: { type: Object, required: true },
});

const search = ref(props.filters.search ?? '');
const chosen = reactive({
    status: props.filters.status ?? '',
    department_id: props.filters.department_id ?? '',
    year: props.filters.year ?? '',
    template_id: props.filters.template_id ?? '',
});
const loading = ref(false);

const reload = (extra = {}) => {
    const params = {
        search: search.value || undefined,
        ...chosen,
        per_page: props.filters.per_page !== props.pagination.per_page_options[0] ? props.filters.per_page : undefined,
        ...extra,
    };
    router.get(route('acr.index'), Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== '' && v !== null)), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['rows', 'pagination', 'filters'],
        onStart: () => (loading.value = true),
        onFinish: () => (loading.value = false),
    });
};

let timer = null;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(() => reload({ page: undefined }), 300);
});
watch(chosen, () => reload({ page: undefined }), { deep: true });

const filtered = computed(() => !!(search.value || Object.values(chosen).some(Boolean)));
const clearFilters = () => {
    search.value = '';
    for (const key of Object.keys(chosen)) chosen[key] = '';
};

const select = 'rounded-md border border-gray-300 py-2 pl-3 pr-8 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100';

const cards = computed(() => [
    { label: 'Drafts', value: props.stats.draft, icon: FileText, tone: 'text-gray-600 bg-gray-100 dark:bg-gray-700 dark:text-gray-300' },
    { label: 'Awaiting approval', value: props.stats.submitted, icon: Hourglass, tone: 'text-amber-600 bg-amber-50 dark:bg-amber-900/40 dark:text-amber-300' },
    { label: 'Approved', value: props.stats.approved, icon: CheckCircle2, tone: 'text-green-600 bg-green-50 dark:bg-green-900/40 dark:text-green-300' },
    { label: `${props.stats.year} covered`, value: `${props.stats.appraised} / ${props.stats.employees}`, icon: Users, tone: 'text-indigo-600 bg-indigo-50 dark:bg-indigo-900/40 dark:text-indigo-300' },
]);
</script>

<template>
    <Head title="ACR — Performance Appraisal" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">ACR — Performance Appraisal</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        The yearly appraisal of every employee, written by the department head or HR and decided by the board.
                        <template v-if="scope">Your departments: {{ scope.length ? scope.join(', ') : 'none yet. Ask HR to authorize you.' }}</template>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2 self-start sm:self-auto">
                    <Link v-if="can.manage" :href="route('acr.authorities.index')" class="inline-flex items-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                        <BadgeCheck :size="16" /> Authorized persons
                    </Link>
                    <Link v-if="can.appraise" :href="route('acr.create')" class="inline-flex items-center gap-2 rounded-md bg-indigo-600 px-4 py-2 text-xs font-semibold uppercase tracking-widest text-white hover:bg-indigo-500">
                        <Plus :size="16" /> New ACR
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="space-y-6 px-4 sm:px-6 lg:px-8">
                <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                    <div v-for="card in cards" :key="card.label" class="flex items-center gap-4 rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800">
                        <div :class="['rounded-lg p-3', card.tone]"><component :is="card.icon" :size="22" /></div>
                        <div>
                            <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ card.label }}</p>
                            <p class="text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ card.value }}</p>
                        </div>
                    </div>
                </div>

                <div class="overflow-hidden rounded-lg bg-white shadow-sm dark:bg-gray-800">
                    <div class="space-y-4 p-6 text-gray-900 dark:text-gray-100">
                        <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
                            <div class="relative w-full lg:w-1/3">
                                <Search :size="16" class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                                <input v-model="search" type="text" placeholder="Search by employee code, ID or name..." class="w-full rounded-md border border-gray-300 py-2 pl-9 pr-8 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" autocomplete="off" />
                                <button v-if="search" type="button" class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600" aria-label="Clear search" @click="search = ''"><X :size="16" /></button>
                            </div>
                            <select v-model="chosen.year" :class="select" aria-label="Year"><option value="">All years</option><option v-for="o in options.years" :key="o.value" :value="o.value">{{ o.label }}</option></select>
                            <select v-model="chosen.status" :class="select" aria-label="Status"><option value="">All statuses</option><option v-for="o in options.statuses" :key="o.value" :value="o.value">{{ o.label }}</option></select>
                            <select v-model="chosen.department_id" :class="select" aria-label="Department"><option value="">All departments</option><option v-for="o in options.departments" :key="o.value" :value="o.value">{{ o.label }}</option></select>
                            <select v-model="chosen.template_id" :class="select" aria-label="Form"><option value="">All forms</option><option v-for="o in options.templates" :key="o.value" :value="o.value">{{ o.label }}</option></select>
                            <button v-if="filtered" type="button" class="text-sm font-medium text-indigo-600 hover:underline dark:text-indigo-400" @click="clearFilters">Clear</button>
                        </div>

                        <div v-if="!rows.length" class="flex flex-col items-center py-14 text-center">
                            <BadgeCheck :size="40" class="text-gray-300 dark:text-gray-600" />
                            <p class="mt-3 font-medium text-gray-700 dark:text-gray-200">{{ filtered ? 'No ACR matches.' : 'No ACR yet.' }}</p>
                            <p v-if="!filtered && can.appraise" class="mt-1 text-sm text-gray-500 dark:text-gray-400">Use "New ACR" to start the first one.</p>
                        </div>

                        <div v-else :class="['overflow-x-auto transition-opacity', loading ? 'opacity-60' : '']">
                            <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                                <thead>
                                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        <th class="px-3 py-3">Employee</th>
                                        <th class="px-3 py-3">Department</th>
                                        <th class="px-3 py-3">Period</th>
                                        <th class="px-3 py-3">Form</th>
                                        <th class="px-3 py-3 text-right">Points</th>
                                        <th class="px-3 py-3">Final grade</th>
                                        <th class="px-3 py-3">Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    <tr v-for="row in rows" :key="row.id" class="cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/40" tabindex="0" @click="router.visit(route('acr.show', row.id))" @keydown.enter="router.visit(route('acr.show', row.id))">
                                        <td class="px-3 py-3">
                                            <Link :href="route('acr.show', row.id)" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400" @click.stop>{{ row.employee.name }}</Link>
                                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ row.employee.code }}<template v-if="row.employee.trashed"> · in the Trash</template></p>
                                        </td>
                                        <td class="px-3 py-3">{{ row.department ?? '—' }}</td>
                                        <td class="whitespace-nowrap px-3 py-3">{{ row.period }}</td>
                                        <td class="px-3 py-3">{{ row.template ?? '—' }}</td>
                                        <td class="whitespace-nowrap px-3 py-3 text-right font-medium">{{ formatPoints(row.total) }}</td>
                                        <td class="px-3 py-3">{{ row.final_grade ?? '—' }}</td>
                                        <td class="whitespace-nowrap px-3 py-3"><span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', statusClass[row.status]]">{{ statusLabel[row.status] ?? row.status }}</span></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <Pagination :pagination="pagination" :disabled="loading" @page="(page) => reload({ page })" @per-page="(perPage) => reload({ per_page: perPage, page: undefined })" />
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
