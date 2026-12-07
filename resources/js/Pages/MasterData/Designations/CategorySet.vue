<script setup>
/**
 * "Categories set", opened from the Designations page.
 *
 * The master list of designations sits on the left; the categories the company has
 * (Merchandising, Machine Operators, General, ...) are boxes on the right. A designation is
 * dragged from the list into a category, and dragged up and down inside it to set its order
 * there. The same designation may be dropped into as many categories as needed, and dragging
 * it from one category to another moves it.
 *
 * Every drag saves that category straight away (designations.categories.arrange).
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
import { ArrowLeft, Building2, GripVertical, Pencil, Plus, Search, Trash2, X } from 'lucide-vue-next';
import { useSweetAlert } from '@/composables/useSweetAlert';

const props = defineProps({
    // [{ id, name, color, departments_count, designations: [{ id, code, title, is_active }] }]
    categories: { type: Array, required: true },
    // The whole master list: [{ id, code, title, serial, is_active }]
    designations: { type: Array, default: () => [] },
    // What this person may do with designations, which covers categories: { create, edit, delete }.
    can: { type: Object, default: () => ({}) },
});

// Each board's colours come from the shared map (the strip on top, the tinted header, the badges).
const accent = (board) => accentOf(board.color);

const inputClass =
    'block w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100';

const escapeHtml = (value) =>
    String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

// ----- the boards -------------------------------------------------------------------
//
// Dragging changes this local copy first, so the page answers the mouse at once; the
// category it touched is then saved. While a save is in flight the copy is left alone,
// otherwise the answer coming back would undo a drag made in the meantime.

const clone = (categories) => categories.map((c) => ({ ...c, designations: c.designations.map((d) => ({ ...d })) }));

const boards = ref(clone(props.categories));
const saving = ref(0);

watch(
    () => props.categories,
    (categories) => {
        if (saving.value === 0) boards.value = clone(categories);
    },
);

// How many categories each designation is in, for the master list.
const placements = computed(() => {
    const counts = {};
    for (const board of boards.value) {
        for (const designation of board.designations) counts[designation.id] = (counts[designation.id] || 0) + 1;
    }
    return counts;
});

const save = (board) => {
    router.put(
        route('designations.categories.arrange', { category: board.id }),
        { designation_ids: board.designations.map((d) => d.id) },
        {
            preserveScroll: true,
            preserveState: true,
            // Dragging between two categories saves both: Inertia cancels an in-flight sync visit
            // when the next one starts, which would drop the category the designation came out of.
            async: true,
            only: ['categories'],
            onStart: () => (saving.value += 1),
            onFinish: () => (saving.value -= 1),
            // The server would not take it: go back to what is really saved.
            onError: () => router.reload({ only: ['categories'] }),
        },
    );
};

// A designation dropped into a category it is already in would be there twice; keep the first.
const onDrop = (board) => {
    const seen = new Set();
    board.designations = board.designations.filter((d) => !seen.has(d.id) && seen.add(d.id));
    save(board);
};

const removeFrom = (board, index) => {
    board.designations.splice(index, 1);
    save(board);
};

// ----- the master list ---------------------------------------------------------------

const search = ref('');

const pool = computed(() => {
    const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
    if (!words.length) return props.designations;
    return props.designations.filter((d) => {
        const haystack = `${d.code} ${d.title}`.toLowerCase();
        return words.every((w) => haystack.includes(w));
    });
});

// ----- add / rename ------------------------------------------------------------------

// `editing` is the category being renamed, or { id: null } for a new one.
const editing = ref(null);
const form = ref(null);

const openEdit = (category) => {
    editing.value = category;
    form.value = useForm({ name: category.name });
};

const openCreate = () => openEdit({ id: null, name: '' });

const close = () => {
    editing.value = null;
};

const submit = () => {
    const options = { preserveScroll: true, onSuccess: close };
    if (editing.value.id) form.value.put(route('designations.categories.update', { category: editing.value.id }), options);
    else form.value.post(route('designations.categories.store'), options);
};

// ----- delete -------------------------------------------------------------------------

const remove = async (category) => {
    const { showDeleteConfirm } = useSweetAlert();
    const held = category.designations.length;
    const note = held
        ? `<br>Its <b>${held}</b> designation${held === 1 ? '' : 's'} stay in the master list; only this arrangement is lost.`
        : '';

    const result = await showDeleteConfirm(`Delete the category "<b>${escapeHtml(category.name)}</b>"?${note}`);
    if (!result.isConfirmed) return;

    router.delete(route('designations.categories.destroy', { category: category.id }), { preserveScroll: true });
};
</script>

<template>
    <Head title="Categories Set" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-100 leading-tight">Categories Set</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        Drag a designation from the list into a category, and up or down to set its place there. One designation
                        can go in more than one category.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2 sm:shrink-0">
                    <PrimaryButton v-if="can.create" type="button" @click="openCreate">
                        <Plus :size="16" class="mr-1.5" />
                        Add Category
                    </PrimaryButton>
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
                    <!-- The master list, to drag from -->
                    <!-- On wide screens this box is exactly as tall as the categories beside it (never under
                         the screen's height), and the list inside scrolls. Its own content does not set the height: the
                         inner wrapper is laid over the box, so a long list cannot stretch the page. -->
                    <section class="bg-white shadow-sm dark:bg-gray-800 sm:rounded-lg lg:relative lg:min-h-[max(34rem,calc(100vh_-_13rem))] lg:overflow-hidden">
                      <div class="flex flex-col lg:absolute lg:inset-0">
                        <div class="shrink-0 border-b border-gray-200 p-4 dark:border-gray-700">
                            <h3 class="text-base font-semibold text-gray-900 dark:text-gray-100">All Designations</h3>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ designations.length }} in the master list</p>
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
                            :list="pool"
                            :group="{ name: 'designations', pull: 'clone', put: false }"
                            :sort="false"
                            :clone="(d) => ({ ...d })"
                            :disabled="!can.edit"
                            item-key="id"
                            class="max-h-[34rem] min-h-0 flex-1 space-y-2 overflow-y-auto p-4 lg:max-h-none"
                        >
                            <template #item="{ element }">
                                <div
                                    :class="[
                                        'flex items-center gap-2 rounded-md border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-700 dark:bg-gray-900/40',
                                        can.edit ? 'cursor-grab active:cursor-grabbing' : '',
                                    ]"
                                >
                                    <GripVertical v-if="can.edit" :size="15" class="shrink-0 text-gray-400" />
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-medium text-gray-900 dark:text-gray-100">
                                            {{ element.title }}
                                            <span v-if="!element.is_active" class="text-xs font-normal text-gray-400">(inactive)</span>
                                        </p>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ element.code }} · serial {{ element.serial }}</p>
                                    </div>
                                    <span
                                        v-if="placements[element.id]"
                                        class="shrink-0 rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300"
                                        :title="`Already in ${placements[element.id]} categor${placements[element.id] === 1 ? 'y' : 'ies'}`"
                                    >
                                        in {{ placements[element.id] }}
                                    </span>
                                </div>
                            </template>
                        </draggable>

                        <p v-if="!pool.length" class="shrink-0 px-4 pb-4 text-sm text-gray-500 dark:text-gray-400">
                            {{ designations.length ? 'Nothing matches your search.' : 'No designations yet. Add them on the Designations page first.' }}
                        </p>
                      </div>
                    </section>

                    <!-- The categories -->
                    <section>
                        <p
                            v-if="!boards.length"
                            class="rounded-lg border border-dashed border-gray-300 bg-white p-8 text-center text-sm text-gray-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-400"
                        >
                            No categories yet. Add one, then drag designations into it.
                        </p>

                        <!-- Narrow boxes, more to a row on wider screens: 2, then 3, then 4. -->
                        <div class="grid grid-cols-1 items-start gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                            <article
                                v-for="board in boards"
                                :key="board.id"
                                class="flex flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm transition-shadow hover:shadow-md dark:border-gray-700 dark:bg-gray-800"
                            >
                                <!-- The category's colour, as a strip along the top -->
                                <div :class="['h-1 shrink-0', accent(board).bar]" />

                                <header :class="['flex items-center justify-between gap-2 border-b border-gray-100 px-3 py-2.5 dark:border-gray-700', accent(board).head]">
                                    <div class="min-w-0">
                                        <h4 class="truncate text-sm font-semibold text-gray-900 dark:text-gray-100" :title="board.name">{{ board.name }}</h4>
                                        <p class="mt-0.5 flex flex-wrap items-center gap-x-2 text-[11px] text-gray-500 dark:text-gray-400">
                                            <span>{{ board.designations.length === 0 ? 'Empty' : `${board.designations.length} designation${board.designations.length === 1 ? '' : 's'}` }}</span>
                                            <span
                                                v-if="board.departments_count"
                                                class="inline-flex items-center gap-0.5"
                                                :title="`${board.departments_count} department${board.departments_count === 1 ? '' : 's'} follow this category`"
                                            >
                                                <Building2 :size="11" />
                                                {{ board.departments_count }} dept{{ board.departments_count === 1 ? '' : 's' }}
                                            </span>
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-0.5">
                                        <span :class="['mr-1 min-w-[1.5rem] rounded-full px-1.5 py-0.5 text-center text-xs font-bold', accent(board).num]">
                                            {{ board.designations.length }}
                                        </span>
                                        <button
                                            v-if="can.edit"
                                            type="button"
                                            class="rounded p-1 text-gray-400 hover:bg-white hover:text-indigo-600 dark:hover:bg-gray-700 dark:hover:text-indigo-400"
                                            :title="`Rename ${board.name}`"
                                            @click="openEdit(board)"
                                        >
                                            <Pencil :size="14" />
                                        </button>
                                        <button
                                            v-if="can.delete"
                                            type="button"
                                            class="rounded p-1 text-gray-400 hover:bg-white hover:text-red-600 dark:hover:bg-gray-700 dark:hover:text-red-400"
                                            :title="`Delete ${board.name}`"
                                            @click="remove(board)"
                                        >
                                            <Trash2 :size="14" />
                                        </button>
                                    </div>
                                </header>

                                <!-- No inner scroll: a box is as tall as what it holds -->
                                <draggable
                                    v-model="board.designations"
                                    :group="{ name: 'designations', pull: true, put: can.edit }"
                                    :disabled="!can.edit"
                                    item-key="id"
                                    class="min-h-[6rem] flex-1 space-y-1.5 p-2.5"
                                    @change="onDrop(board)"
                                >
                                    <template #item="{ element, index }">
                                        <div
                                            :class="[
                                                'group flex items-center gap-2 rounded-lg border border-gray-200 bg-white px-2 py-1.5 transition-colors dark:border-gray-700 dark:bg-gray-900/40',
                                                can.edit ? ['cursor-grab active:cursor-grabbing', accent(board).hover] : '',
                                            ]"
                                        >
                                            <span :class="['flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[10px] font-bold', accent(board).num]">
                                                {{ index + 1 }}
                                            </span>
                                            <div class="min-w-0 flex-1">
                                                <p class="truncate text-[13px] font-medium leading-tight text-gray-900 dark:text-gray-100" :title="element.title">
                                                    {{ element.title }}
                                                    <span v-if="!element.is_active" class="text-[11px] font-normal text-gray-400">(inactive)</span>
                                                </p>
                                                <p class="text-[11px] leading-tight text-gray-400 dark:text-gray-500">{{ element.code }}</p>
                                            </div>
                                            <GripVertical v-if="can.edit" :size="13" class="shrink-0 text-gray-300 dark:text-gray-600" />
                                            <button
                                                v-if="can.edit"
                                                type="button"
                                                class="shrink-0 rounded p-0.5 text-gray-400 hover:bg-red-50 hover:text-red-600 focus:opacity-100 sm:opacity-0 sm:group-hover:opacity-100 dark:hover:bg-red-900/30 dark:hover:text-red-400"
                                                :title="`Take ${element.title} out of ${board.name}`"
                                                @click="removeFrom(board, index)"
                                            >
                                                <X :size="14" />
                                            </button>
                                        </div>
                                    </template>

                                    <template #footer>
                                        <p
                                            v-if="!board.designations.length"
                                            class="flex h-20 items-center justify-center rounded-lg border-2 border-dashed border-gray-200 text-center text-xs text-gray-400 dark:border-gray-700 dark:text-gray-500"
                                        >
                                            Drag designations here
                                        </p>
                                    </template>
                                </draggable>
                            </article>
                        </div>
                    </section>
                </div>
            </div>
        </div>

        <Modal :show="editing !== null" max-width="md" @close="close">
            <form v-if="form && editing" class="p-6" @submit.prevent="submit">
                <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">
                    {{ editing.id ? `Rename category: ${editing.name}` : 'Add category' }}
                </h3>

                <div class="mt-4">
                    <InputLabel for="designation_category_name" value="Name *" />
                    <input
                        id="designation_category_name"
                        v-model="form.name"
                        type="text"
                        maxlength="100"
                        placeholder="e.g. Merchandising"
                        :class="[inputClass, 'mt-1']"
                        autofocus
                    />
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">A department follows a ladder by this name.</p>
                    <InputError :message="form.errors.name" class="mt-1" />
                </div>

                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="close">Cancel</SecondaryButton>
                    <PrimaryButton :class="{ 'opacity-25': form.processing }" :disabled="form.processing">{{ editing.id ? 'Save' : 'Add category' }}</PrimaryButton>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
