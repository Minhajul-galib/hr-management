<script setup>
/**
 * The employee Excel import, in two steps inside one dialog: choose the workbook (it is only read and
 * checked, nothing is saved), then review what would happen and confirm.
 *
 * The file is written in NAMES (Human Resources, Senior Executive). Any name that matches no record in the
 * system is shown once, in red, in an editable box with the closest records recommended from the database:
 * pick one, or retype it, then "Check my changes". An employee with an unmatched value waits (is left out)
 * until it is fixed. An employee is imported only as a whole.
 */
import { computed, reactive, ref, watch } from 'vue';
import axios from 'axios';
import { router } from '@inertiajs/vue3';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputError from '@/Components/InputError.vue';
import { AlertTriangle, CheckCircle2, CloudUpload, FileSpreadsheet, XCircle, Ban, WandSparkles } from 'lucide-vue-next';

const props = defineProps({
    show: { type: Boolean, default: false },
    limits: { type: Object, required: true },
    /** [{ name, description, required: [heading], optional: [heading] }] */
    sheets: { type: Array, default: () => [] },
});

const emit = defineEmits(['close']);

const ALLOWED_EXTENSIONS = ['xlsx', 'xls', 'csv'];

const fileInput = ref(null);
const dragging = ref(false);
const fileProblem = ref('');
const form = reactive({ file: null, processing: false, progress: null, error: '' });
const preview = ref(null);
const confirming = ref(false);
const level = ref('all');
const checking = ref(false);
const checkError = ref('');
// What the person did to each red value, by its key: { text, target_id, empty }. Kept across re-checks.
const fixes = reactive({});
const remember = ref(true);

const fileSize = (bytes) => (bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`);
const number = (n) => Number(n ?? 0).toLocaleString();

const clearFile = () => {
    form.file = null;
    fileProblem.value = '';
    if (fileInput.value) fileInput.value.value = '';
};

watch(
    () => props.show,
    (open) => {
        if (open) {
            form.error = '';
            form.progress = null;
            preview.value = null;
            confirming.value = false;
            level.value = 'all';
            checkError.value = '';
            Object.keys(fixes).forEach((key) => delete fixes[key]);
            remember.value = true;
            clearFile();
        }
    },
);

const busy = computed(() => form.processing || confirming.value || checking.value);
const close = () => {
    if (!busy.value) emit('close');
};

const chooseFile = (file) => {
    fileProblem.value = '';
    form.error = '';
    if (!file) return;

    const extension = file.name.split('.').pop().toLowerCase();
    if (!ALLOWED_EXTENSIONS.includes(extension)) {
        fileProblem.value = 'Choose an Excel file (.xlsx or .xls) or a .csv file.';
        return;
    }
    if (file.size > props.limits.max_mb * 1024 * 1024) {
        fileProblem.value = `That file is larger than ${props.limits.max_mb} MB.`;
        return;
    }
    form.file = file;
};

const onDrop = (event) => {
    dragging.value = false;
    chooseFile(event.dataTransfer?.files?.[0]);
};

const check = async () => {
    if (!form.file || form.processing) return;

    const data = new FormData();
    data.append('file', form.file);

    form.processing = true;
    form.error = '';
    try {
        const { data: result } = await axios.post(route('employees.import.preview'), data, {
            headers: { Accept: 'application/json' },
            onUploadProgress: (e) => (form.progress = e.total ? Math.round((e.loaded / e.total) * 100) : null),
        });
        Object.keys(fixes).forEach((key) => delete fixes[key]);
        receive(result);
        level.value = 'all';
        clearFile();
    } catch (error) {
        const response = error.response;
        form.error =
            response?.data?.errors?.file?.[0] ??
            response?.data?.message ??
            (response?.status === 403 ? 'You are not allowed to import employees.' : 'The file could not be checked. Please try again.');
    } finally {
        form.processing = false;
        form.progress = null;
    }
};

// A review arrived: every red value gets a box to edit (keeping what the person already typed for it).
const receive = (result) => {
    preview.value = result;
    for (const item of result.unresolved) {
        fixes[item.key] ??= { text: item.text, target_id: null, empty: false, touched: false };
        if (item.edited) fixes[item.key].text = item.edited;
    }
};

const importable = computed(() => (preview.value ? preview.value.employees.new + preview.value.employees.update : 0));

// Options a red value can be picked from (a section only from its own department; a manager has no list).
const optionsFor = (item) =>
    (preview.value?.options?.[item.field] ?? []).filter((o) => item.field !== 'section' || !item.scope || o.department_id === item.scope);

const edit = (item, text) => {
    const fix = fixes[item.key];
    fix.text = text;
    fix.empty = false;
    fix.touched = true;
    // Choosing from the list sets the record exactly; typing anything else is matched again by the server.
    fix.target_id = optionsFor(item).find((o) => o.label === text)?.id ?? null;
};

const pick = (item, suggestion) => {
    const fix = fixes[item.key];
    fix.text = suggestion.label;
    fix.target_id = suggestion.id;
    fix.empty = false;
    fix.touched = true;
};

const leaveEmpty = (item) => {
    const fix = fixes[item.key];
    fix.empty = !fix.empty;
    fix.touched = true;
    if (fix.empty) fix.target_id = null;
};

const leaveAllOptionalEmpty = () => {
    for (const item of preview.value.unresolved.filter((i) => !i.required)) {
        fixes[item.key].empty = true;
        fixes[item.key].target_id = null;
        fixes[item.key].touched = true;
    }
};

// Only what the person touched is sent; fixes for values that are already matched keep applying.
const corrections = computed(() =>
    Object.entries(fixes)
        .filter(([, fix]) => fix.touched)
        .map(([key, fix]) => ({
            key,
            text: fix.empty ? null : fix.text,
            target_id: fix.empty ? null : fix.target_id,
            empty: fix.empty,
            remember: remember.value,
        })),
);

const pending = computed(() => (preview.value?.unresolved ?? []).some((item) => fixes[item.key]?.touched));

const recheck = async () => {
    if (!preview.value || checking.value) return;

    checking.value = true;
    checkError.value = '';
    try {
        const { data: result } = await axios.post(route('employees.import.recheck'), { token: preview.value.token, corrections: corrections.value }, { headers: { Accept: 'application/json' } });
        receive(result);
    } catch (error) {
        checkError.value = error.response?.data?.message ?? (error.response?.status === 410 ? 'That upload has expired. Upload the file again.' : 'The changes could not be checked. Please try again.');
    } finally {
        checking.value = false;
    }
};

const reasonText = (item) =>
    ({
        unknown: `Not a ${item.label} in the system.`,
        ambiguous: `More than one ${item.label} has this name: choose which.`,
        trashed: `This ${item.label} is in the Trash.`,
        other_department: 'A section of another department.',
    })[item.reason] ?? '';

const confirm = () => {
    if (!preview.value?.can_import || confirming.value) return;

    router.post(
        route('employees.import.confirm'),
        { token: preview.value.token, corrections: corrections.value },
        {
            preserveScroll: true,
            onStart: () => (confirming.value = true),
            onFinish: () => (confirming.value = false),
            onSuccess: () => emit('close'),
        },
    );
};

const problems = computed(() => (preview.value?.problems ?? []).filter((p) => level.value === 'all' || p.level === level.value));
const counts = computed(() => preview.value?.problem_counts ?? { error: 0, blocked: 0, warning: 0 });
const hiddenProblems = computed(() => {
    if (!preview.value) return 0;
    const shown = preview.value.problems.length;
    const total = counts.value.error + counts.value.blocked + counts.value.warning;
    return Math.max(0, total - shown);
});

const levelStyle = {
    error: { label: 'Problem', class: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300' },
    blocked: { label: 'Not imported', class: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300' },
    warning: { label: 'Check', class: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300' },
};

const sheetNames = ['Employees', 'Family', 'Education', 'Experience'];
</script>

<template>
    <Modal :show="show" :max-width="preview ? '5xl' : '2xl'" :closeable="!busy" @close="close">
        <!-- Step 1: choose the workbook -->
        <form v-if="!preview" class="p-6" @submit.prevent="check">
            <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Import employees from Excel</h3>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                One file imports everything about the employees. Use the template so the sheets and columns match.
                <a :href="route('employees.import.template')" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">Download template</a>
            </p>

            <ul class="mt-4 space-y-2 text-sm text-gray-600 dark:text-gray-300">
                <li v-for="sheet in sheets" :key="sheet.name">
                    <b>{{ sheet.name }}</b> sheet: {{ sheet.description }}
                    <span class="block text-xs text-gray-500 dark:text-gray-400">Required: {{ sheet.required.join(', ') }}. Everything else is optional.</span>
                </li>
            </ul>

            <div
                :class="[
                    'mt-5 flex cursor-pointer flex-col items-center rounded-lg border-2 border-dashed px-6 py-8 text-center transition-colors',
                    dragging ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/20' : 'border-gray-300 hover:border-indigo-400 dark:border-gray-600',
                ]"
                role="button"
                tabindex="0"
                @click="fileInput?.click()"
                @keydown.enter.prevent="fileInput?.click()"
                @keydown.space.prevent="fileInput?.click()"
                @dragover.prevent="dragging = true"
                @dragleave.prevent="dragging = false"
                @drop.prevent="onDrop"
            >
                <template v-if="form.file">
                    <FileSpreadsheet :size="32" class="text-green-600" />
                    <p class="mt-2 max-w-full truncate text-sm font-medium text-gray-900 dark:text-gray-100">{{ form.file.name }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ fileSize(form.file.size) }}</p>
                    <button type="button" class="mt-2 text-xs text-red-600 hover:underline dark:text-red-400" :disabled="form.processing" @click.stop="clearFile">Choose a different file</button>
                </template>
                <template v-else>
                    <CloudUpload :size="32" class="text-gray-400" />
                    <p class="mt-2 text-sm text-gray-700 dark:text-gray-300"><span class="font-medium text-indigo-600 dark:text-indigo-400">Choose a file</span> or drop it here</p>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        .xlsx, .xls or .csv · up to {{ limits.max_mb }} MB · up to {{ number(limits.max_employees) }} employees per file
                    </p>
                </template>
                <input ref="fileInput" type="file" class="sr-only" accept=".xlsx,.xls,.csv" tabindex="-1" @change="chooseFile($event.target.files?.[0])" />
            </div>

            <InputError class="mt-2" :message="fileProblem || form.error" />

            <ul class="mt-4 space-y-1 text-xs text-gray-500 dark:text-gray-400">
                <li>• Departments, designations, units and the rest are written as the <b>name</b> people use (Human Resources, Senior Executive). A name that does not match is shown in red on the next screen, with recommendations, for you to fix.</li>
                <li>• A new Employee Code adds an employee; an existing code updates them. Empty cells keep what is saved. Uploading twice is safe.</li>
                <li>• Nothing is saved yet: you review what would happen, with every problem listed, and then confirm.</li>
            </ul>

            <div v-if="form.processing && form.progress !== null" class="mt-4">
                <div class="h-1.5 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700">
                    <div class="h-full bg-indigo-600 transition-all" :style="{ width: `${form.progress}%` }"></div>
                </div>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" :disabled="form.processing" @click="close">Cancel</SecondaryButton>
                <PrimaryButton type="submit" :disabled="!form.file || form.processing">{{ form.processing ? 'Checking…' : 'Upload & review' }}</PrimaryButton>
            </div>
        </form>

        <!-- Step 2: review, then confirm -->
        <div v-else class="p-6">
            <h3 class="flex items-center gap-2 text-lg font-semibold text-gray-900 dark:text-gray-100">
                <FileSpreadsheet :size="20" class="shrink-0 text-gray-400" />
                <span class="truncate">Review — {{ preview.file }}</span>
            </h3>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Nothing has been saved yet. Look at what would happen, then confirm.</p>

            <div class="mt-4 grid grid-cols-3 gap-3">
                <div class="rounded-lg bg-green-50 p-3 dark:bg-green-900/20">
                    <p class="flex items-center gap-1 text-xs font-medium uppercase text-green-700 dark:text-green-300"><CheckCircle2 :size="14" /> To add</p>
                    <p class="mt-1 text-2xl font-semibold text-green-800 dark:text-green-200">{{ number(preview.employees.new) }}</p>
                </div>
                <div class="rounded-lg bg-indigo-50 p-3 dark:bg-indigo-900/20">
                    <p class="flex items-center gap-1 text-xs font-medium uppercase text-indigo-700 dark:text-indigo-300"><CheckCircle2 :size="14" /> To update</p>
                    <p class="mt-1 text-2xl font-semibold text-indigo-800 dark:text-indigo-200">{{ number(preview.employees.update) }}</p>
                </div>
                <div :class="['rounded-lg p-3', preview.employees.blocked ? 'bg-red-50 dark:bg-red-900/20' : 'bg-gray-50 dark:bg-gray-700/40']">
                    <p :class="['flex items-center gap-1 text-xs font-medium uppercase', preview.employees.blocked ? 'text-red-700 dark:text-red-300' : 'text-gray-500 dark:text-gray-400']"><Ban :size="14" /> Not imported</p>
                    <p :class="['mt-1 text-2xl font-semibold', preview.employees.blocked ? 'text-red-800 dark:text-red-200' : 'text-gray-600 dark:text-gray-300']">{{ number(preview.employees.blocked) }}</p>
                    <p v-if="preview.employees.waiting" class="mt-0.5 text-xs text-red-700 dark:text-red-300">{{ number(preview.employees.waiting) }} waiting for a match below</p>
                </div>
            </div>

            <!-- Names that matched nothing in the system: red, editable, with recommendations from the database -->
            <section v-if="preview.unresolved.length" class="mt-5 rounded-lg border border-red-300 bg-red-50/50 p-4 dark:border-red-800 dark:bg-red-900/10" aria-live="polite">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h4 class="flex items-center gap-2 font-semibold text-red-800 dark:text-red-200">
                            <AlertTriangle :size="18" class="shrink-0" />
                            {{ number(preview.unresolved_total) }} {{ preview.unresolved_total === 1 ? 'name' : 'names' }} could not be matched to the system
                        </h4>
                        <p class="mt-1 text-sm text-red-900/80 dark:text-red-200/80">
                            Pick the right one from the recommendations, or retype it, then press <b>Check my changes</b>. Employees with an unmatched name are
                            left out until it is fixed. A name that is really new belongs in Master Data first.
                        </p>
                    </div>
                    <div class="flex shrink-0 flex-wrap gap-2">
                        <SecondaryButton v-if="preview.unresolved.some((i) => !i.required)" type="button" :disabled="checking" @click="leaveAllOptionalEmpty">Leave all optional ones empty</SecondaryButton>
                        <PrimaryButton type="button" :disabled="!pending || checking" @click="recheck">{{ checking ? 'Checking…' : 'Check my changes' }}</PrimaryButton>
                    </div>
                </div>

                <label class="mt-3 flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <input v-model="remember" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                    Remember my choices, so the same name is matched automatically in the next import
                </label>
                <InputError class="mt-2" :message="checkError" />

                <ul class="mt-4 space-y-3">
                    <li v-for="(item, index) in preview.unresolved" :key="item.key" class="rounded-md bg-white p-3 shadow-sm dark:bg-gray-800">
                        <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                            <p class="text-gray-800 dark:text-gray-100">
                                <b>{{ item.heading }}</b>
                                <span v-if="item.scope_label" class="text-gray-500 dark:text-gray-400"> in {{ item.scope_label }}</span>:
                                <span class="font-medium text-red-700 dark:text-red-300">“{{ item.text }}”</span>
                            </p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ number(item.count) }} {{ item.count === 1 ? 'employee' : 'employees' }}
                                <template v-if="item.employees.length">({{ item.employees.join(', ') }}<template v-if="item.count > item.employees.length">, …</template>)</template>
                                · {{ reasonText(item) }}
                            </p>
                        </div>

                        <div class="mt-2 flex flex-col gap-2 sm:flex-row sm:items-center">
                            <input
                                :value="fixes[item.key]?.empty ? '' : fixes[item.key]?.text"
                                :list="`import-options-${index}`"
                                type="text"
                                :disabled="fixes[item.key]?.empty"
                                :placeholder="fixes[item.key]?.empty ? 'Will be left empty' : `Type or choose the ${item.label}`"
                                :aria-label="`${item.heading}: ${item.text}`"
                                class="w-full rounded-md border-2 border-red-400 bg-red-50 px-3 py-1.5 text-sm text-gray-900 placeholder-red-300 focus:border-red-500 focus:outline-none focus:ring-2 focus:ring-red-300 disabled:border-gray-300 disabled:bg-gray-100 dark:border-red-500 dark:bg-red-950/30 dark:text-gray-100 sm:flex-1"
                                autocomplete="off"
                                @input="edit(item, $event.target.value)"
                                @keydown.enter.prevent="recheck"
                            />
                            <datalist :id="`import-options-${index}`">
                                <option v-for="option in optionsFor(item)" :key="option.id" :value="option.label" />
                            </datalist>
                            <button
                                v-if="!item.required"
                                type="button"
                                :class="['shrink-0 rounded-md border px-3 py-1.5 text-xs font-medium', fixes[item.key]?.empty ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-300 text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-700']"
                                @click="leaveEmpty(item)"
                            >
                                {{ fixes[item.key]?.empty ? 'Will be left empty' : 'Leave empty' }}
                            </button>
                        </div>

                        <div v-if="item.suggestions.length" class="mt-2 flex flex-wrap items-center gap-1.5 text-xs">
                            <span class="flex items-center gap-1 font-medium text-gray-500 dark:text-gray-400"><WandSparkles :size="12" /> Recommended:</span>
                            <button
                                v-for="suggestion in item.suggestions"
                                :key="suggestion.id"
                                type="button"
                                :class="[
                                    'rounded-full border px-2.5 py-1 transition-colors',
                                    fixes[item.key]?.target_id === suggestion.id
                                        ? 'border-green-600 bg-green-600 text-white'
                                        : 'border-green-300 bg-green-50 text-green-800 hover:bg-green-100 dark:border-green-700 dark:bg-green-900/20 dark:text-green-200',
                                ]"
                                @click="pick(item, suggestion)"
                            >
                                {{ suggestion.label }}
                                <span class="opacity-70">{{ suggestion.score }}%</span>
                            </button>
                        </div>
                        <p v-else class="mt-2 text-xs text-gray-500 dark:text-gray-400">Nothing in the system looks like this. {{ item.required ? 'Add it in Master Data, or type the right name.' : 'Type the right name, or leave it empty.' }}</p>
                        <p v-if="item.edited" class="mt-1 text-xs text-red-700 dark:text-red-300">“{{ item.edited }}” still does not match: choose one of the recommendations.</p>
                    </li>
                </ul>
                <p v-if="preview.unresolved_total > preview.unresolved.length" class="mt-2 text-xs text-gray-500 dark:text-gray-400">…and {{ number(preview.unresolved_total - preview.unresolved.length) }} more. Fix these first and press Check to see the next ones.</p>
            </section>

            <!-- What was matched by a choice (yours or a remembered one) -->
            <details v-if="preview.resolved.length" class="mt-4 rounded-md border border-green-200 bg-green-50/50 p-3 text-sm dark:border-green-800 dark:bg-green-900/10">
                <summary class="cursor-pointer font-medium text-green-800 dark:text-green-200">
                    <CheckCircle2 :size="14" class="mr-1 inline" /> {{ number(preview.resolved.length) }} matched by a choice
                </summary>
                <ul class="mt-2 space-y-1 text-xs text-gray-700 dark:text-gray-200">
                    <li v-for="item in preview.resolved" :key="item.key">
                        {{ item.heading }}: “{{ item.text }}” → <b>{{ item.label }}</b>
                        <span class="ml-1 rounded-full bg-green-100 px-1.5 text-green-800 dark:bg-green-900/40 dark:text-green-200">{{ item.via === 'you' ? 'your choice' : 'remembered' }}</span>
                    </li>
                </ul>
            </details>

            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full text-xs">
                    <thead>
                        <tr class="text-left font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <th class="py-1.5 pr-3">Sheet</th>
                            <th class="px-2 py-1.5 text-right">Rows</th>
                            <th class="px-2 py-1.5 text-right">Add</th>
                            <th class="px-2 py-1.5 text-right">Update</th>
                            <th class="px-2 py-1.5 text-right">OK</th>
                            <th class="px-2 py-1.5 text-right">Problem</th>
                            <th class="px-2 py-1.5 text-right">Not imported</th>
                            <th class="px-2 py-1.5 text-right">Samples skipped</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-gray-700 dark:divide-gray-700 dark:text-gray-200">
                        <tr v-for="name in sheetNames" :key="name" :class="{ 'text-gray-400 dark:text-gray-500': !preview.sheets[name].present }">
                            <td class="py-1.5 pr-3 font-medium">{{ name }}<span v-if="!preview.sheets[name].present" class="ml-1 font-normal">(not in the file)</span></td>
                            <td class="px-2 py-1.5 text-right">{{ number(preview.sheets[name].rows) }}</td>
                            <td class="px-2 py-1.5 text-right">{{ name === 'Employees' ? number(preview.sheets[name].new) : '' }}</td>
                            <td class="px-2 py-1.5 text-right">{{ name === 'Employees' ? number(preview.sheets[name].update) : '' }}</td>
                            <td class="px-2 py-1.5 text-right">{{ name !== 'Employees' ? number(preview.sheets[name].ok) : '' }}</td>
                            <td :class="['px-2 py-1.5 text-right', preview.sheets[name].error ? 'font-semibold text-red-600 dark:text-red-400' : '']">{{ number(preview.sheets[name].error) }}</td>
                            <td class="px-2 py-1.5 text-right">{{ number(preview.sheets[name].blocked) }}</td>
                            <td class="px-2 py-1.5 text-right">{{ number(preview.sheets[name].sample) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="preview.problems.length" class="mt-5">
                <div class="mb-2 flex flex-wrap items-center gap-2 text-xs">
                    <span class="font-semibold text-gray-700 dark:text-gray-200">Needs attention</span>
                    <button
                        v-for="option in [['all', 'All'], ['error', `Problems (${counts.error})`], ['blocked', `Not imported (${counts.blocked})`], ['warning', `Check (${counts.warning})`]]"
                        :key="option[0]"
                        type="button"
                        :class="['rounded-full px-2.5 py-1 font-medium', level === option[0] ? 'bg-indigo-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-300']"
                        @click="level = option[0]"
                    >
                        {{ option[1] }}
                    </button>
                </div>
                <div class="max-h-64 overflow-y-auto rounded-md border border-gray-200 dark:border-gray-700">
                    <table class="min-w-full text-xs">
                        <thead class="sticky top-0 bg-gray-50 text-left font-semibold uppercase tracking-wide text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                            <tr>
                                <th class="px-2 py-1.5">Sheet</th>
                                <th class="px-2 py-1.5">Row</th>
                                <th class="px-2 py-1.5">Employee</th>
                                <th class="px-2 py-1.5"></th>
                                <th class="px-2 py-1.5">What to fix</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            <tr v-for="(problem, i) in problems" :key="i" class="align-top text-gray-700 dark:text-gray-200">
                                <td class="whitespace-nowrap px-2 py-1.5">{{ problem.sheet }}</td>
                                <td class="px-2 py-1.5">{{ problem.row || '' }}</td>
                                <td class="whitespace-nowrap px-2 py-1.5 font-medium">{{ problem.code }}</td>
                                <td class="px-2 py-1.5"><span :class="['inline-flex whitespace-nowrap rounded-full px-2 py-0.5 font-medium', levelStyle[problem.level].class]">{{ levelStyle[problem.level].label }}</span></td>
                                <td class="px-2 py-1.5"><p v-for="message in problem.messages" :key="message">{{ message }}</p></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-if="hiddenProblems" class="mt-1 text-xs text-gray-500 dark:text-gray-400">…and {{ number(hiddenProblems) }} more. Fix these and upload again to see the rest.</p>
                <p v-if="counts.error || counts.blocked" class="mt-2 flex items-start gap-1.5 text-xs text-amber-700 dark:text-amber-300">
                    <AlertTriangle :size="14" class="mt-0.5 shrink-0" />
                    An employee with a problem in any of their rows is left out completely; the others are imported. Fix the file and upload it again to add them.
                </p>
            </div>

            <div v-if="preview.preview.length" class="mt-5">
                <p class="mb-1 text-xs font-semibold text-gray-700 dark:text-gray-200">First employees that will be saved</p>
                <ul class="divide-y divide-gray-100 rounded-md border border-gray-200 text-xs dark:divide-gray-700 dark:border-gray-700">
                    <li v-for="row in preview.preview" :key="row.code" class="flex items-center justify-between gap-3 px-3 py-1.5 text-gray-700 dark:text-gray-200">
                        <span class="min-w-0 truncate"><b>{{ row.code }}</b> {{ row.name ?? '' }}</span>
                        <span class="shrink-0 text-gray-500 dark:text-gray-400">
                            {{ row.status === 'new' ? 'new' : 'update' }}
                            <template v-if="row.family || row.education || row.experience"> · {{ row.family }} family, {{ row.education }} education, {{ row.experience }} experience</template>
                        </span>
                    </li>
                </ul>
            </div>

            <p v-if="!preview.can_import" class="mt-4 flex items-center gap-1.5 text-sm text-red-700 dark:text-red-300">
                <XCircle :size="16" /> There is nothing to import in this file. Fix the problems above, or use the template's own rows.
            </p>

            <div class="mt-6 flex flex-col-reverse justify-end gap-3 sm:flex-row">
                <SecondaryButton type="button" :disabled="confirming" @click="preview = null">Choose a different file</SecondaryButton>
                <SecondaryButton type="button" :disabled="confirming" @click="close">Cancel</SecondaryButton>
                <PrimaryButton type="button" :disabled="!preview.can_import || confirming" @click="confirm">
                    {{ confirming ? 'Importing…' : `Import ${number(importable)} employee${importable === 1 ? '' : 's'}` }}
                </PrimaryButton>
            </div>
        </div>
    </Modal>
</template>
