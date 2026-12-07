<script setup>
// One ACR: the filled-in form, where it stands, what the person may do next (edit the draft, approve or send back,
// reopen, delete, print) and every step it went through.
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AcrSheet from '@/Components/Acr/AcrSheet.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import DangerButton from '@/Components/DangerButton.vue';
import { ArrowLeft, CheckCircle2, Pencil, Printer, RotateCcw, Trash2, Undo2 } from 'lucide-vue-next';
import { formatPoints, statusClass } from '@/composables/acrScore';
import { useSweetAlert } from '@/composables/useSweetAlert';

const props = defineProps({
    acr: { type: Object, required: true },
    history: { type: Array, default: () => [] },
    can: { type: Object, required: true },
});

// approve | return | reopen
const dialog = ref(null);
const form = useForm({ board_decision: '', remarks: '' });

const open = (kind) => {
    form.reset();
    form.clearErrors();
    dialog.value = kind;
};
const close = () => (dialog.value = null);

const send = () => {
    const target = { approve: 'acr.approve', return: 'acr.return', reopen: 'acr.reopen' }[dialog.value];
    form.post(route(target, props.acr.id), { preserveScroll: true, onSuccess: close });
};

const remove = async () => {
    const { showDeleteConfirm } = useSweetAlert();
    const answer = await showDeleteConfirm(`Delete the draft ACR of <b>${props.acr.employee.name}</b> for ${props.acr.period.from} – ${props.acr.period.to}?`);
    if (answer.isConfirmed) router.delete(route('acr.destroy', props.acr.id));
};

const eventDot = {
    created: 'bg-gray-400',
    submitted: 'bg-amber-500',
    returned: 'bg-red-500',
    approved: 'bg-green-500',
    reopened: 'bg-blue-500',
};

const button =
    'inline-flex items-center gap-1.5 rounded-md border px-3 py-2 text-xs font-semibold uppercase tracking-widest shadow-sm transition';
</script>

<template>
    <Head :title="`ACR — ${acr.employee.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">
                        ACR — {{ acr.employee.name }}
                        <span :class="['ml-2 inline-flex rounded-full px-2.5 py-0.5 align-middle text-xs font-medium', statusClass[acr.status]]">{{ acr.status_label }}</span>
                    </h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        {{ acr.employee.code }} · {{ acr.department ?? '—' }} · {{ acr.period.from }} – {{ acr.period.to }} · {{ acr.form.name }}
                        <template v-if="acr.employee.trashed"> · <span class="text-red-600">employee in the Trash</span></template>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Link :href="route('acr.index')" :class="[button, 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200']"><ArrowLeft :size="15" /> All ACRs</Link>
                    <a :href="route('acr.print', acr.id)" target="_blank" rel="noopener" :class="[button, 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200']"><Printer :size="15" /> Print</a>
                    <Link v-if="can.edit" :href="route('acr.edit', acr.id)" :class="[button, 'border-indigo-600 bg-indigo-600 text-white hover:bg-indigo-500']"><Pencil :size="15" /> Fill in</Link>
                    <button v-if="can.decide" type="button" :class="[button, 'border-green-600 bg-green-600 text-white hover:bg-green-500']" @click="open('approve')"><CheckCircle2 :size="15" /> Approve</button>
                    <button v-if="can.decide" type="button" :class="[button, 'border-red-300 bg-white text-red-700 hover:bg-red-50 dark:border-red-800 dark:bg-gray-800 dark:text-red-300']" @click="open('return')"><Undo2 :size="15" /> Send back</button>
                    <button v-if="can.reopen" type="button" :class="[button, 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200']" @click="open('reopen')"><RotateCcw :size="15" /> Reopen</button>
                    <button v-if="can.delete" type="button" :class="[button, 'border-red-300 bg-white text-red-700 hover:bg-red-50 dark:border-red-800 dark:bg-gray-800 dark:text-red-300']" @click="remove"><Trash2 :size="15" /> Delete</button>
                </div>
            </div>
        </template>

        <div class="py-8">
            <div class="grid gap-6 px-4 sm:px-6 lg:px-8 xl:grid-cols-[1fr_20rem]">
                <div class="space-y-4">
                    <div v-if="acr.status === 'submitted' && can.recommendedBySelf" class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-900/20 dark:text-amber-300">
                        You recommended this ACR, so someone else records the board's decision.
                    </div>
                    <div class="rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800 sm:p-6">
                        <AcrSheet :acr="acr" />
                    </div>
                </div>

                <aside class="space-y-4">
                    <div class="rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Result</p>
                        <p class="mt-1 text-3xl font-bold text-gray-900 dark:text-gray-100">{{ formatPoints(acr.score.total) }}<span class="text-base font-normal text-gray-500"> / {{ formatPoints(acr.score.max) }}</span></p>
                        <p class="text-sm font-semibold text-indigo-700 dark:text-indigo-300">{{ acr.score.missing.length ? 'Not complete' : acr.score.grade ?? 'No grade' }}</p>
                        <dl class="mt-3 space-y-1 text-sm">
                            <div v-for="part in acr.form.parts" :key="part.key" class="flex justify-between">
                                <dt class="text-gray-500 dark:text-gray-400">Part {{ part.key }}</dt>
                                <dd class="font-medium">{{ formatPoints(acr.score.parts[part.key]?.points) }} / {{ formatPoints(acr.score.parts[part.key]?.max) }}</dd>
                            </div>
                        </dl>
                        <Link v-if="acr.employee.id && !acr.employee.trashed" :href="route('employees.show', { employee: acr.employee.id, tab: 'acr' })" class="mt-3 inline-block text-xs font-medium text-indigo-600 hover:underline dark:text-indigo-400">Open the personal file →</Link>
                    </div>

                    <div class="rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800">
                        <p class="mb-3 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">History</p>
                        <ol class="relative space-y-4 border-l-2 border-gray-200 pl-4 dark:border-gray-700">
                            <li v-for="event in [...history].reverse()" :key="event.id" class="relative">
                                <span :class="['absolute -left-[23px] top-1 h-3 w-3 rounded-full border-2 border-white dark:border-gray-800', eventDot[event.action] ?? 'bg-gray-400']" aria-hidden="true" />
                                <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ event.label }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ event.user ?? 'Someone' }} · {{ event.at }}</p>
                                <p v-if="event.remarks" class="mt-1 whitespace-pre-line rounded bg-gray-50 p-2 text-xs text-gray-700 dark:bg-gray-700/40 dark:text-gray-300">{{ event.remarks }}</p>
                            </li>
                        </ol>
                    </div>
                </aside>
            </div>
        </div>

        <Modal :show="dialog !== null" max-width="lg" @close="close">
            <form class="p-6" @submit.prevent="send">
                <template v-if="dialog === 'approve'">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Approve the ACR</h3>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                        {{ acr.employee.name }}: {{ formatPoints(acr.score.total) }} points, {{ acr.score.grade ?? 'no grade' }}.
                        Promotion: {{ acr.recommend_promotion ? `yes (${acr.proposed_promotion})` : 'no' }}; increment: {{ acr.recommend_increment ? `yes (${acr.proposed_increment})` : 'no' }}.
                    </p>
                    <label for="board-decision" class="mt-4 block text-sm font-medium text-gray-700 dark:text-gray-200">Board's decision</label>
                    <textarea id="board-decision" v-model="form.board_decision" rows="5" maxlength="5000" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" placeholder="e.g. Promotion to Senior Executive approved from 1 January; increment 10%." />
                    <p v-if="form.errors.board_decision" class="mt-1 text-sm text-red-600">{{ form.errors.board_decision }}</p>
                </template>
                <template v-else>
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ dialog === 'return' ? 'Send back for correction' : 'Reopen the ACR' }}</h3>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                        {{ dialog === 'return' ? 'It goes back to a draft for the authorized person to correct and submit again.' : 'It becomes a draft again. The earlier decision stays in its history.' }}
                    </p>
                    <label for="acr-remarks" class="mt-4 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ dialog === 'return' ? 'What needs correcting' : 'Why it is reopened' }} *</label>
                    <textarea id="acr-remarks" v-model="form.remarks" rows="4" maxlength="2000" class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" />
                    <p v-if="form.errors.remarks" class="mt-1 text-sm text-red-600">{{ form.errors.remarks }}</p>
                </template>
                <p v-if="form.errors.status" class="mt-2 text-sm text-red-600">{{ form.errors.status }}</p>

                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="close">Cancel</SecondaryButton>
                    <PrimaryButton v-if="dialog === 'approve'" :disabled="form.processing">Approve</PrimaryButton>
                    <DangerButton v-else :disabled="form.processing">{{ dialog === 'return' ? 'Send back' : 'Reopen' }}</DangerButton>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
