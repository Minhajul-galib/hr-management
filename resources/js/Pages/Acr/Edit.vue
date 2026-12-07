<script setup>
// Filling in an ACR (a draft): the paper form on screen. "Save draft" keeps what is entered; "Submit" checks that
// every item is scored and both recommendations are answered, then sends it for the board's decision.
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, nextTick } from 'vue';
import AcrSheet from '@/Components/Acr/AcrSheet.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { ArrowLeft, Save, Send } from 'lucide-vue-next';
import { scoreForm } from '@/composables/acrScore';
import { useSweetAlert } from '@/composables/useSweetAlert';

const props = defineProps({
    acr: { type: Object, required: true },
    can: { type: Object, required: true },
});

// Every item gets a row, so the boxes always have something to hold.
const scores = {};
for (const part of props.acr.form.parts) {
    for (const item of part.items) {
        const saved = props.acr.entries?.[item.key] ?? {};
        scores[item.key] = {
            grade: saved.grade ?? '',
            value: saved.value ?? '',
            out_of: saved.out_of ?? '',
            points: saved.points ?? '',
            note: saved.note ?? '',
        };
    }
}
const partNotes = {};
for (const part of props.acr.form.parts) partNotes[part.key] = props.acr.part_notes?.[part.key] ?? '';

const form = useForm({
    action: 'save',
    scores,
    part_notes: partNotes,
    comments: props.acr.comments ?? '',
    recommend_promotion: props.acr.recommend_promotion,
    proposed_promotion: props.acr.proposed_promotion ?? '',
    recommend_increment: props.acr.recommend_increment,
    proposed_increment: props.acr.proposed_increment ?? '',
    ...(props.acr.official
        ? {
              last_increment_date: props.acr.official.last_increment_date ?? '',
              last_increment_amount: props.acr.official.last_increment_amount ?? '',
              current_gross: props.acr.official.current_gross ?? '',
          }
        : {}),
});

const live = computed(() => scoreForm(props.acr.form, form.scores));
const errorCount = computed(() => Object.keys(form.errors).length);

const scrollToError = () =>
    nextTick(() => document.querySelector('.bg-red-50, [class*="text-red-6"]')?.scrollIntoView({ block: 'center', behavior: 'smooth' }));

const save = () => {
    form.action = 'save';
    form.put(route('acr.update', props.acr.id), { preserveScroll: true, onError: scrollToError });
};

const submit = async () => {
    const left = live.value.missing.length;
    const { showConfirm } = useSweetAlert();
    const answer = await showConfirm(
        left
            ? `${left} item(s) are not scored yet. Submitting checks the whole form and shows what is missing.`
            : `Recommend this ACR with ${live.value.total} points (${live.value.grade ?? 'no grade'})? It goes for the board's decision and cannot be changed unless it is sent back.`,
        'Submit the ACR?',
    );
    if (!answer.isConfirmed) return;

    form.action = 'submit';
    form.put(route('acr.update', props.acr.id), { preserveScroll: true, onError: scrollToError });
};
</script>

<template>
    <Head :title="`ACR — ${acr.employee.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">ACR — {{ acr.employee.name }}</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        {{ acr.employee.code }} · {{ acr.period.from }} – {{ acr.period.to }} · {{ acr.form.name }} · <span class="font-medium">Draft</span>
                    </p>
                </div>
                <Link :href="route('acr.show', acr.id)" class="inline-flex items-center gap-1 self-start rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                    <ArrowLeft :size="16" /> View
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-6xl space-y-4 px-4">
                <div v-if="errorCount" class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-900/20 dark:text-red-300">
                    {{ errorCount }} {{ errorCount === 1 ? 'thing needs' : 'things need' }} attention: see the boxes marked in red.
                </div>

                <div class="rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800 sm:p-6">
                    <AcrSheet :acr="acr" :form="form" />
                </div>

                <!-- Save -->
                <div class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-end gap-3 border-t border-gray-200 bg-white/95 px-4 py-3 backdrop-blur dark:border-gray-700 dark:bg-gray-800/95 sm:mx-0 sm:rounded-lg sm:border">
                    <p class="mr-auto text-sm text-gray-600 dark:text-gray-300">
                        Total <strong>{{ live.total }}</strong> / {{ live.max }}
                        <template v-if="live.missing.length"> · {{ live.missing.length }} left to score</template>
                        <template v-else> · <strong>{{ live.grade ?? 'No grade' }}</strong></template>
                    </p>
                    <p v-if="form.processing" class="text-sm text-gray-500 dark:text-gray-400">Saving…</p>
                    <SecondaryButton type="button" :disabled="form.processing" @click="save"><Save :size="16" class="mr-1.5" /> Save draft</SecondaryButton>
                    <PrimaryButton type="button" :disabled="form.processing" @click="submit"><Send :size="16" class="mr-1.5" /> Submit (recommend)</PrimaryButton>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
