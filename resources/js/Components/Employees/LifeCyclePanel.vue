<script setup>
/**
 * An employee's life cycle at the company (the name is the company's own, "Clifton Life Cycle" until renamed
 * in System Settings): what happened AFTER joining, newest first, as a timeline. Experience is the other
 * history, before joining.
 *
 * The first stage is the one the employee is in now. It is made from their own current post, so every
 * employee has one without anyone entering it; the stages under it are the ones that ended, each with how it
 * ended (promotion, transfer ...).
 */
import { computed } from 'vue';

const props = defineProps({
    // Newest first: [{ id, current, from_date, to_date, duration, designation, department, section, unit, grade, ended_by, remarks }]
    stages: { type: Array, default: () => [] },
    // The employee's status: a stage that is "current" for someone who has left says how they left, not "Present".
    status: { type: String, default: 'active' },
});

const label = (value) => (value ? value.charAt(0).toUpperCase() + value.slice(1) : null);
const dash = (value) => (value === null || value === undefined || value === '' ? '—' : value);

const endedBadge = {
    promotion: 'bg-purple-100 text-purple-800 dark:bg-purple-900/40 dark:text-purple-300',
    transfer: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
    demotion: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    other: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
};

const stillHere = computed(() => ['active', 'inactive'].includes(props.status));

// Where the stage runs to: a date, or "Present" for the current one (or how they left).
const until = (stage) => (stage.current ? (stillHere.value ? 'Present' : label(props.status)) : stage.to_date);

const rows = (stage) => [
    ['Designation', stage.designation],
    ['Department', stage.department],
    ['Section', stage.section],
    ['Unit / Branch', stage.unit],
    ['Grade', stage.grade],
];

const labelClass = 'text-xs text-gray-500 dark:text-gray-400';
const valueClass = 'text-sm font-medium text-gray-900 dark:text-gray-100 break-words';
</script>

<template>
    <ol class="relative space-y-4 border-l-2 border-gray-200 pl-6 dark:border-gray-700">
        <li v-for="stage in stages" :key="stage.id" class="relative">
            <!-- the dot on the line: filled for the stage the employee is in now -->
            <span
                :class="[
                    'absolute -left-[31px] top-4 h-3 w-3 rounded-full border-2 border-white dark:border-gray-800',
                    stage.current ? 'bg-green-500 ring-2 ring-green-200 dark:ring-green-900' : 'bg-gray-400 dark:bg-gray-500',
                ]"
                aria-hidden="true"
            />

            <div :class="['rounded-md border p-4', stage.current ? 'border-green-200 bg-green-50/40 dark:border-green-900 dark:bg-green-900/10' : 'border-gray-200 dark:border-gray-700']">
                <div class="mb-3 flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span
                        v-if="stage.current"
                        class="inline-flex rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800 dark:bg-green-900/40 dark:text-green-300"
                    >Current stage</span>
                    <span
                        v-else-if="stage.ended_by"
                        :class="['inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium', endedBadge[stage.ended_by] ?? endedBadge.other]"
                    >Ended by {{ stage.ended_by }}</span>

                    <p class="text-sm font-medium text-gray-900 dark:text-gray-100">
                        <template v-if="stage.from_date">{{ stage.from_date }}</template>
                        <span v-else class="font-normal text-gray-400">Start date not recorded</span>
                        <span class="px-1 text-gray-400">→</span>
                        {{ until(stage) }}
                    </p>
                    <p v-if="stage.duration" class="text-xs text-gray-500 dark:text-gray-400">{{ stage.duration }}</p>
                </div>

                <dl class="grid gap-x-8 gap-y-2.5 sm:grid-cols-2 lg:grid-cols-3">
                    <div v-for="[name, value] in rows(stage)" :key="name" class="grid grid-cols-[6.5rem_1fr] gap-2">
                        <dt :class="labelClass">{{ name }}</dt>
                        <dd :class="valueClass">{{ dash(value) }}</dd>
                    </div>
                </dl>

                <p v-if="stage.remarks" class="mt-3 text-sm text-gray-600 dark:text-gray-300">
                    <span :class="labelClass">Remarks: </span>{{ stage.remarks }}
                </p>
            </div>
        </li>
    </ol>
</template>
