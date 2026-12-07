<script setup>
// Starting an ACR: the employee (one of those the person is authorized for), the form to use and the period.
// The form is then filled in on the next page.
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputError from '@/Components/InputError.vue';
import { X } from 'lucide-vue-next';

const props = defineProps({
    // { id, label, designation_id, designation } when the person came from an employee's file.
    employee: { type: Object, default: null },
    templates: { type: Array, default: () => [] },
    period: { type: Object, required: true },
});

const form = useForm({
    employee_id: props.employee?.id ?? '',
    acr_template_id: '',
    period_from: props.period.from,
    period_to: props.period.to,
});

const chosen = ref(props.employee);
const query = ref('');
const results = ref([]);
const open = ref(false);
const loading = ref(false);

let timer = null;
let latest = 0;
const search = async () => {
    const ticket = ++latest;
    loading.value = true;
    try {
        const { data } = await axios.get(route('acr.lookup'), { params: { q: query.value || undefined }, headers: { Accept: 'application/json' } });
        if (ticket === latest) results.value = data;
    } catch {
        if (ticket === latest) results.value = [];
    } finally {
        if (ticket === latest) loading.value = false;
    }
};
watch(query, () => {
    open.value = true;
    clearTimeout(timer);
    timer = setTimeout(search, 250);
});

const pick = (employee) => {
    chosen.value = employee;
    form.employee_id = employee.id;
    form.clearErrors('employee_id');
    open.value = false;
    query.value = '';
};
const clear = () => {
    chosen.value = null;
    form.employee_id = '';
};

// The forms made for the chosen employee's designation come first.
const ordered = computed(() => {
    const designation = chosen.value?.designation_id;
    const fits = (t) => designation && t.designation_ids.includes(designation);

    return [...props.templates].sort((a, b) => Number(fits(b)) - Number(fits(a)) || a.name.localeCompare(b.name));
});
watch(
    () => [chosen.value?.id, props.templates],
    () => {
        const fitting = ordered.value.filter((t) => chosen.value?.designation_id && t.designation_ids.includes(chosen.value.designation_id));
        if (!form.acr_template_id && fitting.length === 1) form.acr_template_id = fitting[0].id;
        if (!form.acr_template_id && props.templates.length === 1) form.acr_template_id = props.templates[0].id;
    },
    { immediate: true },
);
const fitsDesignation = (t) => !!chosen.value?.designation_id && t.designation_ids.includes(chosen.value.designation_id);

const submit = () => form.post(route('acr.store'));

const input = 'block w-full rounded-md border border-gray-300 px-3 py-2 text-sm shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:[color-scheme:dark]';
</script>

<template>
    <Head title="New ACR" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">New ACR</h2>
        </template>

        <div class="py-8">
            <form class="mx-auto max-w-2xl space-y-5 rounded-lg bg-white p-6 shadow-sm dark:bg-gray-800" @submit.prevent="submit">
                <!-- The employee -->
                <div>
                    <label for="acr-employee" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Employee *</label>
                    <div v-if="chosen" class="flex items-center justify-between rounded-md border border-gray-300 px-3 py-2 text-sm dark:border-gray-600">
                        <span class="text-gray-900 dark:text-gray-100">{{ chosen.label }}<span v-if="chosen.designation" class="text-gray-500"> · {{ chosen.designation }}</span></span>
                        <button type="button" class="text-gray-400 hover:text-gray-600" aria-label="Choose someone else" @click="clear"><X :size="16" /></button>
                    </div>
                    <div v-else class="relative">
                        <input id="acr-employee" v-model="query" type="text" :class="input" placeholder="Type a name or code..." autocomplete="off" @focus="open = true; search()" />
                        <ul v-if="open" class="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-md border border-gray-200 bg-white shadow-lg dark:border-gray-600 dark:bg-gray-700">
                            <li v-if="loading" class="px-3 py-2 text-sm text-gray-500">Searching…</li>
                            <li v-else-if="!results.length" class="px-3 py-2 text-sm text-gray-500">No employee found among the departments you are authorized for.</li>
                            <li v-for="r in results" :key="r.id">
                                <button type="button" class="block w-full px-3 py-2 text-left text-sm hover:bg-indigo-50 dark:text-gray-100 dark:hover:bg-gray-600" @click="pick(r)">
                                    {{ r.label }}<span v-if="r.designation" class="text-gray-500"> · {{ r.designation }}</span>
                                </button>
                            </li>
                        </ul>
                    </div>
                    <InputError :message="form.errors.employee_id" class="mt-1" />
                </div>

                <!-- The form -->
                <div>
                    <label for="acr-template" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Form *</label>
                    <select id="acr-template" v-model="form.acr_template_id" :class="input">
                        <option value="">— Choose the form —</option>
                        <option v-for="t in ordered" :key="t.id" :value="t.id">{{ t.name }} ({{ t.summary }}){{ fitsDesignation(t) ? ' ★ for this designation' : '' }}</option>
                    </select>
                    <p v-if="!templates.length" class="mt-1 text-sm text-amber-700 dark:text-amber-400">No active ACR template. Add one in Master Data → ACR Templates.</p>
                    <InputError :message="form.errors.acr_template_id" class="mt-1" />
                </div>

                <!-- The period -->
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="acr-from" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Period from *</label>
                        <input id="acr-from" v-model="form.period_from" type="date" :class="input" />
                        <InputError :message="form.errors.period_from" class="mt-1" />
                    </div>
                    <div>
                        <label for="acr-to" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Period to *</label>
                        <input id="acr-to" v-model="form.period_to" type="date" :class="input" />
                        <InputError :message="form.errors.period_to" class="mt-1" />
                    </div>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">The form is copied into the ACR, so changing the template later does not change this one.</p>

                <div class="flex justify-end gap-3">
                    <Link :href="route('acr.index')"><SecondaryButton type="button">Cancel</SecondaryButton></Link>
                    <PrimaryButton :disabled="form.processing">Start the ACR</PrimaryButton>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
