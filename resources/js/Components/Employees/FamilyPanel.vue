<script setup>
/**
 * "Family & Nominee Information" of an employee's Personal Information tab, laid out like the mock-up: a
 * list of who (Father, Mother, Spouse, Children, Nominee) on the left, and the details of the one chosen on
 * the right.
 *
 * Children can be several people, so each group lists everyone in it. A nominee is a flag on a family member
 * (with a share), so the Nominee group gathers those flagged from any relation. Father and Mother fall back to
 * the names on the employee's profile when no family row says more. A member's NID is shown only to a role
 * that may see identification numbers (`canIdentification`); the page never receives it otherwise.
 */
import { computed, ref } from 'vue';
import { BadgeCheck, Baby, Heart, Lock, User, Users } from 'lucide-vue-next';

const props = defineProps({
    // [{ id, relation, name, occupation, mobile, nid_no, date_of_birth, is_nominee, nominee_share }]
    family: { type: Array, default: () => [] },
    // The names on the employee's profile, used when there is no Father / Mother row.
    fatherName: { type: String, default: null },
    motherName: { type: String, default: null },
    canIdentification: { type: Boolean, default: false },
});

const label = (value) => (value ? value.charAt(0).toUpperCase() + value.slice(1) : null);
const dash = (value) => (value === null || value === undefined || value === '' ? '—' : value);

// A parent known only by the name on the profile: no occupation, mobile or NID to show.
const fromProfile = (relation, name) => ({
    id: `profile-${relation}`,
    relation,
    name,
    occupation: null,
    mobile: null,
    nid_no: null,
    date_of_birth: null,
    is_nominee: false,
    nominee_share: null,
    profileOnly: true,
});

const groups = computed(() => {
    const of = (relation) => props.family.filter((member) => member.relation === relation);
    const withProfile = (relation, name) => {
        const members = of(relation);
        return members.length || !name ? members : [fromProfile(relation, name)];
    };

    const list = [
        { key: 'father', name: 'Father', icon: User, members: withProfile('father', props.fatherName) },
        { key: 'mother', name: 'Mother', icon: User, members: withProfile('mother', props.motherName) },
        { key: 'spouse', name: 'Spouse', icon: Heart, members: of('spouse') },
        { key: 'child', name: 'Children', icon: Baby, members: of('child') },
        { key: 'nominee', name: 'Nominee', icon: BadgeCheck, members: props.family.filter((member) => member.is_nominee), showRelation: true },
    ];

    // "Other" relations have no place in the mock-up's list; they get one only when there is someone in it.
    const others = of('other');
    if (others.length) {
        list.splice(4, 0, { key: 'other', name: 'Others', icon: Users, members: others, showRelation: true });
    }

    return list;
});

// Opens on the first group that has someone in it.
const chosen = ref(null);
const current = computed(() => groups.value.find((group) => group.key === chosen.value) ?? groups.value.find((group) => group.members.length) ?? groups.value[0]);

const fields = (member, group) => {
    const rows = [['Name', member.name]];
    if (group.showRelation) rows.push(['Relation', label(member.relation)]);
    rows.push(['Occupation', member.occupation], ['Mobile Number', member.mobile]);
    rows.push(['NID Number', props.canIdentification ? member.nid_no : 'Restricted']);
    rows.push(['Date of Birth', member.date_of_birth]);
    if (member.is_nominee) rows.push(['Nominee', member.nominee_share ? `Yes (${Number(member.nominee_share)}%)` : 'Yes']);
    return rows;
};

const hasAnyone = computed(() => groups.value.some((group) => group.members.length));

const labelClass = 'text-xs text-gray-500 dark:text-gray-400';
const valueClass = 'text-sm font-medium text-gray-900 dark:text-gray-100 break-words';
</script>

<template>
    <p v-if="!hasAnyone" class="text-sm text-gray-500 dark:text-gray-400">No family member is recorded for this employee.</p>

    <div v-else class="grid gap-4 md:grid-cols-[11rem_minmax(0,1fr)]">
        <!-- Who: a column on wide screens, a row that scrolls on narrow ones -->
        <div class="flex gap-1 overflow-x-auto md:flex-col" role="tablist" aria-label="Family and nominee">
            <button
                v-for="group in groups"
                :key="group.key"
                type="button"
                role="tab"
                :aria-selected="current.key === group.key"
                :class="[
                    'flex shrink-0 items-center gap-2 rounded-md border px-3 py-2 text-left text-sm transition-colors',
                    current.key === group.key
                        ? 'border-indigo-200 bg-indigo-50 font-medium text-indigo-700 dark:border-indigo-800 dark:bg-indigo-900/30 dark:text-indigo-300'
                        : 'border-transparent text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-gray-700/40',
                    group.members.length ? '' : 'opacity-50',
                ]"
                @click="chosen = group.key"
            >
                <component :is="group.icon" :size="16" class="shrink-0" />
                <span class="flex-1">{{ group.name }}</span>
                <span v-if="group.members.length" class="rounded-full bg-white px-1.5 text-xs text-gray-600 dark:bg-gray-700 dark:text-gray-300">{{ group.members.length }}</span>
            </button>
        </div>

        <!-- The chosen group, everyone in it -->
        <div class="min-w-0">
            <p v-if="!current.members.length" class="rounded-md border border-dashed border-gray-200 p-4 text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
                <template v-if="current.key === 'nominee'">No nominee is named for this employee.</template>
                <template v-else>No {{ current.name.toLowerCase() }} is recorded for this employee.</template>
            </p>

            <div v-else class="space-y-3">
                <dl
                    v-for="member in current.members"
                    :key="member.id"
                    class="grid gap-x-8 gap-y-2.5 rounded-md border border-gray-200 p-4 sm:grid-cols-2 dark:border-gray-700"
                >
                    <div v-for="[name, value] in fields(member, current)" :key="name" class="grid grid-cols-[8rem_1fr] gap-2">
                        <dt :class="labelClass">{{ name }}</dt>
                        <dd :class="valueClass">
                            <span v-if="name === 'NID Number' && !canIdentification" class="inline-flex items-center gap-1 text-gray-400"><Lock :size="12" /> Restricted</span>
                            <template v-else>{{ dash(value) }}</template>
                        </dd>
                    </div>
                </dl>
            </div>
        </div>
    </div>
</template>
