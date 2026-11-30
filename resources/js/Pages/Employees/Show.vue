<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { ArrowLeft, Lock, Pencil, User, Briefcase, Users, GraduationCap, History } from 'lucide-vue-next';

const props = defineProps({
    employee: { type: Object, required: true },
    // Null when this role may not see identification numbers.
    identification: { type: Object, default: null },
    // The tab to open on (the "view all" pages link to the matching one).
    tab: { type: String, default: 'personal' },
    can: { type: Object, required: true },
});

const e = computed(() => props.employee);
const dash = (value) => (value === null || value === undefined || value === '' ? '—' : value);
const label = (value) => (value ? value.charAt(0).toUpperCase() + value.slice(1) : null);
const initials = computed(() =>
    e.value.full_name
        .split(/\s+/)
        .filter((w) => /^[A-Za-z]/.test(w) && !/^(md|mr|mrs|ms)\.?$/i.test(w))
        .slice(0, 2)
        .map((w) => w[0].toUpperCase())
        .join('') || e.value.full_name.slice(0, 2).toUpperCase(),
);

const statusClass = {
    active: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
    inactive: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
    resigned: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    terminated: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
    retired: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
};

// The three columns of the header card.
const identity = computed(() => [
    [
        ['Employee ID', e.value.employee_id],
        ['Employee Code', e.value.employee_code],
        ['Full Name', e.value.full_name],
        ['Name (Bangla)', e.value.name_bn],
        ["Father's Name", e.value.father_name],
        ["Mother's Name", e.value.mother_name],
    ],
    [
        ['Designation', e.value.designation],
        ['Department', e.value.department],
        ['Section', e.value.section],
        ['Unit / Branch', e.value.unit],
        ['Cost Center', e.value.cost_center],
        ['Reporting To', e.value.reporting_to ? `${e.value.reporting_to.name} (${e.value.reporting_to.code})` : null],
    ],
    [
        ['Date of Birth', e.value.date_of_birth],
        ['Age', e.value.age],
        ['Gender', label(e.value.gender)],
        ['Blood Group', e.value.blood_group],
        ['Marital Status', label(e.value.marital_status)],
        ['Nationality', e.value.nationality],
        ['Religion', e.value.religion],
    ],
]);

const tabs = computed(() => [
    { key: 'personal', name: 'Personal Information', icon: User },
    { key: 'employment', name: 'Employment Information', icon: Briefcase },
    { key: 'family', name: 'Family & Nominee', icon: Users, count: e.value.family.length },
    { key: 'education', name: 'Education', icon: GraduationCap, count: e.value.educations.length },
    { key: 'experience', name: 'Experience', icon: History, count: e.value.experiences.length },
]);
const currentTab = ref(props.tab);

const identificationRows = computed(() => [
    ['NID Number', props.identification?.nid_no],
    ['Birth Certificate No.', props.identification?.birth_certificate_no],
    ['Passport Number', props.identification?.passport_no],
    ['TIN Number', props.identification?.tin_no],
    ['Driving License No.', props.identification?.driving_license_no],
]);

const addressRows = (address) => [
    ['Village / Road', address?.village_road],
    ['Post Office', address?.post_office],
    ['Police Station', address?.police_station],
    ['District', address?.district],
    ['Country', address?.country],
];

const employmentRows = computed(() => [
    ['Designation', e.value.designation],
    ['Designation Category', e.value.designation_category],
    ['Department', e.value.department],
    ['Section', e.value.section],
    ['Unit / Branch', e.value.unit],
    ['Cost Center', e.value.cost_center],
    ['Grade', e.value.grade],
    ['Employee Category', e.value.employee_category],
    ['Employment Type', e.value.employment_type],
    ['Employment Nature', label(e.value.employment_nature)],
    ['Joining Date', e.value.joining_date],
    ['Confirmation Date', e.value.confirmation_date],
]);

const statusRows = computed(() => [
    ['Joining Date', e.value.joining_date],
    ['Confirmation Date', e.value.confirmation_date],
    ['Employee Category', e.value.employee_category],
    ['Employment Type', e.value.employment_type],
    ['Grade', e.value.grade],
]);

// A popup with everything about one row of a table.
const detail = ref(null);
const showFamily = (member) =>
    (detail.value = {
        title: member.name,
        subtitle: `${label(member.relation)}${member.is_nominee ? ' · Nominee' : ''}`,
        rows: [
            ['Relation', label(member.relation)],
            ['Occupation', member.occupation],
            ['Mobile', member.mobile],
            ['NID Number', props.can.identification ? member.nid_no : 'Restricted'],
            ['Date of Birth', member.date_of_birth],
            ['Nominee', member.is_nominee ? `Yes${member.nominee_share ? ` (${Number(member.nominee_share)}%)` : ''}` : 'No'],
        ],
    });
const showEducation = (item) =>
    (detail.value = {
        title: item.degree,
        subtitle: item.institution,
        rows: [
            ['Degree', item.degree],
            ['Institution', item.institution],
            ['Board / University', item.board_university],
            ['Passing Year', item.passing_year],
            ['Result', item.result ? `${item.result}${item.result_scale ? ` / ${Number(item.result_scale).toFixed(2)}` : ''}` : null],
        ],
    });
const showExperience = (item) =>
    (detail.value = {
        title: item.organization,
        subtitle: item.designation,
        rows: [
            ['Organization', item.organization],
            ['Designation', item.designation],
            ['From', item.from_date],
            ['To', item.to_date],
            ['Experience', item.duration],
            ['Leaving Reason', item.leaving_reason],
        ],
    });

const card = 'rounded-lg bg-white p-5 shadow-sm dark:bg-gray-800';
const cardTitle = 'mb-3 text-sm font-semibold text-indigo-700 dark:text-indigo-300';
const labelClass = 'text-xs text-gray-500 dark:text-gray-400';
const valueClass = 'text-sm font-medium text-gray-900 dark:text-gray-100 break-words';
</script>

<template>
    <Head :title="`${employee.full_name} — Personal File`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">Employee Personal File</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        <Link :href="route('dashboard')" class="hover:underline">Home</Link> ›
                        <Link :href="route('employees.index')" class="hover:underline">Employees</Link> › Personal File
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Link v-if="can.edit" :href="route('employees.edit', employee.id)">
                        <PrimaryButton type="button"><Pencil :size="16" class="mr-1.5" /> Edit</PrimaryButton>
                    </Link>
                    <Link :href="route('employees.index')">
                        <SecondaryButton type="button"><ArrowLeft :size="16" class="mr-1.5" /> All employees</SecondaryButton>
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-7xl space-y-6 px-4 xl:max-w-[1440px] 2xl:max-w-[1600px]">
                <!-- Who this is, and where they work -->
                <div class="grid gap-6 lg:grid-cols-4">
                    <section :class="[card, 'lg:col-span-3']">
                        <div class="flex flex-col gap-5 sm:flex-row">
                            <div class="flex shrink-0 flex-col items-center gap-2">
                                <div class="flex h-28 w-28 items-center justify-center rounded-lg bg-indigo-100 text-3xl font-semibold text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200" aria-hidden="true">
                                    {{ initials }}
                                </div>
                                <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', statusClass[employee.status] ?? statusClass.inactive]">{{ label(employee.status) }}</span>
                            </div>
                            <div class="grid flex-1 gap-x-8 gap-y-4 md:grid-cols-3">
                                <dl v-for="(column, i) in identity" :key="i" class="space-y-2.5">
                                    <div v-for="[name, value] in column" :key="name" class="grid grid-cols-[7rem_1fr] gap-2">
                                        <dt :class="labelClass">{{ name }}</dt>
                                        <dd :class="valueClass">
                                            <Link v-if="name === 'Reporting To' && employee.reporting_to" :href="route('employees.show', employee.reporting_to.id)" class="text-indigo-600 hover:underline dark:text-indigo-400">{{ value }}</Link>
                                            <template v-else>{{ dash(value) }}</template>
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                        </div>
                    </section>

                    <section :class="card">
                        <div class="mb-3 flex items-center justify-between">
                            <h3 class="font-semibold text-gray-900 dark:text-gray-100">Employment Status</h3>
                            <span v-if="employee.employment_nature" class="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800 dark:bg-green-900/40 dark:text-green-300">{{ label(employee.employment_nature) }}</span>
                        </div>
                        <dl class="space-y-2.5">
                            <div v-for="[name, value] in statusRows" :key="name" class="grid grid-cols-[8rem_1fr] gap-2">
                                <dt :class="labelClass">{{ name }}</dt>
                                <dd :class="valueClass">{{ dash(value) }}</dd>
                            </div>
                            <div class="grid grid-cols-[8rem_1fr] gap-2">
                                <dt :class="labelClass">Status</dt>
                                <dd><span :class="['inline-flex rounded-full px-2 py-0.5 text-xs font-medium', statusClass[employee.status] ?? statusClass.inactive]">{{ label(employee.status) }}</span></dd>
                            </div>
                        </dl>
                    </section>
                </div>

                <div class="grid gap-6 lg:grid-cols-4">
                    <!-- The tabs -->
                    <div class="space-y-4 lg:col-span-3">
                        <div class="overflow-x-auto rounded-lg bg-white shadow-sm dark:bg-gray-800" role="tablist">
                            <div class="flex min-w-max border-b border-gray-200 dark:border-gray-700">
                                <button
                                    v-for="t in tabs"
                                    :key="t.key"
                                    type="button"
                                    role="tab"
                                    :aria-selected="currentTab === t.key"
                                    :class="[
                                        'flex items-center gap-2 border-b-2 px-4 py-3 text-sm font-medium transition-colors',
                                        currentTab === t.key
                                            ? 'border-indigo-600 text-indigo-700 dark:border-indigo-400 dark:text-indigo-300'
                                            : 'border-transparent text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200',
                                    ]"
                                    @click="currentTab = t.key"
                                >
                                    <component :is="t.icon" :size="16" />
                                    {{ t.name }}
                                    <span v-if="t.count" class="rounded-full bg-gray-100 px-1.5 text-xs text-gray-600 dark:bg-gray-700 dark:text-gray-300">{{ t.count }}</span>
                                </button>
                            </div>
                        </div>

                        <!-- Personal information -->
                        <template v-if="currentTab === 'personal'">
                            <section :class="card">
                                <h3 :class="cardTitle">1. Identification &amp; Legal Information</h3>
                                <div v-if="!can.identification" class="flex items-start gap-3 rounded-md bg-gray-50 p-4 text-sm text-gray-600 dark:bg-gray-700/40 dark:text-gray-300">
                                    <Lock :size="18" class="mt-0.5 shrink-0 text-gray-400" />
                                    <p>
                                        NID, birth certificate, passport, TIN and driving license numbers are restricted. An administrator can allow your role to see them
                                        in Role Management.
                                    </p>
                                </div>
                                <dl v-else class="grid gap-x-8 gap-y-3 sm:grid-cols-2">
                                    <div v-for="[name, value] in identificationRows" :key="name" class="grid grid-cols-[9rem_1fr] gap-2">
                                        <dt :class="labelClass">{{ name }}</dt>
                                        <dd :class="valueClass">{{ dash(value) }}</dd>
                                    </div>
                                </dl>
                            </section>

                            <div class="grid gap-4 md:grid-cols-2">
                                <section v-for="[title, address] in [['2. Present Address', employee.present_address], ['3. Permanent Address', employee.permanent_address]]" :key="title" :class="card">
                                    <h3 :class="cardTitle">{{ title }}</h3>
                                    <dl class="space-y-2.5">
                                        <div v-for="[name, value] in addressRows(address)" :key="name" class="grid grid-cols-[7rem_1fr] gap-2">
                                            <dt :class="labelClass">{{ name }}</dt>
                                            <dd :class="valueClass">{{ dash(value) }}</dd>
                                        </div>
                                    </dl>
                                </section>
                            </div>
                        </template>

                        <!-- Employment information -->
                        <section v-else-if="currentTab === 'employment'" :class="card">
                            <h3 :class="cardTitle">Employment Information</h3>
                            <dl class="grid gap-x-8 gap-y-3 sm:grid-cols-2">
                                <div v-for="[name, value] in employmentRows" :key="name" class="grid grid-cols-[9rem_1fr] gap-2">
                                    <dt :class="labelClass">{{ name }}</dt>
                                    <dd :class="valueClass">{{ dash(value) }}</dd>
                                </div>
                                <div class="grid grid-cols-[9rem_1fr] gap-2">
                                    <dt :class="labelClass">Reporting To</dt>
                                    <dd :class="valueClass">
                                        <Link v-if="employee.reporting_to" :href="route('employees.show', employee.reporting_to.id)" class="text-indigo-600 hover:underline dark:text-indigo-400">
                                            {{ employee.reporting_to.name }} ({{ employee.reporting_to.code }})
                                        </Link>
                                        <template v-else>—</template>
                                    </dd>
                                </div>
                            </dl>
                            <p class="mt-3 text-xs"><Link :href="route('employee-details.employment')" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">View all employment information &rarr;</Link></p>
                        </section>

                        <!-- Family & nominee -->
                        <section v-else-if="currentTab === 'family'" :class="card">
                            <h3 :class="cardTitle">Family &amp; Nominee Information</h3>
                            <p v-if="!employee.family.length" class="text-sm text-gray-500 dark:text-gray-400">No family member is recorded for this employee.</p>
                            <div v-else class="overflow-x-auto">
                                <table class="min-w-full text-sm">
                                    <thead>
                                        <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                            <th class="px-2 py-2">Relation</th>
                                            <th class="px-2 py-2">Name</th>
                                            <th class="px-2 py-2">Occupation</th>
                                            <th class="px-2 py-2">Mobile</th>
                                            <th class="px-2 py-2">NID</th>
                                            <th class="px-2 py-2">Nominee</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                        <tr v-for="member in employee.family" :key="member.id" class="cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/40" tabindex="0" @click="showFamily(member)" @keydown.enter="showFamily(member)">
                                            <td class="px-2 py-2">{{ label(member.relation) }}</td>
                                            <td class="px-2 py-2 font-medium text-indigo-600 dark:text-indigo-400">{{ member.name }}</td>
                                            <td class="px-2 py-2">{{ dash(member.occupation) }}</td>
                                            <td class="px-2 py-2">{{ dash(member.mobile) }}</td>
                                            <td class="px-2 py-2">
                                                <span v-if="!can.identification" class="inline-flex items-center gap-1 text-gray-400"><Lock :size="12" /> Restricted</span>
                                                <template v-else>{{ dash(member.nid_no) }}</template>
                                            </td>
                                            <td class="px-2 py-2">
                                                <span v-if="member.is_nominee" class="rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300">
                                                    Nominee{{ member.nominee_share ? ` ${Number(member.nominee_share)}%` : '' }}
                                                </span>
                                                <template v-else>—</template>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Click a row for everything about that person.</p>
                            </div>
                            <p class="mt-3 text-xs"><Link :href="route('employee-details.family')" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">View all family information &rarr;</Link></p>
                        </section>

                        <!-- Education -->
                        <section v-else-if="currentTab === 'education'" :class="card">
                            <h3 :class="cardTitle">Educational Qualification</h3>
                            <p v-if="!employee.educations.length" class="text-sm text-gray-500 dark:text-gray-400">No education is recorded for this employee.</p>
                            <div v-else class="overflow-x-auto">
                                <table class="min-w-full text-sm">
                                    <thead>
                                        <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                            <th class="px-2 py-2">Degree</th>
                                            <th class="px-2 py-2">Institution</th>
                                            <th class="px-2 py-2">Board / University</th>
                                            <th class="px-2 py-2">Year</th>
                                            <th class="px-2 py-2">Result</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                        <tr v-for="item in employee.educations" :key="item.id" class="cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/40" tabindex="0" @click="showEducation(item)" @keydown.enter="showEducation(item)">
                                            <td class="px-2 py-2 font-medium text-indigo-600 dark:text-indigo-400">{{ item.degree }}</td>
                                            <td class="px-2 py-2">{{ dash(item.institution) }}</td>
                                            <td class="px-2 py-2">{{ dash(item.board_university) }}</td>
                                            <td class="px-2 py-2">{{ dash(item.passing_year) }}</td>
                                            <td class="px-2 py-2">{{ dash(item.result) }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Click a row for more.</p>
                            </div>
                            <p class="mt-3 text-xs"><Link :href="route('employee-details.education')" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">View all education &rarr;</Link></p>
                        </section>

                        <!-- Experience -->
                        <section v-else-if="currentTab === 'experience'" :class="card">
                            <h3 :class="cardTitle">Experience</h3>
                            <p v-if="!employee.experiences.length" class="text-sm text-gray-500 dark:text-gray-400">No previous experience is recorded for this employee.</p>
                            <div v-else class="overflow-x-auto">
                                <table class="min-w-full text-sm">
                                    <thead>
                                        <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                            <th class="px-2 py-2">Organization</th>
                                            <th class="px-2 py-2">Designation</th>
                                            <th class="px-2 py-2">From</th>
                                            <th class="px-2 py-2">To</th>
                                            <th class="px-2 py-2">Experience</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                        <tr v-for="item in employee.experiences" :key="item.id" class="cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/40" tabindex="0" @click="showExperience(item)" @keydown.enter="showExperience(item)">
                                            <td class="px-2 py-2 font-medium text-indigo-600 dark:text-indigo-400">{{ item.organization }}</td>
                                            <td class="px-2 py-2">{{ dash(item.designation) }}</td>
                                            <td class="whitespace-nowrap px-2 py-2">{{ dash(item.from_date) }}</td>
                                            <td class="whitespace-nowrap px-2 py-2">{{ dash(item.to_date) }}</td>
                                            <td class="whitespace-nowrap px-2 py-2">{{ dash(item.duration) }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Click a row for more.</p>
                            </div>
                            <p class="mt-3 text-xs"><Link :href="route('employee-details.experience')" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">View all experience &rarr;</Link></p>
                        </section>
                    </div>

                    <!-- Side cards -->
                    <aside class="space-y-6">
                        <section :class="card">
                            <h3 class="mb-3 font-semibold text-gray-900 dark:text-gray-100">Quick Summary</h3>
                            <dl class="space-y-2.5">
                                <div class="grid grid-cols-[8rem_1fr] gap-2">
                                    <dt :class="labelClass">Total Experience</dt>
                                    <dd :class="valueClass">{{ dash(employee.total_experience) }}</dd>
                                </div>
                                <div class="grid grid-cols-[8rem_1fr] gap-2">
                                    <dt :class="labelClass">Total Service</dt>
                                    <dd :class="valueClass">{{ dash(employee.total_service) }}</dd>
                                </div>
                                <div class="grid grid-cols-[8rem_1fr] gap-2">
                                    <dt :class="labelClass">Family members</dt>
                                    <dd :class="valueClass">{{ employee.family.length }}</dd>
                                </div>
                            </dl>
                        </section>

                        <section :class="card">
                            <h3 class="mb-3 font-semibold text-gray-900 dark:text-gray-100">System Information</h3>
                            <dl class="space-y-2.5">
                                <div class="grid grid-cols-[8rem_1fr] gap-2">
                                    <dt :class="labelClass">Created</dt>
                                    <dd :class="valueClass">{{ dash(employee.created_at) }}</dd>
                                </div>
                                <div class="grid grid-cols-[8rem_1fr] gap-2">
                                    <dt :class="labelClass">Last Updated</dt>
                                    <dd :class="valueClass">{{ dash(employee.updated_at) }}</dd>
                                </div>
                                <div class="grid grid-cols-[8rem_1fr] gap-2">
                                    <dt :class="labelClass">HR Verified</dt>
                                    <dd :class="valueClass">{{ employee.hr_verified ? 'Yes' : 'No' }}</dd>
                                </div>
                                <div class="grid grid-cols-[8rem_1fr] gap-2">
                                    <dt :class="labelClass">Admin Verified</dt>
                                    <dd :class="valueClass">{{ employee.admin_verified ? 'Yes' : 'No' }}</dd>
                                </div>
                            </dl>
                        </section>
                    </aside>
                </div>
            </div>
        </div>

        <!-- One row of a table, in full -->
        <Modal :show="!!detail" max-width="md" @close="detail = null">
            <div v-if="detail" class="p-6">
                <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ detail.title }}</h3>
                <p v-if="detail.subtitle" class="text-sm text-gray-500 dark:text-gray-400">{{ detail.subtitle }}</p>
                <dl class="mt-4 space-y-2.5">
                    <div v-for="[name, value] in detail.rows" :key="name" class="grid grid-cols-[8rem_1fr] gap-2">
                        <dt :class="labelClass">{{ name }}</dt>
                        <dd :class="valueClass">{{ dash(value) }}</dd>
                    </div>
                </dl>
                <div class="mt-6 flex justify-end">
                    <SecondaryButton type="button" @click="detail = null">Close</SecondaryButton>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
