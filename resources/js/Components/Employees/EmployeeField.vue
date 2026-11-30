<script setup>
// One labelled box of the employee form: a text / date / number input or a list to choose from, with its
// error under it. `options` are { id, label, group? }; options with a `group` are shown under that heading.
import { computed, useId } from 'vue';

const model = defineModel({ type: [String, Number], default: '' });

const props = defineProps({
    label: { type: String, required: true },
    type: { type: String, default: 'text' },
    options: { type: Array, default: () => [] },
    required: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    error: { type: String, default: null },
    hint: { type: String, default: null },
    placeholder: { type: String, default: null },
    maxlength: { type: [Number, String], default: null },
    emptyLabel: { type: String, default: '— Select —' },
    min: { type: [Number, String], default: null },
    max: { type: [Number, String], default: null },
    step: { type: [Number, String], default: null },
});

const id = useId();

const groups = computed(() => {
    const grouped = new Map();
    for (const option of props.options) {
        const key = option.group ?? '';
        if (!grouped.has(key)) grouped.set(key, []);
        grouped.get(key).push(option);
    }
    return [...grouped.entries()].map(([name, items]) => ({ name, items }));
});

const control =
    'block w-full rounded-md border px-3 py-2 text-sm shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 ' +
    'disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-500 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800 dark:[color-scheme:dark]';
</script>

<template>
    <div :data-field-error="error ? '' : undefined">
        <label :for="id" class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">
            {{ label }}<span v-if="required" class="text-red-500" aria-hidden="true"> *</span>
        </label>

        <select
            v-if="type === 'select'"
            :id="id"
            v-model="model"
            :disabled="disabled"
            :required="required"
            :aria-invalid="!!error"
            :class="[control, error ? 'border-red-500 dark:border-red-500' : 'border-gray-300 dark:border-gray-600']"
        >
            <option value="">{{ emptyLabel }}</option>
            <template v-for="group in groups" :key="group.name">
                <optgroup v-if="group.name" :label="group.name">
                    <option v-for="option in group.items" :key="option.id" :value="option.id">{{ option.label }}</option>
                </optgroup>
                <template v-else>
                    <option v-for="option in group.items" :key="option.id" :value="option.id">{{ option.label }}</option>
                </template>
            </template>
        </select>

        <input
            v-else
            :id="id"
            v-model="model"
            :type="type"
            :disabled="disabled"
            :required="required"
            :maxlength="maxlength"
            :placeholder="placeholder"
            :min="min"
            :max="max"
            :step="step"
            :aria-invalid="!!error"
            autocomplete="off"
            :class="[control, error ? 'border-red-500 dark:border-red-500' : 'border-gray-300 dark:border-gray-600']"
        />

        <p v-if="error" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ error }}</p>
        <p v-else-if="hint" class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ hint }}</p>
    </div>
</template>
