<script setup>
// ACR > Authorized persons: who writes each department's ACRs. Each department lists its people (its head, someone of HR);
// a role that already reaches every department (HR) needs no listing.
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import { ArrowLeft, Check, Plus, Search, X } from 'lucide-vue-next';

const props = defineProps({
    departments: { type: Array, default: () => [] },
    users: { type: Array, default: () => [] },
});

const userById = computed(() => Object.fromEntries(props.users.map((u) => [u.id, u])));

// The people being chosen for each department, kept until they are saved.
const draft = reactive(Object.fromEntries(props.departments.map((d) => [d.id, [...d.user_ids]])));
const saving = ref(null);
const adding = ref(null);
const find = ref('');
const filter = ref('');

const changed = (department) => JSON.stringify([...draft[department.id]].sort()) !== JSON.stringify([...department.user_ids].sort());

const shown = computed(() => {
    const words = filter.value.toLowerCase().split(/\s+/).filter(Boolean);

    return props.departments.filter((d) => words.every((w) => `${d.name} ${d.code}`.toLowerCase().includes(w)));
});

const candidates = (department) => {
    const words = find.value.toLowerCase().split(/\s+/).filter(Boolean);

    return props.users
        .filter((u) => !draft[department.id].includes(u.id) && words.every((w) => `${u.name} ${u.email}`.toLowerCase().includes(w)))
        .slice(0, 8);
};

const add = (department, user) => {
    draft[department.id].push(user.id);
    find.value = '';
    adding.value = null;
};
const remove = (department, id) => (draft[department.id] = draft[department.id].filter((x) => x !== id));

const save = (department) => {
    saving.value = department.id;
    router.put(route('acr.authorities.update', department.id), { user_ids: draft[department.id] }, {
        preserveScroll: true,
        onFinish: () => (saving.value = null),
    });
};
const reset = (department) => (draft[department.id] = [...department.user_ids]);
</script>

<template>
    <Head title="ACR — Authorized persons" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">ACR — Authorized persons</h2>
                    <p class="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                        Who writes the ACRs of each department (its head, or someone of HR). They see and write only the ACRs of the departments listed for them.
                        Their role must also allow “Write &amp; recommend” in Role Management.
                    </p>
                </div>
                <Link :href="route('acr.index')" class="inline-flex items-center gap-1 self-start rounded-md border border-gray-300 bg-white px-4 py-2 text-xs font-semibold uppercase tracking-widest text-gray-700 shadow-sm hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200">
                    <ArrowLeft :size="16" /> All ACRs
                </Link>
            </div>
        </template>

        <div class="py-8">
            <div class="mx-auto max-w-5xl space-y-4 px-4">
                <div class="relative w-full sm:w-80">
                    <Search :size="16" class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                    <input v-model="filter" type="text" placeholder="Find a department..." class="w-full rounded-md border border-gray-300 py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" autocomplete="off" />
                </div>

                <p v-if="!shown.length" class="rounded-lg bg-white p-6 text-sm text-gray-500 shadow-sm dark:bg-gray-800 dark:text-gray-400">No department found.</p>

                <section v-for="department in shown" :key="department.id" class="rounded-lg bg-white p-5 shadow-sm dark:bg-gray-800">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ department.name }} <span class="font-normal text-gray-500">({{ department.code }})</span></h3>
                        <div v-if="changed(department)" class="flex gap-2">
                            <button type="button" class="text-xs font-medium text-gray-500 hover:underline" @click="reset(department)">Undo</button>
                            <button type="button" class="inline-flex items-center gap-1 rounded-md bg-indigo-600 px-3 py-1 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50" :disabled="saving === department.id" @click="save(department)"><Check :size="14" /> Save</button>
                        </div>
                    </div>

                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <span v-for="id in draft[department.id]" :key="id" class="inline-flex items-center gap-1 rounded-full bg-indigo-50 py-1 pl-3 pr-1.5 text-sm text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-200">
                            {{ userById[id]?.name ?? 'Unknown' }}
                            <span v-if="userById[id] && !userById[id].can_appraise && !userById[id].all_departments" class="rounded bg-amber-100 px-1 text-[10px] font-medium text-amber-800" title="Their role cannot write ACRs yet">role lacks permission</span>
                            <button type="button" class="rounded-full p-0.5 hover:bg-indigo-100 dark:hover:bg-indigo-800" :aria-label="`Remove ${userById[id]?.name}`" @click="remove(department, id)"><X :size="14" /></button>
                        </span>
                        <span v-if="!draft[department.id].length" class="text-sm text-gray-500 dark:text-gray-400">No one yet. Only HR reaches this department.</span>

                        <div class="relative">
                            <button v-if="adding !== department.id" type="button" class="inline-flex items-center gap-1 rounded-full border border-dashed border-indigo-300 px-3 py-1 text-xs font-medium text-indigo-700 hover:bg-indigo-50 dark:border-indigo-700 dark:text-indigo-300 dark:hover:bg-indigo-900/30" @click="adding = department.id; find = ''"><Plus :size="14" /> Add person</button>
                            <div v-else class="w-72">
                                <input v-model="find" type="text" placeholder="Type a name or email..." class="w-full rounded-md border border-gray-300 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100" autocomplete="off" @keydown.esc="adding = null" />
                                <ul class="absolute z-20 mt-1 max-h-60 w-72 overflow-auto rounded-md border border-gray-200 bg-white shadow-lg dark:border-gray-600 dark:bg-gray-700">
                                    <li v-if="!candidates(department).length" class="px-3 py-2 text-sm text-gray-500">No one matches.</li>
                                    <li v-for="u in candidates(department)" :key="u.id">
                                        <button type="button" class="block w-full px-3 py-2 text-left text-sm hover:bg-indigo-50 dark:text-gray-100 dark:hover:bg-gray-600" @click="add(department, u)">
                                            {{ u.name }}<span class="block text-xs text-gray-500">{{ u.email }}</span>
                                        </button>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
