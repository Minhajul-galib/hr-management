<script setup>
/**
 * "Ladder set", opened from the Departments page.
 *
 * The same idea as Designations > Categories set, the other way round: there, job titles are
 * arranged into categories; here, each department is dragged into the category (ladder of job
 * titles) it follows. That is what decides which designations the employee form offers once a
 * department is chosen.
 *
 * A department follows at most ONE ladder, so a department card lives in one box only: dragging
 * it into another category moves it there, and dragging it back to "No ladder yet" clears it.
 * Nothing is ordered inside a box — departments are always listed by code — so a drag inside the
 * same box saves nothing.
 *
 * Every drag saves that one department straight away (departments.ladder.update).
 */
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import draggable from 'vuedraggable';
import { accentOf } from '@/composables/boardAccents';
import { ArrowLeft, Briefcase, GripVertical, Search, Tags, X } from 'lucide-vue-next';

const props = defineProps({
    // [{ id, name, color, designations_count, departments: [{ id, code, name, short_name, is_active }] }]
    categories: { type: Array, required: true },
    // The departments following no ladder yet, same shape as a category's departments.
    unassigned: { type: Array, default: () => [] },
    // What this person may do with departments: { edit }.
    can: { type: Object, default: () => ({}) },
});

// Each board's colours come from the shared map (the strip on top, the tinted header, the badges).
const accent = (board) => accentOf(board.color);

const inputClass =
    'block w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100';

// ----- the boards -------------------------------------------------------------------
//
// Dragging changes these local copies first, so the page answers the mouse at once; the one
// department that moved is then saved. While a save is in flight the copies are left alone,
// otherwise the answer coming back would undo a drag made in the meantime.

const clone = (categories) => categories.map((c) => ({ ...c, departments: c.departments.map((d) => ({ ...d })) }));

const boards = ref(clone(props.categories));
const pool = ref(props.unassigned.map((d) => ({ ...d })));
const saving = ref(0);

watch(
    () => [props.categories, props.unassigned],
    ([categories, unassigned]) => {
        if (saving.value > 0) return;
        boards.value = clone(categories);
        pool.value = unassigned.map((d) => ({ ...d }));
    },
);

const assigned = computed(() => boards.value.reduce((total, board) => total + board.departments.length, 0));

// Departments are listed by code, as the server sends them, so a card dropped in the middle still
// reads in order.
const byCode = (departments) => [...departments].sort((a, b) => String(a.code).localeCompare(String(b.code), undefined, { numeric: true }));

const save = (department, categoryId) => {
    router.put(
        route('departments.ladder.update', { department: department.id }),
        { designation_category_id: categoryId },
        {
            preserveScroll: true,
            preserveState: true,
            // Each drag is its own request: Inertia cancels an in-flight sync visit when the next
            // one starts, which would drop a save made while another is still going.
            async: true,
            only: ['categories', 'unassigned'],
            onStart: () => (saving.value += 1),
            onFinish: () => (saving.value -= 1),
            // The server would not take it: go back to what is really saved.
            onError: () => router.reload({ only: ['categories', 'unassigned'] }),
        },
    );
};

// A drag finished. Only the list that RECEIVED the card saves it — it is the one that knows the
// new ladder — so a move between two boxes is one request, and a reorder inside one box is none.

const onPoolChange = (event) => {
    if (!event.added) return;
    pool.value = byCode(pool.value);
    save(event.added.element, null);
};

const onBoardChange = (event, board) => {
    if (!event.added) return;
    board.departments = byCode(board.departments);
    save(event.added.element, board.id);
};

const clearLadder = (board, index) => {
    const [department] = board.departments.splice(index, 1);
    pool.value = byCode([...pool.value, department]);
    save(department, null);
};

// ----- the "no ladder yet" list --------------------------------------------------------

const search = ref('');

// The search hides cards rather than making a shorter list of them, so the list being dragged is
// always the real one. Where a card is dropped does not matter: the list is re-sorted by code.
const matches = (department) => {
    const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
    if (!words.length) return true;
    const haystack = `${department.code} ${department.name} ${department.short_name ?? ''}`.toLowerCase();
    return words.every((w) => haystack.includes(w));
};

const matchCount = computed(() => pool.value.filter(matches).length);
</script>

<template>
    <Head title="Ladder Set" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-100 leading-tight">Ladder Set</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        Drag a department into the category of job titles it follows. Its employees are then offered that
                        ladder's designations, and are counted under that category.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2 sm:shrink-0">
                    <Link
                        :href="route('designations.category-set')"
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm transition duration-150 ease-in-out hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <Tags :size="16" class="mr-1.5" />
                        Categories set
                    </Link>
                    <Link
                        :href="route('departments.index')"
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm transition duration-150 ease-in-out hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <ArrowLeft :size="16" class="mr-1.5" />
                        Back to Departments
                    </Link>
                </div>
            </div>
        </template>

        <div class="py-12">
            <div class="px-4 sm:px-6 lg:px-8">
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-[22rem_minmax(0,1fr)]">
                    <!-- The departments following no ladder yet -->
                    <!-- On wide screens this box is exactly as tall as the ladders beside it (never under
                         the screen's height), and the list inside scrolls. Its own content does not set the height: the
                         inner wrapper is laid over the box, so a long list cannot stretch the page. -->
                    <section class="bg-white shadow-sm dark:bg-gray-800 sm:rounded-lg lg:relative lg:min-h-[max(34rem,calc(100vh_-_13rem))] lg:overflow-hidden">
                      <div class="flex flex-col lg:absolute lg:inset-0">
                        <div class="shrink-0 border-b border-gray-200 p-4 dark:border-gray-700">
                            <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">No ladder yet</h3>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                <template v-if="search">{{ matchCount }} of {{ pool.length }} shown</template>
                                <template v-else>{{ pool.length }} of {{ pool.length + assigned }} departments</template>
                                · drag one into a category on the right.
                            </p>
                            <div class="relative mt-3">
                                <Search :size="16" class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                                <input v-model="search" type="text" placeholder="Search by code or name..." :class="[inputClass, 'pl-9 pr-8']" autocomplete="off" />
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
                            :group="{ name: 'departments', pull: true, put: can.edit }"
                            :disabled="!can.edit"
                            item-key="id"
                            class="max-h-[34rem] min-h-0 flex-1 space-y-1.5 overflow-y-auto p-3 lg:max-h-none"
                            @change="onPoolChange"
                        >
                            <template #item="{ element }">
                                <div
                                    v-show="matches(element)"
                                    :class="[
                                        'flex items-center gap-2 rounded-lg border border-gray-200 bg-gray-50 px-2.5 py-2 dark:border-gray-700 dark:bg-gray-900/40',
                                        can.edit ? 'cursor-grab hover:border-indigo-300 active:cursor-grabbing dark:hover:border-indigo-700' : '',
                                    ]"
                                >
                                    <GripVertical v-if="can.edit" :size="14" class="shrink-0 text-gray-400" />
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-[13px] font-medium leading-tight text-gray-900 dark:text-gray-100" :title="element.name">
                                            {{ element.name }}
                                            <span v-if="!element.is_active" class="text-[11px] font-normal text-gray-400">(inactive)</span>
                                        </p>
                                        <p class="text-[11px] leading-tight text-gray-400 dark:text-gray-500">
                                            {{ element.code }}<span v-if="element.short_name"> · {{ element.short_name }}</span>
                                        </p>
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
                                            : assigned
                                              ? 'Every department follows a ladder. Drag one back here to clear it.'
                                              : 'No departments yet. Add them on the Departments page first.'
                                    }}
                                </p>
                            </template>
                        </draggable>
                      </div>
                    </section>

                    <!-- The ladders -->
                    <section>
                        <p
                            v-if="!boards.length"
                            class="rounded-lg border border-dashed border-gray-300 bg-white p-8 text-center text-sm text-gray-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-400"
                        >
                            No designation categories yet. Make them on
                            <Link :href="route('designations.category-set')" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">
                                Designations &rsaquo; Categories set
                            </Link>
                            first, then drag departments into them here.
                        </p>

                        <!-- Narrow boxes, more to a row on wider screens: 2, then 3, then 4. -->
                        <div class="grid grid-cols-1 items-start gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                            <article
                                v-for="board in boards"
                                :key="board.id"
                                class="flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm transition-shadow hover:shadow-md dark:border-gray-700 dark:bg-gray-800"
                            >
                                <!-- The ladder's colour, as a strip along the top -->
                                <div :class="['h-1 shrink-0', accent(board).bar]" />

                                <header :class="['flex items-center justify-between gap-2 border-b border-gray-100 px-3 py-2.5 dark:border-gray-700', accent(board).head]">
                                    <div class="min-w-0">
                                        <h4 class="truncate text-sm font-semibold text-gray-900 dark:text-gray-100" :title="board.name">{{ board.name }}</h4>
                                        <p class="mt-0.5 flex flex-wrap items-center gap-x-2 text-[11px] text-gray-500 dark:text-gray-400">
                                            <span>{{ board.departments.length === 0 ? 'No department' : `${board.departments.length} department${board.departments.length === 1 ? '' : 's'}` }}</span>
                                            <span
                                                class="inline-flex items-center gap-0.5"
                                                :class="board.designations_count ? '' : 'text-amber-600 dark:text-amber-400'"
                                                :title="
                                                    board.designations_count
                                                        ? `This ladder holds ${board.designations_count} job title${board.designations_count === 1 ? '' : 's'}`
                                                        : 'This ladder has no job title yet, so its departments would offer no designation'
                                                "
                                            >
                                                <Briefcase :size="11" />
                                                {{ board.designations_count }} title{{ board.designations_count === 1 ? '' : 's' }}
                                            </span>
                                        </p>
                                    </div>
                                    <span :class="['min-w-[1.5rem] rounded-full px-1.5 py-0.5 text-center text-xs font-bold', accent(board).num]">
                                        {{ board.departments.length }}
                                    </span>
                                </header>

                                <!-- No inner scroll: a box is as tall as what it holds -->
                                <draggable
                                    v-model="board.departments"
                                    :group="{ name: 'departments', pull: true, put: can.edit }"
                                    :disabled="!can.edit"
                                    item-key="id"
                                    class="min-h-[6rem] flex-1 space-y-1.5 p-2.5"
                                    @change="onChange($event, board, board.id)"
                                >
                                    <template #item="{ element, index }">
                                        <div
                                            :class="[
                                                'group flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-2 py-1.5 transition-colors dark:border-gray-700 dark:bg-gray-900/40',
                                                can.edit ? ['cursor-grab active:cursor-grabbing', accent(board).hover] : '',
                                            ]"
                                        >
                                            <span :class="['flex h-5 shrink-0 items-center justify-center rounded px-1 text-[10px] font-bold', accent(board).num]">
                                                {{ element.code }}
                                            </span>
                                            <div class="min-w-0 flex-1">
                                                <p class="truncate text-[13px] font-medium leading-tight text-gray-900 dark:text-gray-100" :title="element.name">
                                                    {{ element.name }}
                                                    <span v-if="!element.is_active" class="text-[11px] font-normal text-gray-400">(inactive)</span>
                                                </p>
                                                <p v-if="element.short_name" class="text-[11px] leading-tight text-gray-400 dark:text-gray-500">{{ element.short_name }}</p>
                                            </div>
                                            <GripVertical v-if="can.edit" :size="13" class="shrink-0 text-gray-300 dark:text-gray-600" />
                                            <button
                                                v-if="can.edit"
                                                type="button"
                                                class="shrink-0 rounded p-0.5 text-gray-400 hover:bg-red-50 hover:text-red-600 focus:opacity-100 sm:opacity-0 sm:group-hover:opacity-100 dark:hover:bg-red-900/30 dark:hover:text-red-400"
                                                :title="`${element.name} follows no ladder`"
                                                @click="clearLadder(board, index)"
                                            >
                                                <X :size="14" />
                                            </button>
                                        </div>
                                    </template>

                                    <template #footer>
                                        <p
                                            v-if="!board.departments.length"
                                            class="flex h-20 items-center justify-center rounded-lg border-2 border-dashed border-gray-200 text-center text-xs text-gray-400 dark:border-gray-700 dark:text-gray-500"
                                        >
                                            Drag departments here
                                        </p>
                                    </template>
                                </draggable>
                            </article>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
