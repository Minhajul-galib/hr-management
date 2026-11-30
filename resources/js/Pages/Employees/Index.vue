<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import Pagination from '@/Components/MasterData/Pagination.vue';
import EmployeeImportDialog from '@/Components/Employees/EmployeeImportDialog.vue';
import EmployeeImportResult from '@/Components/Employees/EmployeeImportResult.vue';
import { FileSpreadsheet, Search, UserPlus, X, Users } from 'lucide-vue-next';

const props = defineProps({
    employees: { type: Array, default: () => [] },
    pagination: { type: Object, required: true },
    query: { type: Object, required: true },
    stats: { type: Object, required: true },
    departments: { type: Array, default: () => [] },
    statuses: { type: Array, default: () => [] },
    can: { type: Object, required: true },
    importLimits: { type: Object, required: true },
    importSheets: { type: Array, default: () => [] },
    // Flashed once, right after an import.
    importResult: { type: Object, default: null },
});

const number = (n) => Number(n ?? 0).toLocaleString();
const label = (value) => (value ? value.charAt(0).toUpperCase() + value.slice(1) : '—');

const showImport = ref(false);
const lastImport = ref(props.importResult);
watch(() => props.importResult, (result) => (lastImport.value = result));

// Search, department and status are asked of the server (the list can be very long); it answers with one page.
const search = ref(props.query.search ?? '');
const status = ref(props.query.status ?? '');
const departmentId = ref(props.query.department_id ?? '');
const loading = ref(false);

const reload = (extra = {}) => {
    const params = {
        search: search.value || undefined,
        status: status.value || undefined,
        department_id: departmentId.value || undefined,
        per_page: props.query.per_page !== props.pagination.per_page_options?.[0] ? props.query.per_page : undefined,
        ...extra,
    };

    router.get(route('employees.index'), Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined && v !== '' && v !== null)), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['employees', 'pagination', 'query', 'stats'],
        onStart: () => (loading.value = true),
        onFinish: () => (loading.value = false),
    });
};

let timer = null;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(() => reload({ page: undefined }), 300);
});
watch([status, departmentId], () => reload({ page: undefined }));

const goToPage = (page) => reload({ page });
const changePerPage = (perPage) => reload({ per_page: perPage, page: undefined });

const filtered = computed(() => !!(search.value || status.value || departmentId.value));
const clearFilters = () => {
    search.value = '';
    status.value = '';
    departmentId.value = '';
};

const statusClass = {
    active: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
    inactive: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
    resigned: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    terminated: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
    retired: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
};

const open = (employee) => router.visit(route('employees.show', employee.id));
</script>

<template>
    <Head title="Employees" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                <div class="min-w-0">
                    <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-100 leading-tight">Employees</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        Every employee's personal file. Open one to see their details, add one by hand, or import many at once from the old system's Excel.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2 sm:shrink-0 sm:justify-end">
                    <SecondaryButton v-if="can.import" type="button" @click="showImport = true">
                        <FileSpreadsheet :size="16" class="mr-1.5" />
                        Import Excel
                    </SecondaryButton>
                    <Link v-if="can.create" :href="route('employees.create')">
                        <PrimaryButton type="button">
                            <UserPlus :size="16" class="mr-1.5" />
                            Add Employee
                        </PrimaryButton>
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl space-y-6 sm:px-4 lg:px-4 xl:max-w-[1440px] 2xl:max-w-[1600px]">
                <EmployeeImportResult v-if="lastImport" :result="lastImport" @dismiss="lastImport = null" />

                <div class="grid grid-cols-3 gap-4 px-4 sm:px-0">
                    <div class="rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Total employees</p>
                        <p class="mt-1 text-2xl font-semibold text-gray-900 dark:text-gray-100">{{ number(stats.total) }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Active</p>
                        <p class="mt-1 text-2xl font-semibold text-green-600 dark:text-green-400">{{ number(stats.active) }}</p>
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Not active</p>
                        <p class="mt-1 text-2xl font-semibold text-gray-500 dark:text-gray-400">{{ number(stats.total - stats.active) }}</p>
                    </div>
                </div>

                <div class="overflow-hidden bg-white shadow-sm dark:bg-gray-800 sm:rounded-lg">
                    <div class="p-6 text-gray-900 dark:text-gray-100">
                        <div class="mb-6 flex flex-col justify-between gap-2 md:flex-row md:items-center md:gap-4">
                            <div class="relative w-full md:w-1/3">
                                <Search :size="16" class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                                <input
                                    v-model="search"
                                    type="text"
                                    placeholder="Search by code, ID or name..."
                                    class="w-full rounded-md border border-gray-300 py-2 pl-9 pr-8 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100"
                                    autocomplete="off"
                                />
                                <button v-if="search" type="button" class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600" aria-label="Clear search" @click="search = ''">
                                    <X :size="16" />
                                </button>
                            </div>
                            <div class="flex w-full flex-col gap-2 sm:flex-row md:w-auto">
                                <select v-model="departmentId" aria-label="Filter by department" class="w-full rounded-md border border-gray-300 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 md:w-56">
                                    <option value="">All departments</option>
                                    <option v-for="department in departments" :key="department.value" :value="department.value">{{ department.label }}</option>
                                </select>
                                <select v-model="status" aria-label="Filter by status" class="w-full rounded-md border border-gray-300 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 md:w-44">
                                    <option value="">All statuses</option>
                                    <option v-for="s in statuses" :key="s" :value="s">{{ label(s) }}</option>
                                </select>
                            </div>
                        </div>

                        <div v-if="!employees.length" class="flex flex-col items-center py-14 text-center">
                            <Users :size="40" class="text-gray-300 dark:text-gray-600" />
                            <template v-if="filtered">
                                <p class="mt-3 font-medium text-gray-700 dark:text-gray-200">No employee matches that.</p>
                                <button type="button" class="mt-2 text-sm text-indigo-600 hover:underline dark:text-indigo-400" @click="clearFilters">Clear the search and filters</button>
                            </template>
                            <template v-else>
                                <p class="mt-3 font-medium text-gray-700 dark:text-gray-200">No employees yet.</p>
                                <p class="mt-1 max-w-md text-sm text-gray-500 dark:text-gray-400">
                                    Add the master data first (departments, designations, units ...). Then add an employee by hand, or download the template, fill it from the old system and import it.
                                </p>
                                <div class="mt-4 flex flex-wrap justify-center gap-2">
                                    <Link v-if="can.create" :href="route('employees.create')">
                                        <PrimaryButton type="button"><UserPlus :size="16" class="mr-1.5" /> Add Employee</PrimaryButton>
                                    </Link>
                                    <SecondaryButton v-if="can.import" type="button" @click="showImport = true">
                                        <FileSpreadsheet :size="16" class="mr-1.5" /> Import Excel
                                    </SecondaryButton>
                                </div>
                            </template>
                        </div>

                        <div v-else class="overflow-x-auto" :class="{ 'opacity-60': loading }">
                            <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                                <thead>
                                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        <th class="px-3 py-3">Code</th>
                                        <th class="px-3 py-3">Name</th>
                                        <th class="px-3 py-3">Designation</th>
                                        <th class="px-3 py-3">Department</th>
                                        <th class="px-3 py-3">Unit</th>
                                        <th class="px-3 py-3">Joined</th>
                                        <th class="px-3 py-3">Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    <tr
                                        v-for="employee in employees"
                                        :key="employee.id"
                                        class="cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/40"
                                        @click="open(employee)"
                                    >
                                        <td class="whitespace-nowrap px-3 py-3 font-semibold">{{ employee.employee_code }}</td>
                                        <td class="px-3 py-3">
                                            <Link :href="route('employees.show', employee.id)" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400" @click.stop>
                                                {{ employee.full_name }}
                                            </Link>
                                            <p v-if="employee.employee_id" class="text-xs text-gray-500 dark:text-gray-400">{{ employee.employee_id }}</p>
                                        </td>
                                        <td class="px-3 py-3">{{ employee.designation ?? '—' }}</td>
                                        <td class="px-3 py-3">{{ employee.department ?? '—' }}</td>
                                        <td class="px-3 py-3">{{ employee.unit ?? '—' }}</td>
                                        <td class="whitespace-nowrap px-3 py-3">{{ employee.joining_date ?? '—' }}</td>
                                        <td class="px-3 py-3">
                                            <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', statusClass[employee.status] ?? statusClass.inactive]">
                                                {{ label(employee.status) }}
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <Pagination class="mt-4" :pagination="pagination" :disabled="loading" @page="goToPage" @per-page="changePerPage" />
                    </div>
                </div>
            </div>
        </div>

        <EmployeeImportDialog
            v-if="can.import"
            :show="showImport"
            :limits="importLimits"
            :sheets="importSheets"
            @close="showImport = false"
        />
    </AuthenticatedLayout>
</template>
