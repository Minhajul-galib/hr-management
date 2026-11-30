<script setup>
// "Reporting To": types a name or code, shows the matching employees, keeps the one chosen. The list is asked
// of the server a few at a time (there can be thousands of employees), so it is never sent whole.
import axios from 'axios';
import { onBeforeUnmount, ref, watch } from 'vue';
import { X } from 'lucide-vue-next';

// The id of the employee chosen, or '' for none.
const model = defineModel({ type: [String, Number], default: '' });

const props = defineProps({
    label: { type: String, required: true },
    // { id, label } of the employee already chosen (when editing), so its name shows without a search.
    initial: { type: Object, default: null },
    // The employee being edited: not offered as their own manager.
    exceptId: { type: Number, default: null },
    error: { type: String, default: null },
    hint: { type: String, default: null },
});

const chosen = ref(props.initial);
const query = ref('');
const results = ref([]);
const open = ref(false);
const loading = ref(false);
const failed = ref(false);
const active = ref(-1);

let timer = null;
let latest = 0;

const search = async () => {
    const ticket = ++latest;
    loading.value = true;
    failed.value = false;
    try {
        const { data } = await axios.get(route('employees.lookup'), {
            params: { q: query.value || undefined, except: props.exceptId || undefined },
            headers: { Accept: 'application/json' },
        });
        if (ticket === latest) {
            results.value = data;
            active.value = data.length ? 0 : -1;
        }
    } catch {
        if (ticket === latest) {
            results.value = [];
            failed.value = true;
        }
    } finally {
        if (ticket === latest) loading.value = false;
    }
};

watch(query, () => {
    open.value = true;
    clearTimeout(timer);
    timer = setTimeout(search, 250);
});
onBeforeUnmount(() => clearTimeout(timer));

const show = () => {
    open.value = true;
    if (!results.value.length && !loading.value) search();
};

const choose = (employee) => {
    chosen.value = employee;
    model.value = employee.id;
    query.value = '';
    open.value = false;
};

const clear = () => {
    chosen.value = null;
    model.value = '';
    query.value = '';
};

const onKey = (event) => {
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        open.value = true;
        active.value = Math.min(results.value.length - 1, active.value + 1);
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        active.value = Math.max(0, active.value - 1);
    } else if (event.key === 'Enter' && open.value && results.value[active.value]) {
        event.preventDefault();
        choose(results.value[active.value]);
    } else if (event.key === 'Escape') {
        open.value = false;
    }
};

// Closes the list when the person leaves the box (a click on a result happens before, on mousedown).
const close = () => setTimeout(() => (open.value = false), 150);
</script>

<template>
    <div class="relative" :data-field-error="error ? '' : undefined">
        <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">{{ label }}</label>

        <div
            v-if="chosen"
            :class="['flex items-center justify-between gap-2 rounded-md border bg-white px-3 py-2 text-sm shadow-sm dark:bg-gray-700 dark:text-gray-100', error ? 'border-red-500' : 'border-gray-300 dark:border-gray-600']"
        >
            <span class="truncate">{{ chosen.label }}</span>
            <button type="button" class="shrink-0 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200" aria-label="Remove the manager" @click="clear">
                <X :size="16" />
            </button>
        </div>

        <template v-else>
            <input
                v-model="query"
                type="text"
                role="combobox"
                aria-autocomplete="list"
                :aria-expanded="open"
                autocomplete="off"
                placeholder="Type a name or employee code…"
                :class="['block w-full rounded-md border px-3 py-2 text-sm shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:bg-gray-700 dark:text-gray-100', error ? 'border-red-500' : 'border-gray-300 dark:border-gray-600']"
                @focus="show"
                @blur="close"
                @keydown="onKey"
            />
            <ul
                v-if="open"
                role="listbox"
                class="absolute z-20 mt-1 max-h-60 w-full overflow-auto rounded-md border border-gray-200 bg-white py-1 text-sm shadow-lg dark:border-gray-600 dark:bg-gray-800"
            >
                <li v-if="loading" class="px-3 py-2 text-gray-500 dark:text-gray-400">Searching…</li>
                <li v-else-if="failed" class="px-3 py-2 text-red-600 dark:text-red-400">Could not search. Try again.</li>
                <li v-else-if="!results.length" class="px-3 py-2 text-gray-500 dark:text-gray-400">No employee found.</li>
                <template v-else>
                    <li
                        v-for="(employee, i) in results"
                        :key="employee.id"
                        role="option"
                        :aria-selected="i === active"
                        :class="['cursor-pointer px-3 py-2 text-gray-800 dark:text-gray-100', i === active ? 'bg-indigo-50 dark:bg-indigo-900/40' : 'hover:bg-gray-50 dark:hover:bg-gray-700']"
                        @mousedown.prevent="choose(employee)"
                        @mousemove="active = i"
                    >
                        {{ employee.label }}
                    </li>
                </template>
            </ul>
        </template>

        <p v-if="error" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ error }}</p>
        <p v-else-if="hint" class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ hint }}</p>
    </div>
</template>
