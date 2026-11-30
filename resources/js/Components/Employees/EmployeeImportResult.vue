<script setup>
/** What the last employee import did: counts, the employees left out and why. */
import { computed } from 'vue';
import { AlertTriangle, CheckCircle2, FileSpreadsheet, X } from 'lucide-vue-next';

const props = defineProps({
    result: { type: Object, required: true },
});

defineEmits(['dismiss']);

const saved = computed(() => props.result.created + props.result.updated);
const issues = computed(() => props.result.skipped + props.result.failed.length);
const number = (n) => Number(n ?? 0).toLocaleString();
</script>

<template>
    <section :class="['rounded-lg border-l-4 bg-white p-5 shadow-sm dark:bg-gray-800', !saved ? 'border-red-500' : issues ? 'border-amber-500' : 'border-green-500']" aria-live="polite">
        <div class="flex items-start justify-between gap-4">
            <div class="min-w-0">
                <h3 class="flex items-center gap-2 font-semibold text-gray-900 dark:text-gray-100">
                    <FileSpreadsheet :size="18" class="shrink-0 text-gray-400" />
                    <span class="truncate">Import result — {{ result.file }}</span>
                </h3>

                <div class="mt-2 flex flex-wrap gap-2 text-sm">
                    <span class="inline-flex items-center gap-1 rounded-full bg-green-100 px-2.5 py-0.5 font-medium text-green-800 dark:bg-green-900/40 dark:text-green-300">
                        <CheckCircle2 :size="14" /> {{ number(result.created) }} added
                    </span>
                    <span class="inline-flex items-center gap-1 rounded-full bg-indigo-100 px-2.5 py-0.5 font-medium text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300">
                        {{ number(result.updated) }} updated
                    </span>
                    <span v-if="result.skipped" class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 font-medium text-amber-800 dark:bg-amber-900/40 dark:text-amber-300">
                        <AlertTriangle :size="14" /> {{ number(result.skipped) }} not imported
                    </span>
                    <span class="inline-flex rounded-full bg-gray-100 px-2.5 py-0.5 text-gray-700 dark:bg-gray-700 dark:text-gray-300">
                        {{ number(result.family) }} family · {{ number(result.education) }} education · {{ number(result.experience) }} experience rows saved
                    </span>
                </div>

                <p v-if="result.waiting" class="mt-3 text-sm text-red-700 dark:text-red-400">
                    {{ number(result.waiting) }} {{ result.waiting === 1 ? 'employee was' : 'employees were' }} left out because {{ number(result.unmatched) }}
                    {{ result.unmatched === 1 ? 'name was' : 'names were' }} never matched to the system. Upload the file again and fix them in the red boxes, or add the missing records in Master Data first.
                </p>
                <ul v-if="result.failed.length" class="mt-3 space-y-1 text-sm text-red-700 dark:text-red-400">
                    <li v-for="f in result.failed" :key="f.code"><b>{{ f.code }}</b>: {{ f.message }}</li>
                </ul>
                <ul v-if="result.warnings.length" class="mt-3 space-y-1 text-sm text-blue-700 dark:text-blue-300">
                    <li v-for="w in result.warnings" :key="w">{{ w }}</li>
                </ul>

                <details v-if="result.problems.length" class="mt-3 text-sm">
                    <summary class="cursor-pointer font-medium text-gray-700 dark:text-gray-200">Rows that need fixing ({{ result.problems.length }})</summary>
                    <ul class="mt-2 max-h-56 space-y-1 overflow-y-auto text-xs text-gray-700 dark:text-gray-300">
                        <li v-for="(p, i) in result.problems" :key="i">
                            <b>{{ p.sheet }}</b> row {{ p.row || '?' }} · <b>{{ p.code }}</b>: {{ p.messages.join(' ') }}
                        </li>
                    </ul>
                </details>
            </div>
            <button type="button" class="shrink-0 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200" aria-label="Dismiss" @click="$emit('dismiss')">
                <X :size="18" />
            </button>
        </div>
    </section>
</template>
