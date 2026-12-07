<script setup>
/**
 * One value of a "view all" page (Employees/Details): a badge, a nominee tag, a restricted NID, a bold
 * name or plain text, by the column's `type`. The table cells and the one-employee card both use it, so a
 * value looks the same in either. (The `employee` type is the page's own: it links to the file.)
 */
import { Lock } from 'lucide-vue-next';
import { skillLevelClass } from '@/composables/skillLevel';

defineProps({
    column: { type: Object, required: true },
    row: { type: Object, required: true },
    // A role without `view employee identification` sees "Restricted" where an NID would be.
    identificationHidden: { type: Boolean, default: false },
});

const label = (value) => (value ? value.charAt(0).toUpperCase() + value.slice(1) : '—');
const dash = (value) => (value === null || value === undefined || value === '' ? '—' : value);

const badgeClass = {
    active: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
    inactive: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
    resigned: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    terminated: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
    retired: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
    permanent: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
    probation: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    contract: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
    ...skillLevelClass,
};
const plainBadge = 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300';
</script>

<template>
    <span v-if="column.type === 'badge'">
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
</template>
