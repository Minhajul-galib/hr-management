<script setup>
/**
 * "Level set", opened from the Designations page.
 *
 * Every designation is ranked into one level: 1st, 2nd, 3rd ... The levels are the company's own
 * (the name can be anything: "1st Level", "Top Management", "Senior Staff"), and their ORDER is what
 * makes one 1st and the next 2nd, set by dragging a level by its handle.
 *
 * A designation is in only ONE level, so it is a chip that lives in one box: dragging it into another
 * level moves it, and dragging it back to "No level yet" clears it. Inside a level the chips keep the
 * master list's serial order, so a drag inside the same level saves nothing.
 *
 * Every drag saves straight away: a designation (designations.level.assign) or the order of the
 * levels (designations.levels.reorder).
 */
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import draggable from 'vuedraggable';
import { accentOf } from '@/composables/boardAccents';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import { ArrowLeft, GripVertical, Pencil, Plus, Search, Tags, Trash2, X } from 'lucide-vue-next';
import { useSweetAlert } from '@/composables/useSweetAlert';

const props = defineProps({
    // 1st first: [{ id, name, position, color, designations: [{ id, code, title, serial, is_active }] }]
    levels: { type: Array, required: true },
    // The designations in no level yet, in the master list's order, same shape as a level's designations.
    unassigned: { type: Array, default: () => [] },
    // What this person may do with designations, which covers levels: { create, edit, delete }.
    can: { type: Object, default: () => ({}) },
});

const accent = (level) => accentOf(level.color);

const inputClass =
    'block w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100';

const escapeHtml = (value) =>
    String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

// 1 -> 1st, 2 -> 2nd, 3 -> 3rd, 4 -> 4th ... 11 -> 11th, 21 -> 21st.
const ordinal = (n) => {
    const suffixes = ['th', 'st', 'nd', 'rd'];
    const v = n % 100;
    return `${n}${suffixes[(v - 20) % 10] || suffixes[v] || suffixes[0]}`;
};

// ----- the boards -------------------------------------------------------------------
//
// Dragging changes these local copies first, so the page answers the mouse at once; what moved is
// then saved. While a save is in flight the copies are left alone, otherwise the answer coming back
// would undo a drag made in the meantime.

const cloneLevels = (levels) => levels.map((l) => ({ ...l, designations: l.designations.map((d) => ({ ...d })) }));

const boards = ref(cloneLevels(props.levels));
const pool = ref(props.unassigned.map((d) => ({ ...d })));
const saving = ref(0);

watch(
    () => [props.levels, props.unassigned],
    ([levels, unassigned]) => {
        if (saving.value > 0) return;
        boards.value = cloneLevels(levels);
        pool.value = unassigned.map((d) => ({ ...d }));
    },
);

const placed = computed(() => boards.value.reduce((total, level) => total + level.designations.length, 0));
const total = computed(() => pool.value.length + placed.value);

// A level keeps the master list's order (serial, then code), wherever a chip was dropped in it.
const inOrder = (designations) =>
    [...designations].sort(
        (a, b) => a.serial - b.serial || String(a.code).localeCompare(String(b.code), undefined, { numeric: true }),
    );

// Each drag is its own request. Inertia cancels an in-flight sync visit when the next one starts,
// which would drop a save made while another is still going, so they are all async.
const send = (method, url, data) => {
    router[method](url, data, {
        preserveScroll: true,
        preserveState: true,
        async: true,
        only: ['levels', 'unassigned'],
        onStart: () => (saving.value += 1),
        onFinish: () => (saving.value -= 1),
        // The server would not take it: go back to what is really saved.
        onError: () => router.reload({ only: ['levels', 'unassigned'] }),
    });
};

const assign = (designation, levelId) =>
    send('put', route('designations.level.assign', { designation: designation.id }), { designation_level_id: levelId });

/**
 * A drag finished. Only the list that RECEIVED the chip saves it - it is the one that knows the new
 * level - so a move between two boxes is one request, and a reorder inside one box is none.
 */
const onPoolChange = (event) => {
    pool.value = inOrder(pool.value);
    if (event.added) assign(event.added.element, null);
};

const onLevelChange = (event, level) => {
    level.designations = inOrder(level.designations);
    if (event.added) assign(event.added.element, level.id);
};

const clearLevel = (level, designation) => {
    level.designations = level.designations.filter((d) => d.id !== designation.id);
    pool.value = inOrder([...pool.value, designation]);
    assign(designation, null);
};

// A level was dragged to a new place: the whole order is sent, 1st first.
const onReorder = (event) => {
    if (!event.moved) return;
    send('put', route('designations.levels.reorder'), { level_ids: boards.value.map((l) => l.id) });
};

// ----- the "no level yet" list ---------------------------------------------------------

const search = ref('');

// The search hides chips rather than making a shorter list of them, so the list being dragged is
// always the real one.
const matches = (designation) => {
    const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
    if (!words.length) return true;
    const haystack = `${designation.code} ${designation.title}`.toLowerCase();
    return words.every((w) => haystack.includes(w));
};

const matchCount = computed(() => pool.value.filter(matches).length);

// ----- add / rename ------------------------------------------------------------------

// `editing` is the level being renamed, or { id: null } for a new one.
const editing = ref(null);
const form = ref(null);

const openEdit = (level) => {
    editing.value = level;
    form.value = useForm({ name: level.name });
};

const openCreate = () => openEdit({ id: null, name: '' });

const close = () => {
    editing.value = null;
};

const submit = () => {
    const options = { preserveScroll: true, onSuccess: close };
    if (editing.value.id) form.value.put(route('designations.levels.update', { level: editing.value.id }), options);
    else form.value.post(route('designations.levels.store'), options);
};

// ----- delete -------------------------------------------------------------------------

const remove = async (level) => {
    const { showDeleteConfirm } = useSweetAlert();
    const held = level.designations.length;
    const note = held
        ? `<br>Its <b>${held}</b> designation${held === 1 ? '' : 's'} stay in the master list, with no level yet.`
        : '';

    const result = await showDeleteConfirm(`Delete the level "<b>${escapeHtml(level.name)}</b>"?${note}`);
    if (!result.isConfirmed) return;

    router.delete(route('designations.levels.destroy', { level: level.id }), { preserveScroll: true });
};
</script>

<template>
    <Head title="Level Set" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-100 leading-tight">Level Set</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        Every designation sits in one level: 1st, 2nd, 3rd ... Drag a designation into a level, and drag a level by
                        its handle to change which is 1st. A level can be named anything.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2 sm:shrink-0">
                    <PrimaryButton v-if="can.create" type="button" @click="openCreate">
                        <Plus :size="16" class="mr-1.5" />
                        Add Level
                    </PrimaryButton>
                    <Link
                        :href="route('designations.category-set')"
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm transition duration-150 ease-in-out hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <Tags :size="16" class="mr-1.5" />
                        Categories set
                    </Link>
                    <Link
                        :href="route('designations.index')"
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm transition duration-150 ease-in-out hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <ArrowLeft :size="16" class="mr-1.5" />
                        Back to Designations
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="px-4 sm:px-6 lg:px-8">
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-[22rem_minmax(0,1fr)]">
                    <!-- The designations in no level yet. On wide screens this box is exactly as tall as the levels
                         beside it (never under the screen's height), and the list inside scrolls. Its own content
                         does not set the height: the inner wrapper is laid over the box. -->
                    <section class="bg-white shadow-sm dark:bg-gray-800 sm:rounded-lg lg:relative lg:min-h-[max(34rem,calc(100vh_-_13rem))] lg:overflow-hidden">
                      <div class="flex flex-col lg:absolute lg:inset-0">
                        <div class="shrink-0 border-b border-gray-200 p-4 dark:border-gray-700">
                            <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">No level yet</h3>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                <template v-if="search">{{ matchCount }} of {{ pool.length }} shown</template>
                                <template v-else>{{ pool.length }} of {{ total }} designations</template>
                                · drag one into a level on the right.
                            </p>
                            <div class="relative mt-3">
                                <Search :size="16" class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                                <input v-model="search" type="text" placeholder="Search by code or title..." :class="[inputClass, 'pl-9 pr-8']" autocomplete="off" />
                                <button
                                    v-if="search"
                                    type="button"
                                    class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-gray-300"
                                    aria-label="Clear search"
                                    @click="search = ''"
                                >
                                    <X :size="16" />
                                </button>
                            </div>
                        </div>

                        <draggable
                            v-model="pool"
                            :group="{ name: 'designations', pull: true, put: can.edit }"
                            :disabled="!can.edit"
                            item-key="id"
                            class="max-h-[34rem] min-h-0 flex-1 space-y-2 overflow-y-auto p-4 lg:max-h-none"
                            @change="onPoolChange"
                        >
                            <template #item="{ element }">
                                <div
                                    v-show="matches(element)"
                                    :class="[
                                        'flex items-center gap-2 rounded-md border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-700 dark:bg-gray-900/40',
                                        can.edit ? 'cursor-grab hover:border-indigo-300 active:cursor-grabbing dark:hover:border-indigo-700' : '',
                                    ]"
                                >
                                    <GripVertical v-if="can.edit" :size="15" class="shrink-0 text-gray-400" />
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-medium text-gray-900 dark:text-gray-100" :title="element.title">
                                            {{ element.title }}
                                            <span v-if="!element.is_active" class="text-xs font-normal text-gray-400">(inactive)</span>
                                        </p>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ element.code }} · serial {{ element.serial }}</p>
                                    </div>
                                </div>
                            </template>

                            <template #footer>
                                <p
                                    v-if="!matchCount"
                                    class="flex h-20 items-center justify-center rounded-lg border-2 border-dashed border-gray-200 px-3 text-center text-xs text-gray-400 dark:border-gray-700 dark:text-gray-500"
                                >
                                    {{
                                        pool.length
                                            ? 'Nothing matches your search.'
                                            : placed
                                              ? 'Every designation has a level. Drag one back here to clear its level.'
                                              : 'No designations yet. Add them on the Designations page first.'
                                    }}
                                </p>
                            </template>
                        </draggable>
                      </div>
                    </section>

                    <!-- The levels, 1st at the top -->
                    <section>
                        <p
                            v-if="!boards.length"
                            class="rounded-lg border border-dashed border-gray-300 bg-white p-8 text-center text-sm text-gray-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-400"
                        >
                            No levels yet. Add one (it becomes the 1st), then drag designations into it.
                        </p>

                        <draggable
                            v-model="boards"
                            item-key="id"
                            handle=".level-handle"
                            :disabled="!can.edit"
                            class="space-y-4"
                            @change="onReorder"
                        >
                            <template #item="{ element: level, index }">
                                <article
                                    class="flex overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm transition-shadow hover:shadow-md dark:border-gray-700 dark:bg-gray-800"
                                >
                                    <!-- The level's colour, as a strip down its side -->
                                    <div :class="['w-1.5 shrink-0', accent(level).bar]" />

                                    <div class="min-w-0 flex-1">
                                        <header :class="['flex items-center justify-between gap-3 border-b border-gray-100 px-3 py-2.5 dark:border-gray-700', accent(level).head]">
                                            <div class="flex min-w-0 items-center gap-2.5">
                                                <GripVertical
                                                    v-if="can.edit"
                                                    :size="18"
                                                    class="level-handle shrink-0 cursor-grab text-gray-400 hover:text-gray-600 active:cursor-grabbing dark:hover:text-gray-300"
                                                    title="Drag to change the order of the levels"
                                                />
                                                <span :class="['shrink-0 rounded-full px-2.5 py-0.5 text-xs font-bold', accent(level).num]">
                                                    {{ ordinal(index + 1) }}
                                                </span>
                                                <h4 class="truncate text-sm font-semibold text-gray-900 dark:text-gray-100" :title="level.name">{{ level.name }}</h4>
                                                <span class="shrink-0 text-xs text-gray-500 dark:text-gray-400">
                                                    {{ level.designations.length === 0 ? 'Empty' : `${level.designations.length} designation${level.designations.length === 1 ? '' : 's'}` }}
                                                </span>
                                            </div>
                                            <div class="flex shrink-0 items-center gap-0.5">
                                                <button
                                                    v-if="can.edit"
                                                    type="button"
                                                    class="rounded p-1 text-gray-400 hover:bg-white hover:text-indigo-600 dark:hover:bg-gray-700 dark:hover:text-indigo-400"
                                                    :title="`Rename ${level.name}`"
                                                    @click="openEdit(level)"
                                                >
                                                    <Pencil :size="14" />
                                                </button>
                                                <button
                                                    v-if="can.delete"
                                                    type="button"
                                                    class="rounded p-1 text-gray-400 hover:bg-white hover:text-red-600 dark:hover:bg-gray-700 dark:hover:text-red-400"
                                                    :title="`Delete ${level.name}`"
                                                    @click="remove(level)"
                                                >
                                                    <Trash2 :size="14" />
                                                </button>
                                            </div>
                                        </header>

                                        <!-- No inner scroll: a level is as tall as what it holds -->
                                        <draggable
                                            v-model="level.designations"
                                            :group="{ name: 'designations', pull: true, put: can.edit }"
                                            :disabled="!can.edit"
                                            item-key="id"
                                            class="flex min-h-[4.5rem] flex-wrap content-start gap-2 p-3"
                                            @change="onLevelChange($event, level)"
                                        >
                                            <template #item="{ element }">
                                                <div
                                                    :class="[
                                                        'group inline-flex max-w-full items-center gap-2 rounded-lg border border-gray-200 bg-white py-1.5 pl-2.5 pr-1.5 transition-colors dark:border-gray-700 dark:bg-gray-900/40',
                                                        can.edit ? ['cursor-grab active:cursor-grabbing', accent(level).hover] : '',
                                                    ]"
                                                >
                                                    <div class="min-w-0">
                                                        <p class="truncate text-[13px] font-medium leading-tight text-gray-900 dark:text-gray-100" :title="element.title">
                                                            {{ element.title }}
                                                            <span v-if="!element.is_active" class="text-[11px] font-normal text-gray-400">(inactive)</span>
                                                        </p>
                                                        <p class="text-[11px] leading-tight text-gray-400 dark:text-gray-500">{{ element.code }}</p>
                                                    </div>
                                                    <button
                                                        v-if="can.edit"
                                                        type="button"
                                                        class="shrink-0 rounded p-0.5 text-gray-400 hover:bg-red-50 hover:text-red-600 focus:opacity-100 sm:opacity-0 sm:group-hover:opacity-100 dark:hover:bg-red-900/30 dark:hover:text-red-400"
                                                        :title="`Take ${element.title} out of ${level.name}`"
                                                        @click="clearLevel(level, element)"
                                                    >
                                                        <X :size="14" />
                                                    </button>
                                                </div>
                                            </template>

                                            <template #footer>
                                                <p
                                                    v-if="!level.designations.length"
                                                    class="flex h-14 w-full items-center justify-center rounded-lg border-2 border-dashed border-gray-200 text-center text-xs text-gray-400 dark:border-gray-700 dark:text-gray-500"
                                                >
                                                    Drag designations here
                                                </p>
                                            </template>
                                        </draggable>
                                    </div>
                                </article>
                            </template>
                        </draggable>
                    </section>
                </div>
            </div>
        </div>

        <Modal :show="editing !== null" max-width="md" @close="close">
            <form v-if="form && editing" class="p-6" @submit.prevent="submit">
                <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">
                    {{ editing.id ? `Rename level: ${editing.name}` : 'Add level' }}
                </h3>

                <div class="mt-4">
                    <InputLabel for="designation_level_name" value="Name *" />
                    <input
                        id="designation_level_name"
                        v-model="form.name"
                        type="text"
                        maxlength="100"
                        placeholder="e.g. 1st Level, Top Management"
                        :class="[inputClass, 'mt-1']"
                        autofocus
                    />
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        The name can be anything. Which level is 1st, 2nd or 3rd comes from the order of the levels on this page.
                    </p>
                    <InputError :message="form.errors.name" class="mt-1" />
                </div>

                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="close">Cancel</SecondaryButton>
                    <PrimaryButton :class="{ 'opacity-25': form.processing }" :disabled="form.processing">{{ editing.id ? 'Save' : 'Add level' }}</PrimaryButton>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
