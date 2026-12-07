<script setup>
/**
 * ACR Templates > Design form: the grade scale, the parts and their items, and the signature lines of one ACR form.
 *
 * An item earns points by a grade tick (A. Excellent ... E), by a count out of a total (Attendance), or by points the
 * appraiser writes (a deduction too, "(+-) 5"). The parts must add up to 100 points. ACRs already started keep the form
 * they were started on; a change here reaches the ACRs started afterwards.
 */
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { ArrowDown, ArrowLeft, ArrowUp, Plus, RotateCcw, Trash2 } from 'lucide-vue-next';
import { formatPoints, itemMax, partMax, totalMax } from '@/composables/acrScore';
import { useSweetAlert } from '@/composables/useSweetAlert';

const props = defineProps({
    template: { type: Object, required: true },
    form: { type: Object, required: true },
    usedBy: { type: Number, default: 0 },
    defaults: { type: Object, required: true },
    total: { type: Number, default: 100 },
    can: { type: Object, required: true },
});

const clone = (value) => JSON.parse(JSON.stringify(value));

// Boxes hold text while typing: numbers are sent as typed and the server reads them.
const start = (source) => ({
    grade_scale: clone(source.grade_scale),
    parts: clone(source.parts).map((part) => ({ ...part, notes_label: part.notes_label ?? '', items: part.items.map(prepare) })),
    recommender_label: source.recommender_label,
    approver_labels: [...(source.approver_labels ?? [])],
});
const prepare = (item) => ({ label: item.label, kind: item.kind, max: item.max ?? '', min: item.min ?? 0, direction: item.direction ?? 'higher', unit: item.unit ?? 'Days' });

const design = useForm(start(props.form));
const editable = computed(() => props.can.edit);

const scale = computed(() => design.grade_scale.map((g) => ({ ...g, points: Number(g.points) || 0 })));
const asForm = computed(() => ({ parts: design.parts.map((p) => ({ ...p, items: p.items.map((i) => ({ ...i, max: Number(i.max) || 0, min: Number(i.min) || 0 })) })) }));
const sum = computed(() => totalMax(asForm.value.parts, scale.value));
const balanced = computed(() => Math.abs(sum.value - props.total) < 0.001);
const partSum = (p) => partMax(asForm.value.parts[p], scale.value);
const topGrade = computed(() => Math.max(0, ...scale.value.map((g) => g.points)));

const err = (path) => design.errors[path];

// ----- grade scale ---------------------------------------------------------------------------
const addGrade = () => design.grade_scale.push({ letter: '', label: '', points: '' });
const removeGrade = (i) => design.grade_scale.splice(i, 1);

// ----- parts and items -------------------------------------------------------------------------
const addPart = () => design.parts.push({ title: `Part ${String(design.parts.length + 1).padStart(2, '0')}`, notes_label: '', items: [prepare({ label: '', kind: 'grade' })] });
const removePart = (p) => design.parts.splice(p, 1);
const addItem = (p) => design.parts[p].items.push(prepare({ label: '', kind: 'grade' }));
const removeItem = (p, i) => design.parts[p].items.splice(i, 1);
const move = (list, from, to) => {
    if (to < 0 || to >= list.length) return;
    list.splice(to, 0, ...list.splice(from, 1));
};
const setKind = (item, kind) => {
    item.kind = kind;
    if (kind === 'ratio' && !item.max) item.max = 10;
    if (kind === 'points') {
        if (!item.max) item.max = 10;
        item.min = 0;
    }
};

// ----- signatures ----------------------------------------------------------------------------------
const addApprover = () => design.approver_labels.push('');
const removeApprover = (i) => design.approver_labels.splice(i, 1);

// ----- save ---------------------------------------------------------------------------------------
const save = () => design.put(route('acr-templates.design.update', props.template.id), { preserveScroll: true });

const useDefault = async () => {
    const { showConfirm } = useSweetAlert();
    const answer = await showConfirm('This replaces the form on this page with the company paper form (2 parts, 17 items, 100 points). Nothing is saved until you press Save.', 'Start again from the paper form?');
    if (!answer.isConfirmed) return;
    Object.assign(design, start({ ...props.form, ...props.defaults, recommender_label: props.form.recommender_label }));
    design.clearErrors();
};

const kinds = [
    { value: 'grade', label: 'Grade tick (A–E)' },
    { value: 'ratio', label: 'Count out of a total' },
    { value: 'points', label: 'Points written' },
];

const input = 'block w-full rounded-md border border-gray-300 px-2.5 py-1.5 text-sm shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:bg-gray-100 disabled:text-gray-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800';
const bad = 'border-red-500 dark:border-red-500';
const iconButton = 'rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-700 disabled:opacity-30 dark:hover:bg-gray-700 dark:hover:text-gray-200';
const card = 'rounded-lg bg-white p-5 shadow-sm dark:bg-gray-800';
const title = 'text-sm font-semibold text-indigo-700 dark:text-indigo-300';
const addButton = 'inline-flex items-center gap-1 rounded-md border border-dashed border-indigo-300 px-3 py-1.5 text-xs font-medium text-indigo-700 hover:bg-indigo-50 dark:border-indigo-700 dark:text-indigo-300 dark:hover:bg-indigo-900/30';
</script>

<template>
    <Head :title="`Design form — ${template.name}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">Design form — {{ template.name }}</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        ACR template {{ template.code }}.
                        <template v-if="usedBy">{{ usedBy }} ACR{{ usedBy === 1 ? '' : 's' }} already written on it keep{{ usedBy === 1 ? 's' : '' }} the form {{ usedBy === 1 ? 'it was' : 'they were' }} started on.</template>
                    </p>
                </div>
                <Link :href="route('acr-templates.index')" class="inline-flex items-center gap-1 self-start rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200">
                    <ArrowLeft :size="16" /> ACR Templates
                </Link>
            </div>
        </template>

        <div class="py-8">
            <form class="mx-auto max-w-5xl space-y-5 px-4" @submit.prevent="save">
                <p v-if="!editable" class="rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-900/20 dark:text-amber-300">
                    You can look at this form but not change it.
                </p>

                <!-- Grade scale -->
                <section :class="card">
                    <h3 :class="title">1. Grade scale</h3>
                    <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">The grades an appraiser ticks on a "grade" item, and the points each is worth. The top grade is the most such an item can earn ({{ formatPoints(topGrade) }}).</p>
                    <p v-if="err('grade_scale')" class="mb-2 text-sm text-red-600">{{ err('grade_scale') }}</p>
                    <div class="space-y-2">
                        <div v-for="(g, i) in design.grade_scale" :key="i" class="grid grid-cols-[4rem_1fr_6rem_2rem] items-start gap-2">
                            <div><input v-model="g.letter" :disabled="!editable" maxlength="3" :class="[input, err(`grade_scale.${i}.letter`) ? bad : '']" placeholder="A" aria-label="Letter" /><p v-if="err(`grade_scale.${i}.letter`)" class="text-xs text-red-600">{{ err(`grade_scale.${i}.letter`) }}</p></div>
                            <div><input v-model="g.label" :disabled="!editable" maxlength="50" :class="[input, err(`grade_scale.${i}.label`) ? bad : '']" placeholder="Excellent" aria-label="Grade name" /><p v-if="err(`grade_scale.${i}.label`)" class="text-xs text-red-600">{{ err(`grade_scale.${i}.label`) }}</p></div>
                            <div><input v-model="g.points" :disabled="!editable" type="number" min="0" step="0.5" :class="[input, err(`grade_scale.${i}.points`) ? bad : '']" aria-label="Points" /><p v-if="err(`grade_scale.${i}.points`)" class="text-xs text-red-600">{{ err(`grade_scale.${i}.points`) }}</p></div>
                            <button v-if="editable" type="button" :class="iconButton" :disabled="design.grade_scale.length <= 2" aria-label="Remove grade" @click="removeGrade(i)"><Trash2 :size="16" /></button>
                        </div>
                    </div>
                    <button v-if="editable" type="button" :class="[addButton, 'mt-3']" @click="addGrade"><Plus :size="14" /> Add grade</button>
                </section>

                <!-- Parts -->
                <section v-for="(part, p) in design.parts" :key="p" :class="card">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 :class="title">{{ 2 + p }}. Part {{ String.fromCharCode(65 + p) }} <span class="font-normal text-gray-500">· {{ formatPoints(partSum(p)) }} points</span></h3>
                        <div v-if="editable" class="flex items-center gap-1">
                            <button type="button" :class="iconButton" :disabled="p === 0" aria-label="Move part up" @click="move(design.parts, p, p - 1)"><ArrowUp :size="16" /></button>
                            <button type="button" :class="iconButton" :disabled="p === design.parts.length - 1" aria-label="Move part down" @click="move(design.parts, p, p + 1)"><ArrowDown :size="16" /></button>
                            <button type="button" :class="iconButton" :disabled="design.parts.length <= 1" aria-label="Remove part" @click="removePart(p)"><Trash2 :size="16" /></button>
                        </div>
                    </div>

                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Part title *</label>
                            <input v-model="part.title" :disabled="!editable" maxlength="100" :class="[input, err(`parts.${p}.title`) ? bad : '']" />
                            <p v-if="err(`parts.${p}.title`)" class="text-xs text-red-600">{{ err(`parts.${p}.title`) }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Notes box under the part (optional)</label>
                            <input v-model="part.notes_label" :disabled="!editable" maxlength="100" :class="input" placeholder="e.g. Additional Information (on Part A)" />
                        </div>
                    </div>
                    <p v-if="err(`parts.${p}.items`)" class="mt-2 text-sm text-red-600">{{ err(`parts.${p}.items`) }}</p>

                    <div class="mt-4 space-y-2">
                        <div v-for="(item, i) in part.items" :key="i" class="rounded-md border border-gray-200 p-3 dark:border-gray-700">
                            <div class="grid items-start gap-2 md:grid-cols-[2rem_1fr_13rem_auto]">
                                <span class="pt-2 text-xs font-medium text-gray-400">{{ String(i + 1).padStart(2, '0') }}</span>
                                <div>
                                    <input v-model="item.label" :disabled="!editable" maxlength="255" :class="[input, err(`parts.${p}.items.${i}.label`) ? bad : '']" placeholder="What is appraised, e.g. Time Management Skills" aria-label="Item" />
                                    <p v-if="err(`parts.${p}.items.${i}.label`)" class="text-xs text-red-600">{{ err(`parts.${p}.items.${i}.label`) }}</p>
                                </div>
                                <select :value="item.kind" :disabled="!editable" :class="input" aria-label="How it is scored" @change="setKind(item, $event.target.value)">
                                    <option v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</option>
                                </select>
                                <div v-if="editable" class="flex items-center">
                                    <button type="button" :class="iconButton" :disabled="i === 0" aria-label="Move up" @click="move(part.items, i, i - 1)"><ArrowUp :size="16" /></button>
                                    <button type="button" :class="iconButton" :disabled="i === part.items.length - 1" aria-label="Move down" @click="move(part.items, i, i + 1)"><ArrowDown :size="16" /></button>
                                    <button type="button" :class="iconButton" :disabled="part.items.length <= 1" aria-label="Remove item" @click="removeItem(p, i)"><Trash2 :size="16" /></button>
                                </div>
                            </div>

                            <!-- what each way of scoring needs -->
                            <div class="mt-2 grid gap-2 pl-0 md:grid-cols-[2rem_1fr] ">
                                <span />
                                <div>
                                    <p v-if="item.kind === 'grade'" class="text-xs text-gray-500 dark:text-gray-400">The appraiser ticks one grade. Worth {{ formatPoints(topGrade) }} points at the most.</p>

                                    <div v-else-if="item.kind === 'ratio'" class="grid gap-2 sm:grid-cols-3">
                                        <div>
                                            <label class="mb-0.5 block text-xs text-gray-600 dark:text-gray-300">Most points</label>
                                            <input v-model="item.max" :disabled="!editable" type="number" min="0" step="0.5" :class="[input, err(`parts.${p}.items.${i}.max`) ? bad : '']" />
                                            <p v-if="err(`parts.${p}.items.${i}.max`)" class="text-xs text-red-600">{{ err(`parts.${p}.items.${i}.max`) }}</p>
                                        </div>
                                        <div>
                                            <label class="mb-0.5 block text-xs text-gray-600 dark:text-gray-300">Better when</label>
                                            <select v-model="item.direction" :disabled="!editable" :class="input">
                                                <option value="higher">More is better (attendance)</option>
                                                <option value="lower">Less is better (late days)</option>
                                            </select>
                                            <p v-if="err(`parts.${p}.items.${i}.direction`)" class="text-xs text-red-600">{{ err(`parts.${p}.items.${i}.direction`) }}</p>
                                        </div>
                                        <div>
                                            <label class="mb-0.5 block text-xs text-gray-600 dark:text-gray-300">Counted in</label>
                                            <input v-model="item.unit" :disabled="!editable" maxlength="20" :class="input" placeholder="Days" />
                                        </div>
                                        <p class="text-xs text-gray-500 dark:text-gray-400 sm:col-span-3">
                                            The appraiser enters the count and the total it is out of.
                                            {{ item.direction === 'lower' ? 'None counted earns all the points; every day counted earns none.' : 'The points are the most points times the count over the total.' }}
                                        </p>
                                    </div>

                                    <div v-else class="grid gap-2 sm:grid-cols-3">
                                        <div>
                                            <label class="mb-0.5 block text-xs text-gray-600 dark:text-gray-300">Fewest points (below 0 = a deduction)</label>
                                            <input v-model="item.min" :disabled="!editable" type="number" max="0" step="0.5" :class="[input, err(`parts.${p}.items.${i}.min`) ? bad : '']" />
                                            <p v-if="err(`parts.${p}.items.${i}.min`)" class="text-xs text-red-600">{{ err(`parts.${p}.items.${i}.min`) }}</p>
                                        </div>
                                        <div>
                                            <label class="mb-0.5 block text-xs text-gray-600 dark:text-gray-300">Most points</label>
                                            <input v-model="item.max" :disabled="!editable" type="number" min="0" step="0.5" :class="[input, err(`parts.${p}.items.${i}.max`) ? bad : '']" />
                                            <p v-if="err(`parts.${p}.items.${i}.max`)" class="text-xs text-red-600">{{ err(`parts.${p}.items.${i}.max`) }}</p>
                                        </div>
                                        <p class="self-end text-xs text-gray-500 dark:text-gray-400">The appraiser writes the points, from {{ formatPoints(item.min) }} to {{ formatPoints(item.max) }}.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <button v-if="editable" type="button" :class="[addButton, 'mt-3']" @click="addItem(p)"><Plus :size="14" /> Add item</button>
                </section>

                <div v-if="editable" class="flex justify-start">
                    <button type="button" :class="addButton" :disabled="design.parts.length >= 10" @click="addPart"><Plus :size="14" /> Add part</button>
                </div>

                <!-- The total -->
                <div :class="['rounded-lg border p-4 text-sm', balanced ? 'border-green-200 bg-green-50 text-green-800 dark:border-green-900 dark:bg-green-900/20 dark:text-green-300' : 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900 dark:bg-amber-900/20 dark:text-amber-300']">
                    <strong>Total {{ formatPoints(sum) }} points</strong>
                    <template v-if="balanced"> — the form adds up to {{ total }}, so the final grade bands fit.</template>
                    <template v-else> — the parts must add up to {{ total }} ({{ sum > total ? `${formatPoints(sum - total)} too many` : `${formatPoints(total - sum)} short` }}).</template>
                    <p v-if="err('parts')" class="mt-1 text-red-600">{{ err('parts') }}</p>
                </div>

                <!-- Signatures -->
                <section :class="card">
                    <h3 :class="title">{{ 2 + design.parts.length }}. Signature lines</h3>
                    <div class="mt-3 grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-300">Recommended by (writes the ACR) *</label>
                            <input v-model="design.recommender_label" :disabled="!editable" maxlength="60" :class="[input, err('recommender_label') ? bad : '']" />
                            <p v-if="err('recommender_label')" class="text-xs text-red-600">{{ err('recommender_label') }}</p>
                        </div>
                    </div>
                    <p class="mb-2 mt-4 text-xs font-medium text-gray-600 dark:text-gray-300">Approved by (shown at the foot of the form)</p>
                    <div class="space-y-2">
                        <div v-for="(label, i) in design.approver_labels" :key="i" class="flex items-start gap-2">
                            <div class="w-full sm:w-80">
                                <input v-model="design.approver_labels[i]" :disabled="!editable" maxlength="60" :class="[input, err(`approver_labels.${i}`) ? bad : '']" placeholder="e.g. Director" aria-label="Signature line" />
                                <p v-if="err(`approver_labels.${i}`)" class="text-xs text-red-600">{{ err(`approver_labels.${i}`) }}</p>
                            </div>
                            <button v-if="editable" type="button" :class="iconButton" aria-label="Remove signature line" @click="removeApprover(i)"><Trash2 :size="16" /></button>
                        </div>
                    </div>
                    <button v-if="editable" type="button" :class="[addButton, 'mt-3']" :disabled="design.approver_labels.length >= 6" @click="addApprover"><Plus :size="14" /> Add signature line</button>
                </section>

                <div v-if="editable" class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 bg-white/95 px-4 py-3 backdrop-blur dark:border-gray-700 dark:bg-gray-800/95 sm:mx-0 sm:rounded-lg sm:border">
                    <button type="button" class="inline-flex items-center gap-1 text-xs font-medium text-gray-500 hover:text-gray-800 dark:hover:text-gray-200" @click="useDefault"><RotateCcw :size="14" /> Start again from the paper form</button>
                    <div class="flex items-center gap-3">
                        <p v-if="design.processing" class="text-sm text-gray-500">Saving…</p>
                        <Link :href="route('acr-templates.index')"><SecondaryButton type="button">Cancel</SecondaryButton></Link>
                        <PrimaryButton :disabled="design.processing || !balanced">Save form</PrimaryButton>
                    </div>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
