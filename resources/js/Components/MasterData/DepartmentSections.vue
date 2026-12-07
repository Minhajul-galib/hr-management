<script setup>
/**
 * The sections of one department, shown when its row on the Departments page is opened: the list, and add / change /
 * move to the Trash without leaving the page.
 *
 * Sections are their own master (own permissions, own routes): `child.can` says what this person may do with them, and
 * every save goes to the Sections routes with `?return=departments`, which brings the person back to this page, at the same
 * place in the list (`listParams`: the search, page size and page).
 */
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import { Pencil, Plus, Trash2 } from 'lucide-vue-next';
import { useSweetAlert } from '@/composables/useSweetAlert';

const props = defineProps({
    // The department row: { id, name, sections: [{ id, code, name, is_active }] }
    department: { type: Object, required: true },
    // { singular, can: { create, edit, delete }, fields: [{ key, label, help, placeholder, maxlength }] }
    child: { type: Object, required: true },
    // The Departments list position to come back to.
    listParams: { type: Object, default: () => ({}) },
});

const sections = computed(() => props.department.sections ?? []);
const field = (key) => props.child.fields.find((f) => f.key === key) ?? {};

const inputClass =
    'block w-full rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100';

const escapeHtml = (value) =>
    String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

// Where a save goes: the Sections routes, which come back here.
const params = computed(() => ({ ...props.listParams, return: 'departments' }));

// ----- add / change ---------------------------------------------------------------------

// `editing` is the section being changed, or { id: null } for a new one.
const editing = ref(null);
const form = ref(null);

const open = (section) => {
    editing.value = section;
    form.value = useForm({
        code: section.code ?? '',
        name: section.name ?? '',
        department_id: props.department.id,
        is_active: section.is_active ?? true,
    });
};
const openCreate = () => open({ id: null, code: '', name: '', is_active: true });
const close = () => (editing.value = null);

const submit = () => {
    const options = { preserveScroll: true, onSuccess: close };

    if (editing.value.id) form.value.put(route('sections.update', { id: editing.value.id, ...params.value }), options);
    else form.value.post(route('sections.store', params.value), options);
};

// ----- move to the Trash ------------------------------------------------------------------

const remove = async (section) => {
    const { showDeleteConfirm } = useSweetAlert();

    const result = await showDeleteConfirm(
        `Move the section "<b>${escapeHtml(section.name)}</b>" of ${escapeHtml(props.department.name)} to the Trash?<br>` +
            'You can restore it from the Trash on the Sections page. To keep it but stop using it, edit it and untick Active instead.',
    );
    if (!result.isConfirmed) return;

    router.delete(route('sections.destroy', { id: section.id, ...params.value }), { preserveScroll: true });
};
</script>

<template>
    <div class="border-l-2 border-indigo-200 pl-4 dark:border-indigo-800">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h4 class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                Sections of {{ department.name }}
                <span class="font-normal text-gray-500 dark:text-gray-400">({{ sections.length }})</span>
            </h4>
            <button
                v-if="child.can.create"
                type="button"
                class="inline-flex items-center gap-1 rounded-md border border-dashed border-indigo-300 px-3 py-1.5 text-xs font-medium text-indigo-700 hover:bg-indigo-50 dark:border-indigo-700 dark:text-indigo-300 dark:hover:bg-indigo-900/30"
                @click="openCreate"
            >
                <Plus :size="14" /> Add section
            </button>
        </div>

        <p v-if="!sections.length" class="text-sm text-gray-500 dark:text-gray-400">
            This department has no section yet.<template v-if="child.can.create"> Use "Add section" to give it one.</template>
        </p>

        <table v-else class="min-w-full text-sm">
            <thead>
                <tr class="text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    <th class="py-2 pr-6">Code</th>
                    <th class="py-2 pr-6">Section Name</th>
                    <th class="py-2 pr-6">Status</th>
                    <th v-if="child.can.edit || child.can.delete" class="py-2 text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                <tr v-for="section in sections" :key="section.id">
                    <td class="whitespace-nowrap py-2 pr-6 font-medium text-gray-900 dark:text-gray-100">{{ section.code }}</td>
                    <td class="py-2 pr-6 text-gray-700 dark:text-gray-300">{{ section.name }}</td>
                    <td class="whitespace-nowrap py-2 pr-6">
                        <span
                            :class="[
                                'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium',
                                section.is_active
                                    ? 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300'
                                    : 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
                            ]"
                        >{{ section.is_active ? 'Active' : 'Inactive' }}</span>
                    </td>
                    <td v-if="child.can.edit || child.can.delete" class="whitespace-nowrap py-2 text-right">
                        <div class="flex justify-end gap-3">
                            <button
                                v-if="child.can.edit"
                                type="button"
                                class="text-indigo-600 hover:text-indigo-900 dark:text-indigo-400 dark:hover:text-indigo-300"
                                :title="`Edit ${section.name}`"
                                @click="open(section)"
                            >
                                <Pencil :size="15" />
                            </button>
                            <button
                                v-if="child.can.delete"
                                type="button"
                                class="text-red-600 hover:text-red-900 dark:text-red-400 dark:hover:text-red-300"
                                :title="`Move ${section.name} to Trash`"
                                @click="remove(section)"
                            >
                                <Trash2 :size="15" />
                            </button>
                        </div>
                    </td>
                </tr>
            </tbody>
        </table>

        <Modal :show="editing !== null" max-width="md" @close="close">
            <form v-if="form && editing" class="p-6" @submit.prevent="submit">
                <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">
                    {{ editing.id ? `Edit section: ${editing.name}` : `Add a section to ${department.name}` }}
                </h3>

                <div class="mt-4 space-y-4">
                    <div>
                        <InputLabel :for="`section_code_${department.id}`" :value="`${field('code').label ?? 'Code'} *`" />
                        <input
                            :id="`section_code_${department.id}`"
                            v-model="form.code"
                            type="text"
                            :maxlength="field('code').maxlength"
                            :placeholder="field('code').placeholder"
                            :class="[inputClass, 'mt-1']"
                            autocomplete="off"
                            autofocus
                        />
                        <p v-if="field('code').help" class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ field('code').help }}</p>
                        <InputError :message="form.errors.code" class="mt-1" />
                    </div>

                    <div>
                        <InputLabel :for="`section_name_${department.id}`" :value="`${field('name').label ?? 'Section Name'} *`" />
                        <input
                            :id="`section_name_${department.id}`"
                            v-model="form.name"
                            type="text"
                            :maxlength="field('name').maxlength"
                            :placeholder="field('name').placeholder"
                            :class="[inputClass, 'mt-1']"
                            autocomplete="off"
                        />
                        <InputError :message="form.errors.name" class="mt-1" />
                    </div>

                    <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                        <input v-model="form.is_active" type="checkbox" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-gray-600" />
                        Active
                    </label>

                    <!-- The department is the one this panel belongs to; a mistake here would be caught by the server. -->
                    <InputError :message="form.errors.department_id" class="mt-1" />
                </div>

                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="close">Cancel</SecondaryButton>
                    <PrimaryButton :class="{ 'opacity-25': form.processing }" :disabled="form.processing">{{ editing.id ? 'Save' : 'Add section' }}</PrimaryButton>
                </div>
            </form>
        </Modal>
    </div>
</template>
