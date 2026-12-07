<script setup>
/**
 * One ACR laid out like the company's paper form (docs/04. GENERAL_NON_PROD_HO.PDF): the period, the personal and
 * official information, each part of the evaluation, the totals and final grade, the department head's comments and
 * recommendations, the board's decision and the signature lines.
 *
 * The form itself (grade scale, parts, items) is the copy the ACR keeps (`acr.form`), so any template's design shows
 * the same way. A part made only of grade items is the grid of grade boxes (Part A); any other part is the table of
 * value, most points, notes and points (Part B).
 *
 * With `form` (an Inertia form) it is filled in; without, it shows what was entered. The sums are worked out as the
 * appraiser types (composables/acrScore.js); the server works them out again on save.
 */
import { computed } from 'vue';
import { Lock } from 'lucide-vue-next';
import { formatPoints, itemMax, itemMin, maxLabel, scoreForm } from '@/composables/acrScore';

const props = defineProps({
    acr: { type: Object, required: true },
    // The Inertia form being filled in, or null to show the ACR as it is.
    form: { type: Object, default: null },
    // Plain black on white, for paper.
    print: { type: Boolean, default: false },
});

const editable = computed(() => props.form !== null);
const scale = computed(() => props.acr.form.grade_scale ?? []);
const parts = computed(() => props.acr.form.parts ?? []);
const entries = computed(() => (editable.value ? props.form.scores : props.acr.entries) ?? {});
const score = computed(() => scoreForm(props.acr.form, entries.value));
const complete = computed(() => score.value.missing.length === 0);

const entry = (key) => entries.value[key] ?? {};
const gradeOnly = (part) => part.items.every((item) => item.kind === 'grade');
const err = (path) => (editable.value ? props.form.errors[path] : null);
const itemError = (key) => err(`scores.${key}`) ?? err(`scores.${key}.grade`) ?? err(`scores.${key}.value`) ?? err(`scores.${key}.out_of`) ?? err(`scores.${key}.points`) ?? err(`scores.${key}.note`);

const toggleGrade = (key, letter) => {
    const row = props.form.scores[key];
    row.grade = row.grade === letter ? '' : letter;
    props.form.clearErrors(`scores.${key}`, `scores.${key}.grade`);
};

const dash = (v) => (v === null || v === undefined || v === '' ? '—' : v);
const money = (v) => (v === null || v === undefined || v === '' ? '—' : Number(v).toLocaleString('en-US', { maximumFractionDigits: 2 }));
const yesNo = (v) => (v === true ? 'Yes' : v === false ? 'No' : '—');
const partNote = (key) => (editable.value ? props.form.part_notes[key] : props.acr.part_notes?.[key]);
const value = (key) => (editable.value ? props.form[key] : props.acr[key]);

const e = computed(() => props.acr.employee ?? {});
const personalLeft = computed(() => [
    ['Code No', e.value.code],
    ['Name', e.value.name],
    ['Designation', e.value.designation],
    ['Dept / Section', [e.value.department, e.value.section].filter(Boolean).join(' / ') || null],
    ['Education (Last)', e.value.education],
    ['Other Specialization', e.value.specialization],
]);
const personalRight = computed(() => [
    ['Unit Name', e.value.unit],
    ['Date of Birth', e.value.date_of_birth],
    ['Age', e.value.age],
    ['Date of Join', e.value.joining_date],
    ['Service Age', e.value.service_age],
    ['Total Job Exp', e.value.total_experience],
]);

const gradeLegend = computed(() => scale.value.map((g) => `${g.letter}. ${g.label} (${formatPoints(g.points)})`).join(' | '));

// ----- looks ---------------------------------------------------------------------------------
const line = computed(() => (props.print ? 'border-gray-400' : 'border-gray-300 dark:border-gray-600'));
const band = computed(() => (props.print ? 'bg-gray-200 text-gray-900' : 'bg-gray-100 text-gray-900 dark:bg-gray-700/70 dark:text-gray-100'));
const cell = computed(() => `border ${line.value} px-2 py-1.5 align-middle`);
const labelCell = computed(() => `${cell.value} w-40 text-xs text-gray-600 ${props.print ? '' : 'dark:text-gray-300'}`);
const valueCell = computed(() => `${cell.value} text-sm font-medium text-gray-900 ${props.print ? '' : 'dark:text-gray-100'} break-words`);
const input =
    'block w-full rounded border-gray-300 px-2 py-1 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:[color-scheme:dark]';
const inputBad = 'border-red-500 dark:border-red-500';
</script>

<template>
    <div :class="['text-gray-900', print ? 'bg-white' : 'dark:text-gray-100']">
        <!-- Heading: the period on the left, the company and the form on the right of it -->
        <div class="mb-4 grid items-start gap-4 sm:grid-cols-[14rem_1fr_14rem]">
            <table class="w-full border-collapse text-sm">
                <tbody>
                    <tr><td :class="labelCell">Period From</td><td :class="valueCell">{{ acr.period.from }}</td></tr>
                    <tr><td :class="labelCell">Period To</td><td :class="valueCell">{{ acr.period.to }}</td></tr>
                </tbody>
            </table>
            <div class="text-center">
                <p class="text-xl font-semibold">{{ acr.company }}</p>
                <p class="text-base">Performance Appraisal Form</p>
                <p class="mt-0.5 text-sm font-bold">{{ acr.form.name }}</p>
            </div>
            <div class="hidden sm:block" />
        </div>

        <!-- Personal information -->
        <h3 :class="['px-2 py-1.5 text-sm font-bold', band]">Personal information</h3>
        <div class="mt-2 grid gap-x-10 gap-y-0 md:grid-cols-2">
            <table class="w-full border-collapse"><tbody>
                <tr v-for="[name, val] in personalLeft" :key="name"><td :class="labelCell">{{ name }}</td><td :class="valueCell">{{ dash(val) }}</td></tr>
            </tbody></table>
            <table class="w-full border-collapse"><tbody>
                <tr v-for="[name, val] in personalRight" :key="name"><td :class="labelCell">{{ name }}</td><td :class="valueCell">{{ dash(val) }}</td></tr>
            </tbody></table>
        </div>
        <p v-if="!print && !acr.submitted" class="mt-1 text-xs text-gray-500 dark:text-gray-400">
            From the personal file, as on {{ e.as_of }}. It is kept as it is once the ACR is recommended.
        </p>

        <!-- Official information -->
        <h3 :class="['mt-5 px-2 py-1.5 text-sm font-bold', band]">Official information</h3>
        <div class="mt-2 grid gap-x-10 md:grid-cols-2">
            <table class="w-full border-collapse"><tbody>
                <tr><td :class="labelCell">Last Promotion Date</td><td :class="valueCell">{{ dash(e.last_promotion_date) }}</td></tr>
                <tr>
                    <td :class="labelCell">Last Increment Date</td>
                    <td :class="valueCell">
                        <span v-if="!acr.official" class="inline-flex items-center gap-1 text-xs font-normal text-gray-400"><Lock :size="12" /> Restricted</span>
                        <input v-else-if="editable" v-model="form.last_increment_date" type="date" :class="[input, err('last_increment_date') ? inputBad : '']" aria-label="Last increment date" />
                        <template v-else>{{ dash(acr.official.last_increment_date ? acr.official.last_increment_date.split('-').reverse().join('-') : '') }}</template>
                        <p v-if="err('last_increment_date')" class="mt-0.5 text-xs font-normal text-red-600">{{ err('last_increment_date') }}</p>
                    </td>
                </tr>
            </tbody></table>
            <table class="w-full border-collapse"><tbody>
                <tr v-for="[name, key] in [['Last Increment Amount', 'last_increment_amount'], ['Current Gross', 'current_gross']]" :key="key">
                    <td :class="labelCell">{{ name }}</td>
                    <td :class="valueCell">
                        <span v-if="!acr.official" class="inline-flex items-center gap-1 text-xs font-normal text-gray-400"><Lock :size="12" /> Restricted</span>
                        <input v-else-if="editable" v-model="form[key]" type="number" min="0" step="0.01" :class="[input, err(key) ? inputBad : '']" :aria-label="name" />
                        <template v-else>{{ money(acr.official[key]) }}</template>
                        <p v-if="err(key)" class="mt-0.5 text-xs font-normal text-red-600">{{ err(key) }}</p>
                    </td>
                </tr>
            </tbody></table>
        </div>
        <p v-if="editable && !acr.official" class="mt-1 text-xs text-gray-500 dark:text-gray-400">Increment and gross salary are filled in by someone allowed to see salary.</p>

        <!-- Evaluation -->
        <h3 :class="['mt-5 px-2 py-1.5 text-center text-sm font-bold', band]">Evaluation information</h3>
        <p class="mt-2 text-sm">Grades : {{ gradeLegend }}</p>

        <template v-for="part in parts" :key="part.key">
            <div class="mt-4 overflow-x-auto">
                <!-- A part of grade boxes (Part A) -->
                <table v-if="gradeOnly(part)" class="w-full min-w-[40rem] border-collapse text-sm">
                    <thead>
                        <tr>
                            <th :class="[cell, 'text-left font-bold']">{{ part.key }}. {{ part.title }} (Total Points {{ formatPoints(score.parts[part.key]?.max) }})</th>
                            <th v-for="g in scale" :key="g.letter" :class="[cell, 'w-12 text-center font-bold']" :title="`${g.label} (${formatPoints(g.points)})`">{{ g.letter }}</th>
                            <th :class="[cell, 'w-16 text-center font-bold']">Point</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(item, i) in part.items" :key="item.key" :class="itemError(item.key) ? 'bg-red-50 dark:bg-red-900/20' : ''">
                            <td :class="cell">
                                {{ String(i + 1).padStart(2, '0') }}. {{ item.label }}
                                <p v-if="itemError(item.key)" class="text-xs text-red-600 dark:text-red-400">{{ itemError(item.key) }}</p>
                            </td>
                            <td v-for="g in scale" :key="g.letter" :class="[cell, 'text-center']">
                                <button
                                    v-if="editable"
                                    type="button"
                                    role="radio"
                                    :aria-checked="form.scores[item.key].grade === g.letter"
                                    :aria-label="`${item.label}: ${g.letter}. ${g.label}`"
                                    :class="[
                                        'mx-auto flex h-6 w-6 items-center justify-center rounded border text-sm font-bold transition',
                                        form.scores[item.key].grade === g.letter
                                            ? 'border-indigo-600 bg-indigo-600 text-white'
                                            : 'border-gray-300 text-transparent hover:border-indigo-400 dark:border-gray-500',
                                    ]"
                                    @click="toggleGrade(item.key, g.letter)"
                                >✓</button>
                                <span v-else-if="entry(item.key).grade === g.letter" class="font-bold" :aria-label="`${g.letter}. ${g.label}`">✓</span>
                            </td>
                            <td :class="[cell, 'text-center font-semibold']">{{ formatPoints(score.items[item.key]) }}</td>
                        </tr>
                        <tr :class="band">
                            <td :class="[cell, 'font-bold']" :colspan="scale.length + 1">Sub Total of Part {{ part.key }}</td>
                            <td :class="[cell, 'text-center font-bold']">{{ formatPoints(score.parts[part.key]?.points) }}</td>
                        </tr>
                    </tbody>
                </table>

                <!-- Any other part (Part B): what was counted or given, the most points, notes and the points -->
                <table v-else class="w-full min-w-[44rem] border-collapse text-sm">
                    <thead>
                        <tr>
                            <th :class="[cell, 'text-left font-bold']">{{ part.key }}. {{ part.title }} (Total Points {{ formatPoints(score.parts[part.key]?.max) }})</th>
                            <th :class="[cell, 'w-56 text-center font-bold']">Value</th>
                            <th :class="[cell, 'w-20 text-center font-bold']">Max Point</th>
                            <th :class="[cell, 'text-left font-bold']">Notes</th>
                            <th :class="[cell, 'w-16 text-center font-bold']">Point</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(item, i) in part.items" :key="item.key" :class="itemError(item.key) ? 'bg-red-50 dark:bg-red-900/20' : ''">
                            <td :class="cell">
                                {{ String(i + 1).padStart(2, '0') }}. {{ item.label }}
                                <span v-if="item.kind === 'ratio'" class="block text-xs text-gray-500 dark:text-gray-400">
                                    {{ item.direction === 'lower' ? 'Fewer is better' : 'More is better' }}
                                </span>
                                <p v-if="itemError(item.key)" class="text-xs text-red-600 dark:text-red-400">{{ itemError(item.key) }}</p>
                            </td>
                            <td :class="[cell, 'text-center']">
                                <!-- a count out of a total -->
                                <template v-if="item.kind === 'ratio'">
                                    <div v-if="editable" class="flex items-center gap-1">
                                        <input v-model="form.scores[item.key].value" type="number" min="0" step="0.5" :class="[input, 'w-20']" :aria-label="`${item.label}: count`" />
                                        <span class="whitespace-nowrap text-xs text-gray-500">out of</span>
                                        <input v-model="form.scores[item.key].out_of" type="number" min="0" step="0.5" :class="[input, 'w-20']" :aria-label="`${item.label}: out of`" />
                                        <span class="text-xs text-gray-500">{{ item.unit }}</span>
                                    </div>
                                    <template v-else-if="entry(item.key).value !== null && entry(item.key).value !== undefined">
                                        {{ formatPoints(entry(item.key).value) }} <span class="text-xs text-gray-500">out of</span> {{ formatPoints(entry(item.key).out_of) }} {{ item.unit }}
                                    </template>
                                    <template v-else>—</template>
                                </template>
                                <!-- written points -->
                                <template v-else-if="item.kind === 'points'">
                                    <input
                                        v-if="editable"
                                        v-model="form.scores[item.key].points"
                                        type="number"
                                        :min="itemMin(item, scale)"
                                        :max="itemMax(item, scale)"
                                        step="0.5"
                                        :class="[input, 'mx-auto w-24 text-center']"
                                        :aria-label="`${item.label}: points`"
                                    />
                                    <template v-else>{{ formatPoints(entry(item.key).points) }}</template>
                                </template>
                                <!-- a grade inside a mixed part -->
                                <template v-else>
                                    <div v-if="editable" class="flex justify-center gap-1">
                                        <button
                                            v-for="g in scale"
                                            :key="g.letter"
                                            type="button"
                                            :aria-pressed="form.scores[item.key].grade === g.letter"
                                            :title="`${g.label} (${formatPoints(g.points)})`"
                                            :class="['h-6 w-6 rounded border text-xs font-bold', form.scores[item.key].grade === g.letter ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-300 dark:border-gray-500']"
                                            @click="toggleGrade(item.key, g.letter)"
                                        >{{ g.letter }}</button>
                                    </div>
                                    <template v-else>{{ dash(entry(item.key).grade) }}</template>
                                </template>
                            </td>
                            <td :class="[cell, 'text-center']">{{ maxLabel(item, scale) }}</td>
                            <td :class="cell">
                                <input v-if="editable" v-model="form.scores[item.key].note" type="text" maxlength="500" :class="input" :aria-label="`${item.label}: notes`" />
                                <template v-else>{{ entry(item.key).note ?? '' }}</template>
                            </td>
                            <td :class="[cell, 'text-center font-semibold']">{{ formatPoints(score.items[item.key]) }}</td>
                        </tr>
                        <tr :class="band">
                            <td :class="[cell, 'font-bold']" colspan="4">Sub Total of Part {{ part.key }}</td>
                            <td :class="[cell, 'text-center font-bold']">{{ formatPoints(score.parts[part.key]?.points) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- "Additional Information (on Part A)" -->
            <div v-if="part.notes_label" :class="['border border-t-0 p-2', line]">
                <label :for="`part-notes-${part.key}`" class="text-sm">{{ part.notes_label }} :</label>
                <textarea
                    v-if="editable"
                    :id="`part-notes-${part.key}`"
                    v-model="form.part_notes[part.key]"
                    rows="4"
                    maxlength="2000"
                    :class="[input, 'mt-1']"
                />
                <p v-else class="mt-1 min-h-[3rem] whitespace-pre-line text-sm">{{ partNote(part.key) }}</p>
            </div>
        </template>

        <!-- Grand total and final grade -->
        <table class="mt-4 w-full border-collapse text-sm">
            <tbody>
                <tr :class="band">
                    <td :class="[cell, 'font-bold']">Grand Total ({{ parts.map((p) => p.key).join(' + ') }})</td>
                    <td :class="[cell, 'w-28 text-center text-base font-bold']">{{ formatPoints(score.total) }} <span class="text-xs font-normal">/ {{ formatPoints(score.max) }}</span></td>
                    <td :class="[cell, 'font-bold']">Final Grade</td>
                    <td :class="[cell, 'w-48 text-center text-base font-bold']">{{ complete ? dash(score.grade) : '—' }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="!complete && !print" class="mt-1 text-xs text-amber-700 dark:text-amber-400">
            {{ score.missing.length }} {{ score.missing.length === 1 ? 'item is' : 'items are' }} not scored yet, so the final grade is not given. The total so far counts only what is scored.
        </p>

        <!-- Comments (Department Head) -->
        <h3 :class="['mt-5 border px-2 py-1.5 text-sm font-bold', line, band]">Comments ({{ acr.form.recommender_label }})</h3>
        <div :class="['border border-t-0 p-2', line]">
            <textarea v-if="editable" v-model="form.comments" rows="5" maxlength="5000" :class="input" :aria-label="`Comments (${acr.form.recommender_label})`" />
            <p v-else class="min-h-[5rem] whitespace-pre-line text-sm">{{ acr.comments }}</p>
            <p v-if="err('comments')" class="mt-1 text-xs text-red-600">{{ err('comments') }}</p>
        </div>

        <!-- Recommendations -->
        <table class="mt-3 w-full border-collapse text-sm">
            <tbody>
                <tr v-for="[name, flag, proposed, proposedLabel] in [['Recommendation for Promotion', 'recommend_promotion', 'proposed_promotion', 'Proposed Promotion'], ['Recommendation for Increment', 'recommend_increment', 'proposed_increment', 'Proposed Increment']]" :key="flag">
                    <td :class="[cell, 'w-60']">{{ name }}</td>
                    <td :class="[cell, 'w-40 text-center']">
                        <div v-if="editable" class="flex justify-center gap-2" role="radiogroup" :aria-label="name">
                            <button
                                v-for="[label, val] in [['YES', true], ['NO', false]]"
                                :key="label"
                                type="button"
                                role="radio"
                                :aria-checked="form[flag] === val"
                                :class="['rounded border px-3 py-0.5 text-xs font-bold', form[flag] === val ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-300 dark:border-gray-500']"
                                @click="form[flag] = form[flag] === val ? null : val; form.clearErrors(flag)"
                            >{{ label }}</button>
                        </div>
                        <span v-else class="font-semibold">{{ yesNo(acr[flag]) }}</span>
                        <p v-if="err(flag)" class="mt-0.5 text-xs text-red-600">{{ err(flag) }}</p>
                    </td>
                    <td :class="[cell, 'w-40']">{{ proposedLabel }}</td>
                    <td :class="cell">
                        <template v-if="editable">
                            <input v-model="form[proposed]" type="text" maxlength="255" :disabled="form[flag] !== true" :class="[input, err(proposed) ? inputBad : '', 'disabled:opacity-50']" :aria-label="proposedLabel" :placeholder="form[flag] === true ? (flag === 'recommend_promotion' ? 'e.g. Senior Executive' : 'e.g. 10% or 2,500') : ''" />
                            <p v-if="err(proposed)" class="mt-0.5 text-xs text-red-600">{{ err(proposed) }}</p>
                        </template>
                        <template v-else>{{ value(proposed) ?? '' }}</template>
                    </td>
                </tr>
            </tbody>
        </table>

        <!-- Recommended by -->
        <div class="mt-6 text-center text-sm font-bold">Recommended By</div>
        <div class="mt-6 w-56">
            <p class="min-h-[1.25rem] text-sm">{{ acr.submitted ? `${acr.submitted.by ?? ''}, ${acr.submitted.at}` : '' }}</p>
            <div :class="['border-t', line]" />
            <p class="mt-1 text-center text-sm">{{ acr.form.recommender_label }}</p>
        </div>

        <!-- Board's decision -->
        <h3 :class="['mt-6 border px-2 py-1.5 text-sm font-bold', line]">Board's Decision</h3>
        <div :class="['border border-t-0 p-2', line]">
            <p class="min-h-[5rem] whitespace-pre-line text-sm">{{ acr.board_decision }}</p>
            <p v-if="acr.decided" class="text-xs text-gray-500">Recorded by {{ acr.decided.by }}, {{ acr.decided.at }}</p>
        </div>

        <!-- Approved by -->
        <template v-if="acr.form.approver_labels?.length">
            <div class="mt-6 text-center text-sm font-bold">Approved By</div>
            <div class="mt-10 grid gap-6" :style="{ gridTemplateColumns: `repeat(${acr.form.approver_labels.length}, minmax(0, 1fr))` }">
                <div v-for="(label, i) in acr.form.approver_labels" :key="i">
                    <div :class="['border-t', line]" />
                    <p class="mt-1 text-center text-sm">{{ label }}</p>
                </div>
            </div>
        </template>
    </div>
</template>
