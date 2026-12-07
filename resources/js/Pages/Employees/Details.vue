<script setup>
/**
 * One of the "view all" pages behind the Employee Information links (Employment Info, Family Information,
 * Education, Experience, Skills): a table across every employee. A row opens that employee's file on the same tab.
 *
 * With `employee` set (the "View all ..." links at the foot of a tab of an employee's file) it shows that ONE
 * employee's own rows instead, in full: no search, no filters, no Employee column, and the rows do not link
 * anywhere (they are already on that employee's file). Employment has one row, so it is a card of labelled
 * values rather than a one-row table.
 */
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import Pagination from '@/Components/MasterData/Pagination.vue';
import DetailCell from '@/Components/Employees/DetailCell.vue';
import { ArrowLeft, Lock, Search, Users, X } from 'lucide-vue-next';

const props = defineProps({
    section: { type: String, required: true },
    title: { type: String, required: true },
    description: { type: String, default: '' },
    columns: { type: Array, required: true },
    rows: { type: Array, default: () => [] },
    pagination: { type: Object, required: true },
    query: { type: Object, required: true },
    filters: { type: Array, default: () => [] },
    searchHint: { type: String, default: 'Search...' },
    identificationHidden: { type: Boolean, default: false },
    // Set when the page shows one employee's own rows: { id, code, name, department }.
    employee: { type: Object, default: null },
});

const number = (n) => Number(n ?? 0).toLocaleString();

// One employee's page has no Employee column: it is the same person on every row.
const shownColumns = computed(() => (props.employee ? props.columns.filter((column) => column.type !== 'employee') : props.columns));

const search = ref(props.query.search ?? '');
const chosen = reactive(Object.fromEntries(props.filters.map((f) => [f.key, props.query[f.key] ?? ''])));
const loading = ref(false);

const reload = (extra = {}) => {
    const params = {
        search: search.value || undefined,
        ...chosen,
        per_page: props.query.per_page !== props.pagination.per_page_options?.[0] ? props.query.per_page : undefined,
        ...extra,
    };

    // Stay on the same employee's rows while paging.
    if (props.employee) params.employee = props.employee.id;

    router.get(route(`employee-details.${props.section}`), Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== '' && v !== null)), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['rows', 'pagination', 'query'],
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

const goToPage = (page) => reload({ page });
const changePerPage = (perPage) => reload({ per_page: perPage, page: undefined });

const filtered = computed(() => !!(search.value || Object.values(chosen).some(Boolean)));
const clearFilters = () => {
    search.value = '';
    for (const key of Object.keys(chosen)) chosen[key] = '';
};

// Skills are a part of the Experience & Skills tab; every other page has a tab of its own name.
const tab = computed(() => (props.section === 'skills' ? 'experience' : props.section));

const fileUrl = (row) => route('employees.show', { employee: row.employee_id, tab: tab.value });
const open = (row) => {
    if (!props.employee) router.visit(fileUrl(row));
};

// The tab of the employee's file that this page is the full version of.
const personalFile = computed(() => (props.employee ? route('employees.show', { employee: props.employee.id, tab: tab.value }) : null));

// A lower-case name for the empty message: "experience", "family information".
const what = computed(() => props.title.toLowerCase());
// "skills" is a plural already: "No skills are recorded", "5 skill records".
const plural = computed(() => what.value.endsWith('s'));
const whatOne = computed(() => (plural.value ? what.value.slice(0, -1) : what.value));
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">
                        {{ title }}<template v-if="employee"> — {{ employee.name }}</template>
                    </h2>
                    <p v-if="employee" class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        {{ employee.code }}<template v-if="employee.department"> · {{ employee.department }}</template>
                    </p>
                    <p v-else class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ description }}</p>
                </div>
                <div v-if="employee" class="flex flex-wrap items-center gap-2">
                    <Link
                        :href="personalFile"
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm transition duration-150 ease-in-out hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <ArrowLeft :size="16" class="mr-1.5" />
                        Back to Personal File
                    </Link>
                    <Link
                        :href="route(`employee-details.${section}`)"
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm transition duration-150 ease-in-out hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <Users :size="16" class="mr-1.5" />
                        All employees
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="space-y-6 px-4 sm:px-6 lg:px-8">
                <div class="overflow-hidden bg-white shadow-sm dark:bg-gray-800 sm:rounded-lg">
                    <div class="p-6 text-gray-900 dark:text-gray-100">
                        <div v-if="!employee" class="mb-6 flex flex-col justify-between gap-2 md:flex-row md:items-center md:gap-4">
                            <div class="relative w-full md:w-1/3">
                                <Search :size="16" class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                                <input
                                    v-model="search"
                                    type="text"
                                    :placeholder="searchHint"
                                    class="w-full rounded-md border border-gray-300 py-2 pl-9 pr-8 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                                    autocomplete="off"
                                />
                                <button v-if="search" type="button" class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600" aria-label="Clear search" @click="search = ''">
                                    <X :size="16" />
                                </button>
                            </div>
                            <div v-if="filters.length" class="flex w-full flex-col gap-2 sm:flex-row md:w-auto">
                                <select
                                    v-for="filter in filters"
                                    :key="filter.key"
                                    v-model="chosen[filter.key]"
                                    :aria-label="`Filter by ${filter.label}`"
                                    class="w-full rounded-md border border-gray-300 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 md:w-52"
                                >
                                    <option value="">{{ filter.all }}</option>
                                    <option v-for="option in filter.options" :key="option.value" :value="option.value">{{ option.label }}</option>
                                </select>
                            </div>
                        </div>

                        <p v-if="identificationHidden" class="mb-4 flex items-center gap-2 rounded-md bg-gray-50 px-3 py-2 text-xs text-gray-600 dark:bg-gray-700/40 dark:text-gray-300">
                            <Lock :size="14" class="shrink-0 text-gray-400" /> NID numbers are restricted for your role. An administrator can allow them in Role Management.
                        </p>

                        <div v-if="!rows.length" class="flex flex-col items-center py-14 text-center">
                            <Users :size="40" class="text-gray-300 dark:text-gray-600" />
                            <template v-if="employee">
                                <p class="mt-3 font-medium text-gray-700 dark:text-gray-200">No {{ what }} {{ plural ? 'are' : 'is' }} recorded for {{ employee.name }}.</p>
                                <Link :href="personalFile" class="mt-2 text-sm text-indigo-600 hover:underline dark:text-indigo-400">Back to the personal file</Link>
                            </template>
                            <template v-else-if="filtered">
                                <p class="mt-3 font-medium text-gray-700 dark:text-gray-200">Nothing matches that.</p>
                                <button type="button" class="mt-2 text-sm text-indigo-600 hover:underline dark:text-indigo-400" @click="clearFilters">Clear the search and filters</button>
                            </template>
                            <template v-else>
                                <p class="mt-3 font-medium text-gray-700 dark:text-gray-200">Nothing is recorded yet.</p>
                                <p class="mt-1 max-w-md text-sm text-gray-500 dark:text-gray-400">
                                    This fills in as employees are imported from Excel (Employees &rsaquo; Import Excel).
                                </p>
                            </template>
                        </div>

                        <dl v-else-if="employee && section === 'employment'" class="grid gap-x-8 gap-y-3 sm:grid-cols-2">
                            <div v-for="column in shownColumns" :key="column.key" class="grid grid-cols-[9rem_1fr] gap-2">
                                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ column.label }}</dt>
                                <dd class="break-words text-sm font-medium text-gray-900 dark:text-gray-100">
                                    <DetailCell :column="column" :row="rows[0]" :identification-hidden="identificationHidden" />
                                </dd>
                            </div>
                        </dl>

                        <div v-else class="overflow-x-auto" :class="{ 'opacity-60': loading }">
                            <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                                <thead>
                                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        <th v-for="column in shownColumns" :key="column.key" class="px-3 py-3">{{ column.label }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    <tr
                                        v-for="row in rows"
                                        :key="row.id"
                                        :class="employee ? '' : 'cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/40'"
                                        :tabindex="employee ? undefined : 0"
                                        @click="open(row)"
                                        @keydown.enter="open(row)"
                                    >
                                        <td v-for="column in shownColumns" :key="column.key" :class="['px-3 py-3', column.type === 'nowrap' ? 'whitespace-nowrap' : '']">
                                            <template v-if="column.type === 'employee'">
                                                <Link :href="fileUrl(row)" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400" @click.stop>
                                                    {{ row.employee.name }}
                                                </Link>
                                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ row.employee.code }}<template v-if="row.employee.department"> · {{ row.employee.department }}</template></p>
                                            </template>
                                            <DetailCell v-else :column="column" :row="row" :identification-hidden="identificationHidden" />
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <p v-if="rows.length && !employee" class="mt-3 text-xs text-gray-500 dark:text-gray-400">Click a row to open that employee's file.</p>
                        <p v-else-if="rows.length && section !== 'employment'" class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                            {{ number(pagination.total) }} {{ whatOne }} record{{ pagination.total === 1 ? '' : 's' }} for {{ employee.name }}.
                        </p>
                        <Pagination v-if="!employee || pagination.last_page > 1" class="mt-4" :pagination="pagination" :disabled="loading" @page="goToPage" @per-page="changePerPage" />
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
