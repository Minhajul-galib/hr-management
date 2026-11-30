<script setup>
/**
 * One of the "view all" pages behind the Employee Information links (Employment Info, Family Information,
 * Education, Experience): a table across every employee. A row opens that employee's file on the same tab.
 */
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import Pagination from '@/Components/MasterData/Pagination.vue';
import { Lock, Search, Users, X } from 'lucide-vue-next';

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
});

const number = (n) => Number(n ?? 0).toLocaleString();
const label = (value) => (value ? value.charAt(0).toUpperCase() + value.slice(1) : '—');
const dash = (value) => (value === null || value === undefined || value === '' ? '—' : value);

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

const badgeClass = {
    active: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
    inactive: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
    resigned: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    terminated: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
    retired: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
    permanent: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
    probation: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    contract: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
};
const plainBadge = 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300';

const fileUrl = (row) => route('employees.show', { employee: row.employee_id, tab: props.section });
const open = (row) => router.visit(fileUrl(row));
</script>

<template>
    <Head :title="title" />

    <AuthenticatedLayout>
        <template #header>
            <div class="min-w-0">
                <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">{{ title }}</h2>
                <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">{{ description }}</p>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl space-y-6 sm:px-4 lg:px-4 xl:max-w-[1440px] 2xl:max-w-[1600px]">
                <div class="overflow-hidden bg-white shadow-sm dark:bg-gray-800 sm:rounded-lg">
                    <div class="p-6 text-gray-900 dark:text-gray-100">
                        <div class="mb-6 flex flex-col justify-between gap-2 md:flex-row md:items-center md:gap-4">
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
                            <template v-if="filtered">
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

                        <div v-else class="overflow-x-auto" :class="{ 'opacity-60': loading }">
                            <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                                <thead>
                                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        <th v-for="column in columns" :key="column.key" class="px-3 py-3">{{ column.label }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    <tr
                                        v-for="row in rows"
                                        :key="row.id"
                                        class="cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/40"
                                        tabindex="0"
                                        @click="open(row)"
                                        @keydown.enter="open(row)"
                                    >
                                        <td v-for="column in columns" :key="column.key" :class="['px-3 py-3', column.type === 'nowrap' ? 'whitespace-nowrap' : '']">
                                            <template v-if="column.type === 'employee'">
                                                <Link :href="fileUrl(row)" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400" @click.stop>
                                                    {{ row.employee.name }}
                                                </Link>
                                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ row.employee.code }}<template v-if="row.employee.department"> · {{ row.employee.department }}</template></p>
                                            </template>
                                            <span v-else-if="column.type === 'badge'">
                                                <span v-if="row[column.key]" :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', badgeClass[row[column.key]] ?? plainBadge]">{{ label(row[column.key]) }}</span>
                                                <template v-else>—</template>
                                            </span>
                                            <span v-else-if="column.type === 'nominee'">
                                                <span v-if="row[column.key]" class="rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300">{{ row[column.key] }}</span>
                                                <template v-else>—</template>
                                            </span>
                                            <span v-else-if="column.type === 'restricted'">
                                                <span v-if="identificationHidden" class="inline-flex items-center gap-1 text-gray-400"><Lock :size="12" /> Restricted</span>
                                                <template v-else>{{ dash(row[column.key]) }}</template>
                                            </span>
                                            <span v-else-if="column.type === 'strong'" class="font-medium">{{ dash(row[column.key]) }}</span>
                                            <template v-else>{{ dash(row[column.key]) }}</template>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <p v-if="rows.length" class="mt-3 text-xs text-gray-500 dark:text-gray-400">Click a row to open that employee's file.</p>
                        <Pagination class="mt-4" :pagination="pagination" :disabled="loading" @page="goToPage" @per-page="changePerPage" />
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
