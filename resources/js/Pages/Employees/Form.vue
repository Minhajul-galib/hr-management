<script setup>
// Add Employee / Edit Employee: the whole personal file on one page. The same page serves both; `employee` is
// null when adding. The rules live on the server (EmployeeRequest): this page only collects the values and
// shows each message under its box.
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import EmployeeField from '@/Components/Employees/EmployeeField.vue';
import EmployeePicker from '@/Components/Employees/EmployeePicker.vue';
import { ArrowLeft, Lock, Plus, Trash2 } from 'lucide-vue-next';

const props = defineProps({
    // { id, full_name, employee_code, employee_id } when editing, null when adding.
    employee: { type: Object, default: null },
    // Every value to start from (empty for a new employee).
    initial: { type: Object, required: true },
    // { id, label } of the manager already chosen.
    reportingTo: { type: Object, default: null },
    options: { type: Object, required: true },
    enums: { type: Object, required: true },
    // The company's own name for the history after joining ("Clifton Life Cycle" unless renamed in System Settings).
    lifeCycleLabel: { type: String, default: 'Clifton Life Cycle' },
    can: { type: Object, required: true },
});

const editing = computed(() => props.employee !== null);

// Rows of the lists get a key of their own, so removing one in the middle does not shuffle the boxes of the others.
let rowKey = 0;
const withKey = (row) => ({ ...row, _key: ++rowKey });

const start = JSON.parse(JSON.stringify(props.initial));
for (const list of ['family', 'education', 'experience', 'skills', 'life_cycle']) {
    start[list] = start[list].map(withKey);
}
const form = useForm(start);

const words = (values) => values.map((value) => ({ id: value, label: value.charAt(0).toUpperCase() + value.slice(1) }));
const genders = words(props.enums.genders);
const bloodGroups = props.enums.bloodGroups.map((value) => ({ id: value, label: value }));
const maritalStatuses = words(props.enums.maritalStatuses);
const natures = words(props.enums.natures);
const statuses = words(props.enums.statuses);
const relations = words(props.enums.relations);
const endedBy = words(props.enums.endedBy);
const skillLevels = words(props.enums.skillLevels);

const today = new Date().toISOString().slice(0, 10);
const thisYear = new Date().getFullYear();
const error = (path) => form.errors[path] ?? null;
const errorCount = computed(() => Object.keys(form.errors).length);

// ----- employment -------------------------------------------------------------------------

// A section belongs to one department: only that department's are offered, and changing the department
// forgets a section that is no longer in it.
const sections = computed(() => props.options.sections.filter((section) => section.department_id === form.department_id));

// A department follows one ladder of job titles (its designation category, set on Departments). Once a
// department is chosen, only that ladder's designations are offered, in the ladder's own order. A
// department with no ladder offers the whole master list, and an employee already saved with a
// designation outside the ladder keeps it until the department is changed.
const ladder = computed(
    () => props.options.departments.find((department) => department.id === form.department_id)?.designation_category_id ?? null,
);

const designations = computed(() => {
    if (ladder.value === null) return props.options.designations;

    const inLadder = props.options.designations
        .filter((designation) => designation.ladders?.[ladder.value] !== undefined)
        .sort((a, b) => a.ladders[ladder.value] - b.ladders[ladder.value]);

    const saved = props.options.designations.find((d) => d.id === form.designation_id);
    return saved && !inLadder.some((d) => d.id === saved.id) ? [saved, ...inLadder] : inLadder;
});

watch(
    () => form.department_id,
    () => {
        if (form.section_id !== '' && !sections.value.some((section) => section.id === form.section_id)) {
            form.section_id = '';
        }
        // The new department may follow another ladder, which this job title is not on.
        if (form.designation_id !== '' && !designations.value.some((designation) => designation.id === form.designation_id)) {
            form.designation_id = '';
        }
    },
);

// ----- addresses --------------------------------------------------------------------------

const addressParts = [
    ['village_road', 'Village / Road'],
    ['post_office', 'Post Office'],
    ['police_station', 'Police Station'],
    ['district', 'District'],
    ['country', 'Country'],
];

// "Same as present": the permanent address follows the present one while this is ticked.
const sameAddress = ref(
    editing.value &&
        Object.values(form.present_address).some((value) => value !== '') &&
        JSON.stringify(form.present_address) === JSON.stringify(form.permanent_address),
);
watch(
    () => form.present_address,
    (present) => {
        if (sameAddress.value) form.permanent_address = { ...present };
    },
    { deep: true },
);
watch(sameAddress, (same) => {
    if (same) form.permanent_address = { ...form.present_address };
});

// ----- the lists --------------------------------------------------------------------------

const addFamily = () =>
    form.family.push(
        withKey({
            id: null,
            relation: 'child',
            name: '',
            occupation: '',
            mobile: '',
            ...(props.can.identification ? { nid_no: '' } : {}),
            date_of_birth: '',
            is_nominee: false,
            nominee_share: '',
        }),
    );
const addEducation = () => form.education.push(withKey({ id: null, degree: '', institution: '', board_university: '', passing_year: '', result: '', result_scale: '' }));
const addExperience = () => form.experience.push(withKey({ id: null, organization: '', designation: '', from_date: '', to_date: '', leaving_reason: '' }));
const addSkill = () => form.skills.push(withKey({ id: null, name: '', achieved_year: '', level: '' }));
const addStage = () =>
    form.life_cycle.push(
        withKey({ id: null, from_date: '', to_date: '', designation_id: '', department_id: '', section_id: '', unit_id: '', grade_id: '', ended_by: '', remarks: '' }),
    );

// A stage's section is one of its own department, as for the employee: only that department's are offered,
// and choosing another department forgets a section that is not in it.
const stageSections = (stage) => props.options.sections.filter((section) => section.department_id === stage.department_id);
const setStageDepartment = (stage, department) => {
    stage.department_id = department;
    if (stage.section_id !== '' && !stageSections(stage).some((section) => section.id === stage.section_id)) {
        stage.section_id = '';
    }
};

// The messages are kept by row number, so after a row goes the old ones of that list would point at the wrong row.
const removeRow = (list, index) => {
    form[list].splice(index, 1);
    form.clearErrors(...Object.keys(form.errors).filter((key) => key === list || key.startsWith(`${list}.`)));
};

// A share belongs to a nominee: taking the tick off forgets it.
const setNominee = (member, isNominee) => {
    member.is_nominee = isNominee;
    if (!isNominee) member.nominee_share = '';
};

const nomineeTotal = computed(() => form.family.filter((member) => member.is_nominee).reduce((sum, member) => sum + (Number(member.nominee_share) || 0), 0));
const nomineeCount = computed(() => form.family.filter((member) => member.is_nominee).length);
const percent = (value) => `${Math.round(value * 100) / 100}%`;

// ----- save -------------------------------------------------------------------------------

const submit = () => {
    const options = {
        preserveScroll: true,
        // The server's messages are under their boxes: bring the first one into view.
        onError: () => nextTick(() => document.querySelector('[data-field-error]')?.scrollIntoView({ behavior: 'smooth', block: 'center' })),
    };

    if (editing.value) {
        form.put(route('employees.update', props.employee.id), options);
    } else {
        form.post(route('employees.store'), options);
    }
};

const backHref = computed(() => {
    if (!props.can.view) return route('dashboard');

    return editing.value ? route('employees.show', props.employee.id) : route('employees.index');
});

const card = 'rounded-lg bg-white p-5 shadow-sm dark:bg-gray-800';
const cardTitle = 'mb-4 text-sm font-semibold text-indigo-700 dark:text-indigo-300';
const rowCard = 'rounded-md border border-gray-200 p-4 dark:border-gray-700';
const grid = 'grid gap-4 sm:grid-cols-2 lg:grid-cols-3';
const addButton =
    'inline-flex items-center gap-1.5 rounded-md border border-dashed border-indigo-300 px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-50 dark:border-indigo-700 dark:text-indigo-300 dark:hover:bg-indigo-900/30';
const removeButton = 'inline-flex items-center gap-1 text-xs font-medium text-red-600 hover:text-red-800 dark:text-red-400 dark:hover:text-red-300';
</script>

<template>
    <Head :title="editing ? `Edit ${employee.full_name}` : 'Add Employee'" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">
                        {{ editing ? 'Edit Employee' : 'Add Employee' }}
                    </h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        <template v-if="editing">{{ employee.full_name }} · {{ employee.employee_code }}<template v-if="employee.employee_id"> · {{ employee.employee_id }}</template></template>
                        <template v-else>Fill in what you have. Only the fields marked * are required; the rest can be added later.</template>
                    </p>
                </div>
                <Link :href="backHref">
                    <SecondaryButton type="button"><ArrowLeft :size="16" class="mr-1.5" /> {{ editing ? 'Back to the file' : 'All employees' }}</SecondaryButton>
                </Link>
            </div>
        </template>

        <div class="py-8">
            <form class="space-y-6 px-4 sm:px-6 lg:px-8" novalidate @submit.prevent="submit">
                <div v-if="errorCount" class="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-900/20 dark:text-red-300" role="alert">
                    Nothing was saved. {{ errorCount === 1 ? 'One box needs' : `${errorCount} boxes need` }} your attention: they are marked in red below.
                </div>

                <!-- 1. Basic information -->
                <section :class="card">
                    <h3 :class="cardTitle">1. Basic Information</h3>
                    <div :class="grid">
                        <EmployeeField
                            v-model="form.employee_code"
                            label="Employee Code"
                            required
                            :maxlength="50"
                            :error="error('employee_code')"
                            :hint="editing ? 'Excel imports find the employee by this code. Change it only to fix a mistake.' : 'The code the employee has in the old system. Letters, numbers and - _ . / only.'"
                        />
                        <EmployeeField v-model="form.full_name" label="Full Name" required :maxlength="255" :error="error('full_name')" />
                        <EmployeeField v-model="form.name_bn" label="Name (Bangla)" :maxlength="255" :error="error('name_bn')" />
                        <EmployeeField v-model="form.father_name" label="Father's Name" :maxlength="255" :error="error('father_name')" />
                        <EmployeeField v-model="form.mother_name" label="Mother's Name" :maxlength="255" :error="error('mother_name')" />
                        <EmployeeField v-model="form.date_of_birth" label="Date of Birth" type="date" :max="today" :error="error('date_of_birth')" />
                        <EmployeeField v-model="form.gender" label="Gender" type="select" :options="genders" :error="error('gender')" />
                        <EmployeeField v-model="form.blood_group" label="Blood Group" type="select" :options="bloodGroups" :error="error('blood_group')" />
                        <EmployeeField v-model="form.marital_status" label="Marital Status" type="select" :options="maritalStatuses" :error="error('marital_status')" />
                        <EmployeeField v-model="form.religion" label="Religion" :maxlength="50" :error="error('religion')" />
                        <EmployeeField v-model="form.nationality" label="Nationality" :maxlength="60" :error="error('nationality')" />
                    </div>
                </section>

                <!-- 2. Employment information -->
                <section :class="card">
                    <h3 :class="cardTitle">2. Employment Information</h3>
                    <div :class="grid">
                        <EmployeeField v-model="form.department_id" label="Department" type="select" required :options="options.departments" :error="error('department_id')" />
                        <EmployeeField
                            v-model="form.designation_id"
                            label="Designation"
                            type="select"
                            required
                            :options="designations"
                            :empty-label="ladder !== null && !designations.length ? 'This department\'s ladder has no designation yet' : '— Select —'"
                            :error="error('designation_id')"
                        />
                        <EmployeeField
                            v-model="form.section_id"
                            label="Section"
                            type="select"
                            :options="sections"
                            :disabled="form.department_id === ''"
                            :empty-label="form.department_id === '' ? 'Choose the department first' : sections.length ? '— Select —' : 'This department has no section'"
                            :error="error('section_id')"
                        />
                        <EmployeeField v-model="form.unit_id" label="Unit / Branch" type="select" :options="options.units" :error="error('unit_id')" />
                        <EmployeeField v-model="form.cost_center_id" label="Cost Center" type="select" :options="options.costCenters" :error="error('cost_center_id')" />
                        <EmployeeField v-model="form.grade_id" label="Grade" type="select" :options="options.grades" :error="error('grade_id')" />
                        <EmployeeField v-model="form.employee_category_id" label="Employee Category" type="select" :options="options.employeeCategories" :error="error('employee_category_id')" />
                        <EmployeeField v-model="form.employment_type_id" label="Employment Type" type="select" :options="options.employmentTypes" :error="error('employment_type_id')" />
                        <EmployeePicker v-model="form.reporting_to_id" label="Reporting To" :initial="reportingTo" :except-id="employee?.id ?? null" :error="error('reporting_to_id')" />
                        <EmployeeField v-model="form.employment_nature" label="Employment Nature" type="select" :options="natures" :error="error('employment_nature')" />
                        <EmployeeField v-model="form.joining_date" label="Joining Date" type="date" required :error="error('joining_date')" />
                        <EmployeeField v-model="form.confirmation_date" label="Confirmation Date" type="date" :error="error('confirmation_date')" />
                        <EmployeeField v-model="form.status" label="Status" type="select" required :options="statuses" empty-label="— Select —" :error="error('status')" />
                    </div>
                </section>

                <!-- 3. Identification: only for a role that may see these numbers -->
                <section :class="card">
                    <h3 :class="cardTitle">3. Identification &amp; Legal Information</h3>
                    <div v-if="!can.identification" class="flex items-start gap-3 rounded-md bg-gray-50 p-4 text-sm text-gray-600 dark:bg-gray-700/40 dark:text-gray-300">
                        <Lock :size="18" class="mt-0.5 shrink-0 text-gray-400" />
                        <p>
                            NID, birth certificate, passport, TIN and driving license numbers are restricted. Your role cannot see or change them here; saving this form leaves them as they are.
                        </p>
                    </div>
                    <div v-else :class="grid">
                        <EmployeeField v-model="form.identification.nid_no" label="NID Number" :maxlength="50" :error="error('identification.nid_no')" />
                        <EmployeeField v-model="form.identification.birth_certificate_no" label="Birth Certificate No." :maxlength="50" :error="error('identification.birth_certificate_no')" />
                        <EmployeeField v-model="form.identification.passport_no" label="Passport Number" :maxlength="50" :error="error('identification.passport_no')" />
                        <EmployeeField v-model="form.identification.tin_no" label="TIN Number" :maxlength="50" :error="error('identification.tin_no')" />
                        <EmployeeField v-model="form.identification.driving_license_no" label="Driving License No." :maxlength="50" :error="error('identification.driving_license_no')" />
                    </div>
                </section>

                <!-- 4. Addresses -->
                <section :class="card">
                    <h3 :class="cardTitle">4. Present &amp; Permanent Address</h3>
                    <div class="grid gap-6 lg:grid-cols-2">
                        <div>
                            <p class="mb-3 text-sm font-medium text-gray-700 dark:text-gray-200">Present Address</p>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <EmployeeField v-for="[key, label] in addressParts" :key="key" v-model="form.present_address[key]" :label="label" :maxlength="255" :error="error(`present_address.${key}`)" />
                            </div>
                        </div>
                        <div>
                            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Permanent Address</p>
                                <label class="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300">
                                    <input v-model="sameAddress" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700" />
                                    Same as present address
                                </label>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <EmployeeField v-for="[key, label] in addressParts" :key="key" v-model="form.permanent_address[key]" :label="label" :disabled="sameAddress" :maxlength="255" :error="error(`permanent_address.${key}`)" />
                            </div>
                        </div>
                    </div>
                </section>

                <!-- 5. Family & nominee -->
                <section :class="card">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                        <h3 class="text-sm font-semibold text-indigo-700 dark:text-indigo-300">5. Family &amp; Nominee Information</h3>
                        <p v-if="nomineeCount" :class="['text-xs', nomineeTotal > 100 ? 'font-medium text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-gray-400']">
                            {{ nomineeCount }} {{ nomineeCount === 1 ? 'nominee' : 'nominees' }} · shares add up to {{ percent(nomineeTotal) }}
                        </p>
                    </div>
                    <p v-if="error('family')" class="mb-3 text-sm text-red-600 dark:text-red-400" data-field-error>{{ error('family') }}</p>
                    <p v-if="!form.family.length" class="mb-3 text-sm text-gray-500 dark:text-gray-400">No family member added yet.</p>

                    <div class="space-y-4">
                        <div v-for="(row, i) in form.family" :key="row._key" :class="rowCard">
                            <div class="mb-3 flex items-center justify-between">
                                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Family member {{ i + 1 }}</p>
                                <button type="button" :class="removeButton" @click="removeRow('family', i)"><Trash2 :size="14" /> Remove</button>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <EmployeeField v-model="row.relation" label="Relation" type="select" required :options="relations" :error="error(`family.${i}.relation`)" />
                                <EmployeeField v-model="row.name" label="Name" required :maxlength="255" :error="error(`family.${i}.name`)" />
                                <EmployeeField v-model="row.occupation" label="Occupation" :maxlength="255" :error="error(`family.${i}.occupation`)" />
                                <EmployeeField v-model="row.mobile" label="Mobile Number" type="tel" :maxlength="30" :error="error(`family.${i}.mobile`)" />
                                <EmployeeField v-if="can.identification" v-model="row.nid_no" label="NID Number" :maxlength="50" :error="error(`family.${i}.nid_no`)" />
                                <EmployeeField v-model="row.date_of_birth" label="Date of Birth" type="date" :max="today" :error="error(`family.${i}.date_of_birth`)" />
                                <div class="flex items-end gap-3 sm:col-span-2">
                                    <label class="flex items-center gap-2 pb-2 text-sm text-gray-700 dark:text-gray-200">
                                        <input
                                            type="checkbox"
                                            :checked="row.is_nominee"
                                            class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700"
                                            @change="setNominee(row, $event.target.checked)"
                                        />
                                        Nominee
                                    </label>
                                    <EmployeeField
                                        v-if="row.is_nominee"
                                        v-model="row.nominee_share"
                                        class="w-40"
                                        label="Share %"
                                        type="number"
                                        :min="0"
                                        :max="100"
                                        step="0.01"
                                        :error="error(`family.${i}.nominee_share`)"
                                    />
                                </div>
                            </div>
                        </div>
                    </div>
                    <button type="button" :class="[addButton, 'mt-4']" @click="addFamily"><Plus :size="16" /> Add family member</button>
                </section>

                <!-- 6. Education -->
                <section :class="card">
                    <h3 :class="cardTitle">6. Educational Qualification</h3>
                    <p v-if="!form.education.length" class="mb-3 text-sm text-gray-500 dark:text-gray-400">No degree or certificate added yet.</p>

                    <div class="space-y-4">
                        <div v-for="(row, i) in form.education" :key="row._key" :class="rowCard">
                            <div class="mb-3 flex items-center justify-between">
                                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Degree / certificate {{ i + 1 }}</p>
                                <button type="button" :class="removeButton" @click="removeRow('education', i)"><Trash2 :size="14" /> Remove</button>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <EmployeeField v-model="row.degree" label="Degree" required :maxlength="255" :error="error(`education.${i}.degree`)" />
                                <EmployeeField v-model="row.institution" label="Institution" :maxlength="255" :error="error(`education.${i}.institution`)" />
                                <EmployeeField v-model="row.board_university" label="Board / University" :maxlength="255" :error="error(`education.${i}.board_university`)" />
                                <EmployeeField v-model="row.passing_year" label="Passing Year" type="number" :min="1900" :max="2100" :error="error(`education.${i}.passing_year`)" />
                                <EmployeeField v-model="row.result" label="Result" :maxlength="30" hint="A GPA like 3.60, or a class like First Class." :error="error(`education.${i}.result`)" />
                                <EmployeeField
                                    v-model="row.result_scale"
                                    label="Result Out Of"
                                    type="number"
                                    :min="0"
                                    :max="99.99"
                                    step="0.01"
                                    hint="The top of the scale for a GPA: 4 or 5. Empty for a class."
                                    :error="error(`education.${i}.result_scale`)"
                                />
                            </div>
                        </div>
                    </div>
                    <button type="button" :class="[addButton, 'mt-4']" @click="addEducation"><Plus :size="16" /> Add degree</button>
                </section>

                <!-- 7. Experience -->
                <section :class="card">
                    <h3 :class="cardTitle">7. Previous Experience</h3>
                    <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">Previous employers only. Service at this company comes from the joining date.</p>
                    <p v-if="!form.experience.length" class="mb-3 text-sm text-gray-500 dark:text-gray-400">No previous employer added yet.</p>

                    <div class="space-y-4">
                        <div v-for="(row, i) in form.experience" :key="row._key" :class="rowCard">
                            <div class="mb-3 flex items-center justify-between">
                                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Employer {{ i + 1 }}</p>
                                <button type="button" :class="removeButton" @click="removeRow('experience', i)"><Trash2 :size="14" /> Remove</button>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <EmployeeField v-model="row.organization" label="Organization" required :maxlength="255" :error="error(`experience.${i}.organization`)" />
                                <EmployeeField v-model="row.designation" label="Designation" :maxlength="255" :error="error(`experience.${i}.designation`)" />
                                <EmployeeField v-model="row.leaving_reason" label="Leaving Reason" :maxlength="255" :error="error(`experience.${i}.leaving_reason`)" />
                                <EmployeeField v-model="row.from_date" label="From" type="date" :error="error(`experience.${i}.from_date`)" />
                                <EmployeeField v-model="row.to_date" label="To" type="date" :error="error(`experience.${i}.to_date`)" />
                            </div>
                        </div>
                    </div>
                    <button type="button" :class="[addButton, 'mt-4']" @click="addExperience"><Plus :size="16" /> Add employer</button>
                </section>

                <!-- 8. Skills -->
                <section :class="card">
                    <h3 :class="cardTitle">8. Skills</h3>
                    <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">What the employee is good at: the skill, the year it was achieved and the level reached.</p>
                    <p v-if="error('skills')" class="mb-3 text-sm text-red-600 dark:text-red-400" data-field-error>{{ error('skills') }}</p>
                    <p v-if="!form.skills.length" class="mb-3 text-sm text-gray-500 dark:text-gray-400">No skill added yet.</p>

                    <div class="space-y-4">
                        <div v-for="(row, i) in form.skills" :key="row._key" :class="rowCard">
                            <div class="mb-3 flex items-center justify-between">
                                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Skill {{ i + 1 }}</p>
                                <button type="button" :class="removeButton" @click="removeRow('skills', i)"><Trash2 :size="14" /> Remove</button>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <EmployeeField v-model="row.name" label="Skill Name" required :maxlength="255" placeholder="e.g. Microsoft Excel" :error="error(`skills.${i}.name`)" />
                                <EmployeeField v-model="row.achieved_year" label="Achieved Year" type="number" :min="1900" :max="thisYear" :error="error(`skills.${i}.achieved_year`)" />
                                <EmployeeField v-model="row.level" label="Level" type="select" :options="skillLevels" empty-label="— Select level —" :error="error(`skills.${i}.level`)" />
                            </div>
                        </div>
                    </div>
                    <button type="button" :class="[addButton, 'mt-4']" @click="addSkill"><Plus :size="16" /> Add skill</button>
                </section>

                <!-- 9. Life cycle: after joining -->
                <section :class="card">
                    <h3 :class="cardTitle">9. {{ lifeCycleLabel }}</h3>
                    <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">
                        What happened <strong class="font-semibold">after joining</strong> the company: the earlier posts that have ended. The post the employee holds now
                        is filled in by itself from section 2 (it starts the day after the last stage here ended, or at the joining date), so do not add it. Experience
                        (section 7) is where they worked before joining.
                    </p>
                    <p v-if="error('life_cycle')" class="mb-3 text-sm text-red-600 dark:text-red-400" data-field-error>{{ error('life_cycle') }}</p>
                    <p v-if="!form.life_cycle.length" class="mb-3 text-sm text-gray-500 dark:text-gray-400">No earlier stage added yet. The current stage is shown on the file.</p>

                    <div class="space-y-4">
                        <div v-for="(row, i) in form.life_cycle" :key="row._key" :class="rowCard">
                            <div class="mb-3 flex items-center justify-between">
                                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Stage {{ i + 1 }}</p>
                                <button type="button" :class="removeButton" @click="removeRow('life_cycle', i)"><Trash2 :size="14" /> Remove</button>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <EmployeeField v-model="row.from_date" label="From" type="date" required :error="error(`life_cycle.${i}.from_date`)" />
                                <EmployeeField v-model="row.to_date" label="To" type="date" required :max="today" :error="error(`life_cycle.${i}.to_date`)" />
                                <EmployeeField v-model="row.ended_by" label="Ended by" type="select" :options="endedBy" empty-label="— How it ended —" :error="error(`life_cycle.${i}.ended_by`)" />
                                <EmployeeField v-model="row.designation_id" label="Designation" type="select" :options="options.designations" :error="error(`life_cycle.${i}.designation_id`)" />
                                <EmployeeField
                                    :model-value="row.department_id"
                                    label="Department"
                                    type="select"
                                    :options="options.departments"
                                    :error="error(`life_cycle.${i}.department_id`)"
                                    @update:model-value="setStageDepartment(row, $event)"
                                />
                                <EmployeeField
                                    v-model="row.section_id"
                                    label="Section"
                                    type="select"
                                    :options="stageSections(row)"
                                    :empty-label="row.department_id === '' ? 'Choose the department first' : stageSections(row).length ? '— Select —' : 'This department has no section'"
                                    :error="error(`life_cycle.${i}.section_id`)"
                                />
                                <EmployeeField v-model="row.unit_id" label="Unit / Branch" type="select" :options="options.units" :error="error(`life_cycle.${i}.unit_id`)" />
                                <EmployeeField v-model="row.grade_id" label="Grade" type="select" :options="options.grades" :error="error(`life_cycle.${i}.grade_id`)" />
                                <div class="sm:col-span-2 lg:col-span-3">
                                    <EmployeeField v-model="row.remarks" label="Remarks" :maxlength="255" placeholder="e.g. Performance based" :error="error(`life_cycle.${i}.remarks`)" />
                                </div>
                            </div>
                        </div>
                    </div>
                    <button type="button" :class="[addButton, 'mt-4']" @click="addStage"><Plus :size="16" /> Add stage</button>
                </section>

                <!-- Save -->
                <div class="sticky bottom-0 z-10 -mx-4 flex items-center justify-end gap-3 border-t border-gray-200 bg-white/95 px-4 py-3 backdrop-blur dark:border-gray-700 dark:bg-gray-800/95 sm:mx-0 sm:rounded-lg sm:border">
                    <p v-if="form.processing" class="text-sm text-gray-500 dark:text-gray-400">Saving…</p>
                    <Link :href="backHref"><SecondaryButton type="button">Cancel</SecondaryButton></Link>
                    <PrimaryButton type="submit" :disabled="form.processing">{{ editing ? 'Save changes' : 'Add employee' }}</PrimaryButton>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
