<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref } from 'vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import FamilyPanel from '@/Components/Employees/FamilyPanel.vue';
import LifeCyclePanel from '@/Components/Employees/LifeCyclePanel.vue';
import { skillLevelClass, skillLevelStep } from '@/composables/skillLevel';
import { ArrowLeft, Lock, Pencil, User, Briefcase, GraduationCap, History, Milestone, BadgeCheck, Plus } from 'lucide-vue-next';
import { formatPoints, statusClass as acrStatusClass, statusLabel as acrStatusLabel } from '@/composables/acrScore';

const props = defineProps({
    employee: { type: Object, required: true },
    // Null when this role may not see identification numbers.
    identification: { type: Object, default: null },
    // The tab to open on (the "view all" pages link to the matching one).
    tab: { type: String, default: 'personal' },
    // What happened after joining the company, newest first; the first stage is the one the employee is in now.
    lifeCycle: { type: Array, default: () => [] },
    // The company's own name for it ("Clifton Life Cycle" unless renamed in System Settings).
    lifeCycleLabel: { type: String, default: 'Clifton Life Cycle' },
    // A part of that tab to scroll to: 'family' for a link that asks for the (removed) Family & Nominee tab.
    focus: { type: String, default: null },
    // The employee's ACRs that this person reaches: { rows, canCreate }. Null for a role without any ACR permission (no tab).
    acr: { type: Object, default: null },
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
        ['Blood Group', e.value.blood_group],
        ['Marital Status', label(e.value.marital_status)],
    ],
]);

const tabs = computed(() => [
    { key: 'employment', name: 'Employment Information', icon: Briefcase },
    { key: 'personal', name: 'Personal Information', icon: User },
    { key: 'education', name: 'Education', icon: GraduationCap, count: e.value.educations.length },
    // The count is the stages that ended: the current one is always there.
    { key: 'lifecycle', name: props.lifeCycleLabel, icon: Milestone, count: props.lifeCycle.length - 1 },
    { key: 'experience', name: 'Experience & Skills', icon: History, count: e.value.experiences.length + e.value.skills.length },
    // Performance Appraisal: only for a role with an ACR permission.
    ...(props.acr ? [{ key: 'acr', name: 'ACR', icon: BadgeCheck, count: props.acr.rows.length }] : []),
]);
const currentTab = ref(props.tab);

// Family & Nominee is a section of the Personal Information tab now, so a link to it scrolls there.
onMounted(() => {
    if (props.focus === 'family') nextTick(() => document.getElementById('family-nominee')?.scrollIntoView({ block: 'start' }));
});

// Who the person is, on the Personal Information tab (the top card keeps the identity and the post).
const personalRows = computed(() => [
    ["Father's Name", e.value.father_name],
    ["Mother's Name", e.value.mother_name],
    ['Gender', label(e.value.gender)],
    ['Nationality', e.value.nationality],
    ['Religion', e.value.religion],
]);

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
            <div class="space-y-6 px-4 sm:px-6 lg:px-8">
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
                                <h3 :class="cardTitle">1. Personal Details</h3>
                                <dl class="grid gap-x-8 gap-y-3 sm:grid-cols-2">
                                    <div v-for="[name, value] in personalRows" :key="name" class="grid grid-cols-[9rem_1fr] gap-2">
                                        <dt :class="labelClass">{{ name }}</dt>
                                        <dd :class="valueClass">{{ dash(value) }}</dd>
                                    </div>
                                </dl>
                            </section>

                            <section :class="card">
                                <h3 :class="cardTitle">2. Identification &amp; Legal Information</h3>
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
                                <section v-for="[title, address] in [['3. Present Address', employee.present_address], ['4. Permanent Address', employee.permanent_address]]" :key="title" :class="card">
                                    <h3 :class="cardTitle">{{ title }}</h3>
                                    <dl class="space-y-2.5">
                                        <div v-for="[name, value] in addressRows(address)" :key="name" class="grid grid-cols-[7rem_1fr] gap-2">
                                            <dt :class="labelClass">{{ name }}</dt>
                                            <dd :class="valueClass">{{ dash(value) }}</dd>
                                        </div>
                                    </dl>
                                </section>
                            </div>

                            <!-- As in the mock-up, family and nominee are part of this tab (there is no separate tab for them) -->
                            <section id="family-nominee" :class="[card, 'scroll-mt-20']">
                                <h3 :class="cardTitle">5. Family &amp; Nominee Information</h3>
                                <FamilyPanel
                                    :family="employee.family"
                                    :father-name="employee.father_name"
                                    :mother-name="employee.mother_name"
                                    :can-identification="can.identification"
                                />
                                <p class="mt-3 text-xs"><Link :href="route('employee-details.family', { employee: employee.id })" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">View all family information &rarr;</Link></p>
                            </section>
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
                            <p class="mt-3 text-xs"><Link :href="route('employee-details.employment', { employee: employee.id })" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">View all employment information &rarr;</Link></p>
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
                            <p class="mt-3 text-xs"><Link :href="route('employee-details.education', { employee: employee.id })" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">View all education &rarr;</Link></p>
                        </section>

                        <!-- Experience (before joining) and skills -->
                        <template v-else-if="currentTab === 'experience'">
                            <section :class="card">
                                <h3 :class="cardTitle">Experience</h3>
                                <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">
                                    Where {{ employee.full_name }} worked <strong class="font-semibold">before joining</strong> the company. What happened after joining is in
                                    <button type="button" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400" @click="currentTab = 'lifecycle'">{{ lifeCycleLabel }}</button>.
                                </p>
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
                                <p class="mt-3 text-xs"><Link :href="route('employee-details.experience', { employee: employee.id })" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">View all experience &rarr;</Link></p>
                            </section>

                            <section :class="card">
                                <h3 :class="cardTitle">Skills</h3>
                                <p v-if="!employee.skills.length" class="text-sm text-gray-500 dark:text-gray-400">No skill is recorded for this employee.</p>
                                <div v-else class="overflow-x-auto">
                                    <table class="min-w-full text-sm">
                                        <thead>
                                            <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                                <th class="px-2 py-2">Skill</th>
                                                <th class="px-2 py-2">Achieved</th>
                                                <th class="px-2 py-2">Level</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                            <tr v-for="skill in employee.skills" :key="skill.id">
                                                <td class="px-2 py-2 font-medium text-gray-900 dark:text-gray-100">{{ skill.name }}</td>
                                                <td class="whitespace-nowrap px-2 py-2">{{ dash(skill.achieved_year) }}</td>
                                                <td class="whitespace-nowrap px-2 py-2">
                                                    <span v-if="skill.level" class="inline-flex items-center gap-2">
                                                        <span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', skillLevelClass[skill.level]]">{{ label(skill.level) }}</span>
                                                        <!-- four steps: as many as filled as the level has reached -->
                                                        <span class="inline-flex gap-0.5" aria-hidden="true">
                                                            <span
                                                                v-for="step in 4"
                                                                :key="step"
                                                                :class="['h-1.5 w-4 rounded-full', step <= skillLevelStep[skill.level] ? 'bg-indigo-500 dark:bg-indigo-400' : 'bg-gray-200 dark:bg-gray-600']"
                                                            />
                                                        </span>
                                                    </span>
                                                    <template v-else>—</template>
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                                <p class="mt-3 text-xs"><Link :href="route('employee-details.skills', { employee: employee.id })" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">View all skills &rarr;</Link></p>
                            </section>
                        </template>

                        <!-- ACR: the yearly Performance Appraisal -->
                        <section v-else-if="currentTab === 'acr' && acr" :class="card">
                            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                                <h3 class="text-sm font-semibold text-indigo-700 dark:text-indigo-300">ACR — Performance Appraisal</h3>
                                <Link v-if="acr.canCreate" :href="route('acr.create', { employee: employee.id })" class="inline-flex items-center gap-1 rounded-md border border-dashed border-indigo-300 px-3 py-1.5 text-xs font-medium text-indigo-700 hover:bg-indigo-50 dark:border-indigo-700 dark:text-indigo-300 dark:hover:bg-indigo-900/30">
                                    <Plus :size="14" /> New ACR
                                </Link>
                            </div>
                            <p v-if="!acr.rows.length" class="text-sm text-gray-500 dark:text-gray-400">No ACR is written for this employee yet.</p>
                            <div v-else class="overflow-x-auto">
                                <table class="min-w-full text-sm">
                                    <thead>
                                        <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                            <th class="px-2 py-2">Period</th>
                                            <th class="px-2 py-2">Form</th>
                                            <th class="px-2 py-2 text-right">Points</th>
                                            <th class="px-2 py-2">Final grade</th>
                                            <th class="px-2 py-2">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                        <tr v-for="row in acr.rows" :key="row.id" class="hover:bg-gray-50 dark:hover:bg-gray-700/40">
                                            <td class="whitespace-nowrap px-2 py-2"><Link :href="route('acr.show', row.id)" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ row.period }}</Link></td>
                                            <td class="px-2 py-2">{{ dash(row.template) }}</td>
                                            <td class="whitespace-nowrap px-2 py-2 text-right font-medium">{{ formatPoints(row.total) }}</td>
                                            <td class="px-2 py-2">{{ dash(row.final_grade) }}</td>
                                            <td class="whitespace-nowrap px-2 py-2"><span :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', acrStatusClass[row.status]]">{{ acrStatusLabel[row.status] ?? row.status }}</span></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <p class="mt-3 text-xs"><Link :href="route('acr.index', { search: employee.employee_code })" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">Open in ACR &rarr;</Link></p>
                        </section>

                        <!-- The life cycle: after joining -->
                        <section v-else-if="currentTab === 'lifecycle'" :class="card">
                            <h3 :class="cardTitle">{{ lifeCycleLabel }}</h3>
                            <p class="mb-4 text-xs text-gray-500 dark:text-gray-400">
                                What happened <strong class="font-semibold">after joining</strong> the company, newest first. The current stage is filled in from the employee's own post;
                                the stages under it are the ones that ended. Where they worked before joining is under Experience &amp; Skills.
                            </p>
                            <LifeCyclePanel :stages="lifeCycle" :status="employee.status" />
                            <p v-if="can.edit" class="mt-4 text-xs text-gray-500 dark:text-gray-400">
                                An earlier stage is added with
                                <Link :href="route('employees.edit', employee.id)" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">Edit</Link>.
                            </p>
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
