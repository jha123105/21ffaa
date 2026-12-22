<script setup>
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import ActionMenu from '@/Components/ActionMenu.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import ForumAttachmentPicker from '@/Components/ForumAttachmentPicker.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { useConfirm } from '@/composables/useConfirm';

const { confirm } = useConfirm();

const props = defineProps({
    canModerate: Boolean,
    canManageCategories: Boolean,
    canCreateThread: Boolean,
    search: String,
    activeCategory: Object,
    categories: Array,
    postableCategories: Array,
    threads: Object,
    colorOptions: Array,
    maxAttachments: { type: Number, default: 10 },
    maxUploadBytes: { type: Number, default: 0 },
    maxUploadLabel: { type: String, default: '50 MB' },
    maxRequestBytes: { type: Number, default: null },
    maxRequestLabel: { type: String, default: null },
});

const searchInput = ref(props.search ?? '');
const showNewThreadModal = ref(false);
const showCategoriesModal = ref(false);
const editingCategory = ref(null);

const threadForm = useForm({
    category_id: '',
    title: '',
    body: '',
    is_pinned: false,
    attachments: [],
});

const firstAttachmentError = (errors) => {
    if (!errors) return '';
    if (errors.attachments) return errors.attachments;
    const key = Object.keys(errors).find((k) => k.startsWith('attachments.'));
    return key ? errors[key] : '';
};

const categoryForm = useForm({
    name: '',
    description: '',
    color: 'emerald',
    sort_order: 0,
    admin_only_threads: false,
});

const colorBadgeClasses = {
    emerald: 'bg-emerald-50 text-emerald-800 border-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-300 dark:border-emerald-800/60',
    sky: 'bg-sky-50 text-sky-800 border-sky-200 dark:bg-sky-950/60 dark:text-sky-300 dark:border-sky-800/60',
    amber: 'bg-amber-50 text-amber-800 border-amber-200 dark:bg-amber-950/60 dark:text-amber-300 dark:border-amber-800/60',
    rose: 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/60 dark:text-rose-300 dark:border-rose-800/60',
    indigo: 'bg-indigo-50 text-indigo-700 border-indigo-200 dark:bg-indigo-950/60 dark:text-indigo-300 dark:border-indigo-800/60',
    slate: 'bg-surface-muted text-ink-muted border-line',
};

const categoryClass = (color) => colorBadgeClasses[color] ?? colorBadgeClasses.slate;

const applyFilter = (categorySlug = props.activeCategory?.slug ?? '') => {
    router.get(
        '/forum',
        {
            category: categorySlug || undefined,
            search: searchInput.value.trim() || undefined,
        },
        { preserveState: true, replace: true }
    );
};

const clearSearch = () => {
    searchInput.value = '';
    applyFilter(props.activeCategory?.slug ?? '');
};

const openNewThread = () => {
    threadForm.clearErrors();
    threadForm.reset();
    const preferred =
        props.activeCategory && props.postableCategories.some((c) => c.id === props.activeCategory.id)
            ? props.activeCategory.id
            : props.postableCategories[0]?.id ?? '';
    threadForm.category_id = preferred;
    threadForm.attachments = [];
    showNewThreadModal.value = true;
};

const submitThread = () => {
    threadForm.post('/forum/threads', {
        forceFormData: true,
        onSuccess: () => {
            showNewThreadModal.value = false;
            threadForm.reset();
            threadForm.attachments = [];
        },
    });
};

const togglePin = (thread) => {
    router.post(`/forum/threads/${thread.id}/pin`, {}, { preserveScroll: true });
};

const toggleLock = (thread) => {
    router.post(`/forum/threads/${thread.id}/lock`, {}, { preserveScroll: true });
};

const deleteThread = async (thread) => {
    const ok = await confirm({
        title: 'Delete thread?',
        message: `Delete "${thread.title}" and all replies permanently? This cannot be undone.`,
        confirmText: 'Delete thread',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/forum/threads/${thread.id}`, { preserveScroll: true });
};

const threadActions = (thread) => [
    { label: 'Open thread', href: `/forum/threads/${thread.id}` },
    { divider: true, show: props.canModerate },
    { label: thread.is_pinned ? 'Unpin thread' : 'Pin thread', show: props.canModerate, onClick: () => togglePin(thread) },
    { label: thread.is_locked ? 'Unlock thread' : 'Lock thread', show: props.canModerate, onClick: () => toggleLock(thread) },
    { divider: true, show: props.canModerate },
    { label: 'Delete thread', danger: true, show: props.canModerate, onClick: () => deleteThread(thread) },
];

const resetCategoryForm = () => {
    editingCategory.value = null;
    categoryForm.clearErrors();
    categoryForm.name = '';
    categoryForm.description = '';
    categoryForm.color = 'emerald';
    categoryForm.sort_order = props.categories.length + 1;
    categoryForm.admin_only_threads = false;
};

const openCategoriesModal = () => {
    resetCategoryForm();
    showCategoriesModal.value = true;
};

const editCategory = (category) => {
    editingCategory.value = category;
    categoryForm.clearErrors();
    categoryForm.name = category.name;
    categoryForm.description = category.description ?? '';
    categoryForm.color = category.color;
    categoryForm.sort_order = category.sort_order;
    categoryForm.admin_only_threads = category.admin_only_threads;
};

const submitCategory = () => {
    if (editingCategory.value) {
        categoryForm.patch(`/forum/categories/${editingCategory.value.id}`, {
            preserveScroll: true,
            onSuccess: () => resetCategoryForm(),
        });
        return;
    }

    categoryForm.post('/forum/categories', {
        preserveScroll: true,
        onSuccess: () => resetCategoryForm(),
    });
};

const deleteCategory = async (category) => {
    const ok = await confirm({
        title: 'Delete forum category?',
        message: `Delete forum category "${category.name}"? This cannot be undone.`,
        confirmText: 'Delete category',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/forum/categories/${category.id}`, { preserveScroll: true });
};

const categoryActions = (cat) => [
    { label: 'Edit category', onClick: () => editCategory(cat) },
    { divider: true },
    { label: 'Delete category', danger: true, onClick: () => deleteCategory(cat) },
];

const cleanPageLabel = (label) =>
    String(label ?? '')
        .replace(/&laquo;/g, '‹')
        .replace(/&raquo;/g, '›')
        .replace(/&hellip;/g, '…');
</script>

<template>
    <AppLayout :title="activeCategory ? `Forum — ${activeCategory.name}` : 'Forum'">
        <template #actions>
            <button
                v-if="canManageCategories"
                type="button"
                @click="openCategoriesModal"
                class="hidden rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink transition hover:bg-btn-hover sm:inline-flex"
            >
                Labels
            </button>
            <button
                v-if="canCreateThread"
                type="button"
                @click="openNewThread"
                class="rounded-md bg-accent px-3 py-1.5 text-sm font-semibold text-on-accent transition hover:bg-accent-hover"
            >
                New thread
            </button>
        </template>

        <section class="overflow-hidden rounded-md border border-line bg-surface">
            <!-- Toolbar Header -->
            <div class="space-y-3 border-b border-line bg-canvas-inset p-3 sm:px-4">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <form @submit.prevent="applyFilter()" class="flex min-w-0 flex-1 items-center gap-2">
                        <input
                            v-model="searchInput"
                            type="text"
                            placeholder="Search all threads…"
                            class="w-full min-w-0 rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none placeholder:text-ink-subtle/70 focus:border-link focus:ring-2 focus:ring-link/25 sm:max-w-sm sm:text-sm"
                        />
                        <button
                            v-if="search"
                            type="button"
                            @click="clearSearch"
                            class="shrink-0 text-sm font-medium text-link hover:underline"
                        >
                            Clear
                        </button>
                    </form>

                    <div class="flex items-center justify-between gap-2 sm:justify-end">
                        <span class="text-sm font-medium text-ink-muted">
                            {{ threads.total }} {{ threads.total === 1 ? 'thread' : 'threads' }}
                        </span>
                        <button
                            v-if="canManageCategories"
                            type="button"
                            @click="openCategoriesModal"
                            class="rounded-md border border-line bg-btn-bg px-3 py-1 text-sm font-medium text-ink hover:bg-btn-hover sm:hidden"
                        >
                            Labels
                        </button>
                    </div>
                </div>

                <!-- Wrapped Category Filter Pills -->
                <div class="flex flex-wrap items-center gap-1.5">
                    <button
                        type="button"
                        @click="applyFilter('')"
                        class="rounded-full border px-3 py-1 text-xs font-medium transition"
                        :class="
                            !activeCategory
                                ? 'border-link bg-link/10 font-semibold text-link'
                                : 'border-line bg-surface text-ink-muted hover:text-ink'
                        "
                    >
                        All
                    </button>
                    <button
                        v-for="cat in categories"
                        :key="cat.id"
                        type="button"
                        @click="applyFilter(cat.slug)"
                        class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium transition"
                        :class="
                            activeCategory?.id === cat.id
                                ? categoryClass(cat.color)
                                : 'border-line bg-surface text-ink-muted hover:text-ink'
                        "
                    >
                        <span>{{ cat.name }}</span>
                        <span class="opacity-70">{{ cat.threads_count }}</span>
                        <span v-if="cat.admin_only_threads" title="Admins only" class="text-xs leading-none">&#128274;</span>
                    </button>
                </div>
            </div>

            <!-- Empty State -->
            <div v-if="!threads.data.length" class="p-10 text-center text-sm text-ink-subtle">
                {{ search ? 'No discussions match your search.' : 'No threads yet.' }}
            </div>

            <template v-else>
                <!-- Mobile Stacked Cards (zero horizontal overflow) -->
                <ul class="divide-y divide-line md:hidden">
                    <li
                        v-for="thread in threads.data"
                        :key="thread.id"
                        class="px-3.5 py-3 transition hover:bg-surface-muted/40"
                        :class="thread.is_pinned ? 'bg-accent-soft/25' : ''"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <Link
                                :href="`/forum/threads/${thread.id}`"
                                class="min-w-0 flex-1 text-base font-semibold leading-snug text-ink hover:text-link hover:underline"
                            >
                                {{ thread.title }}
                            </Link>
                            <ActionMenu
                                v-if="canModerate"
                                :items="threadActions(thread)"
                                :label="`Actions for ${thread.title}`"
                                class="-mr-1 -mt-0.5 shrink-0"
                            />
                        </div>

                        <!-- Consistent Badges Row -->
                        <div
                            v-if="thread.is_pinned || thread.is_locked || thread.category"
                            class="mt-1.5 flex flex-wrap items-center gap-1.5"
                        >
                            <span
                                v-if="thread.is_pinned"
                                class="rounded-full border border-accent-line bg-accent-soft px-2 py-0.5 text-xs font-semibold leading-none text-accent-ink"
                            >
                                Pinned
                            </span>
                            <span
                                v-if="thread.is_locked"
                                class="rounded-full border border-danger-line bg-danger-soft px-2 py-0.5 text-xs font-semibold leading-none text-danger"
                            >
                                Locked
                            </span>
                            <span
                                v-if="thread.category"
                                class="rounded-full border px-2 py-0.5 text-xs font-medium leading-none"
                                :class="categoryClass(thread.category.color)"
                            >
                                {{ thread.category.name }}
                            </span>
                        </div>

                        <!-- Author Metadata -->
                        <div class="mt-2 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-xs text-ink-subtle">
                            <UserAvatar :name="thread.author_name" :seed="thread.author_name" size="xs" :src="thread.author_avatar_url ?? ''" />
                            <span class="font-medium text-ink-muted">{{ thread.author_name }}</span>
                            <span>&middot;</span>
                            <span>#{{ thread.id }}</span>
                            <span>&middot;</span>
                            <span class="whitespace-nowrap">{{ thread.created_at_human }}</span>
                            <span v-if="thread.is_edited" class="italic">(edited)</span>
                        </div>

                        <!-- Replies & Activity Footer -->
                        <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-ink-subtle">
                            <div class="flex items-center gap-1.5">
                                <span class="rounded-full border border-line bg-canvas-inset px-2 py-0.5 font-medium text-ink-muted">
                                    {{ thread.posts_count }} {{ thread.posts_count === 1 ? 'reply' : 'replies' }}
                                </span>
                                <span
                                    v-if="thread.attachments_count > 0"
                                    class="inline-flex items-center gap-1 rounded-full border border-line bg-canvas-inset px-2 py-0.5 font-medium text-ink-muted"
                                    :title="`${thread.attachments_count} attachment${thread.attachments_count === 1 ? '' : 's'}`"
                                >
                                    <svg class="h-3 w-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" />
                                    </svg>
                                    {{ thread.attachments_count }}
                                </span>
                            </div>
                            <span class="whitespace-nowrap" :title="thread.last_activity_full">
                                Active {{ thread.last_activity_human }}
                            </span>
                        </div>
                    </li>
                </ul>

                <!-- Desktop Wrapped Table -->
                <div class="hidden overflow-x-auto md:block">
                    <table class="min-w-[600px] w-full divide-y divide-line text-left text-sm">
                        <thead class="bg-canvas-inset/50 text-xs font-semibold uppercase tracking-wide text-ink-subtle">
                            <tr>
                                <th class="px-4 py-2.5">Thread</th>
                                <th class="w-24 px-3 py-2.5 text-center">Replies</th>
                                <th class="w-36 px-3 py-2.5">Activity</th>
                                <th v-if="canModerate" class="w-16 px-3 py-2.5 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr
                                v-for="thread in threads.data"
                                :key="thread.id"
                                class="hover:bg-surface-muted/40"
                                :class="thread.is_pinned ? 'bg-accent-soft/25' : ''"
                            >
                                <td class="px-4 py-3">
                                    <Link
                                        :href="`/forum/threads/${thread.id}`"
                                        class="block text-base font-semibold leading-snug text-ink hover:text-link hover:underline"
                                    >
                                        {{ thread.title }}
                                    </Link>

                                    <div
                                        v-if="thread.is_pinned || thread.is_locked || thread.category"
                                        class="mt-1.5 flex flex-wrap items-center gap-1.5"
                                    >
                                        <span
                                            v-if="thread.is_pinned"
                                            class="rounded-full border border-accent-line bg-accent-soft px-2 py-0.5 text-xs font-semibold leading-none text-accent-ink"
                                        >
                                            Pinned
                                        </span>
                                        <span
                                            v-if="thread.is_locked"
                                            class="rounded-full border border-danger-line bg-danger-soft px-2 py-0.5 text-xs font-semibold leading-none text-danger"
                                        >
                                            Locked
                                        </span>
                                        <span
                                            v-if="thread.category"
                                            class="rounded-full border px-2 py-0.5 text-xs font-medium leading-none"
                                            :class="categoryClass(thread.category.color)"
                                        >
                                            {{ thread.category.name }}
                                        </span>
                                    </div>

                                    <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs text-ink-subtle">
                                        <UserAvatar :name="thread.author_name" :seed="thread.author_name" size="xs" :src="thread.author_avatar_url ?? ''" />
                                        <span>
                                            #{{ thread.id }} opened
                                            <span class="whitespace-nowrap">{{ thread.created_at_human }}</span>
                                            by <strong class="font-medium text-ink-muted">{{ thread.author_name }}</strong>
                                        </span>
                                        <span v-if="thread.is_edited" class="italic">(edited)</span>
                                        <span
                                            v-if="thread.attachments_count > 0"
                                            class="inline-flex items-center gap-0.5 whitespace-nowrap text-ink-muted"
                                            :title="`${thread.attachments_count} attachment${thread.attachments_count === 1 ? '' : 's'}`"
                                        >
                                            <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" />
                                            </svg>
                                            {{ thread.attachments_count }}
                                        </span>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-center font-medium text-ink-muted">
                                    {{ thread.posts_count }}
                                </td>
                                <td class="whitespace-nowrap px-3 py-3 text-xs text-ink-subtle" :title="thread.last_activity_full">
                                    {{ thread.last_activity_human }}
                                </td>
                                <td v-if="canModerate" class="px-3 py-3 text-right">
                                    <ActionMenu :items="threadActions(thread)" :label="`Actions for ${thread.title}`" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>

            <!-- Pagination -->
            <div v-if="threads.last_page > 1" class="flex flex-wrap items-center justify-between gap-2 border-t border-line bg-canvas-inset px-4 py-2.5 text-sm">
                <span class="text-xs text-ink-subtle">{{ threads.from }}&ndash;{{ threads.to }} of {{ threads.total }}</span>
                <div class="flex flex-wrap items-center gap-1">
                    <template v-for="(link, idx) in threads.links" :key="idx">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            class="rounded-md border px-2.5 py-1 text-sm font-medium transition"
                            :class="link.active ? 'border-link bg-link text-white' : 'border-line bg-surface text-ink-muted hover:text-ink'"
                        >
                            {{ cleanPageLabel(link.label) }}
                        </Link>
                        <span v-else class="rounded-md border border-line px-2.5 py-1 text-sm text-ink-subtle/40">{{ cleanPageLabel(link.label) }}</span>
                    </template>
                </div>
            </div>
        </section>

        <!-- New Thread Modal -->
        <div
            v-if="showNewThreadModal"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="showNewThreadModal = false"
        >
            <div class="max-h-[90dvh] w-full max-w-xl overflow-y-auto rounded-md border border-line bg-surface shadow-xl">
                <div class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5">
                    <h3 class="text-base font-semibold text-ink">New thread</h3>
                    <button type="button" @click="showNewThreadModal = false" class="text-sm text-ink-subtle hover:text-ink">&#10005;</button>
                </div>

                <form @submit.prevent="submitThread" class="space-y-3 p-4">
                    <div>
                        <label class="block text-sm font-semibold text-ink">Category</label>
                        <select v-model="threadForm.category_id" required class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm">
                            <option v-for="cat in postableCategories" :key="cat.id" :value="cat.id" class="bg-surface text-ink">
                                {{ cat.name }}{{ cat.admin_only_threads ? ' (Admins only)' : '' }}
                            </option>
                        </select>
                        <p v-if="threadForm.errors.category_id" class="mt-1 text-xs text-danger">{{ threadForm.errors.category_id }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink">Title</label>
                        <input v-model="threadForm.title" type="text" required maxlength="180" placeholder="Add a title" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                        <p v-if="threadForm.errors.title" class="mt-1 text-xs text-danger">{{ threadForm.errors.title }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink">Body</label>
                        <textarea v-model="threadForm.body" rows="6" required placeholder="Leave a message…" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                        <p v-if="threadForm.errors.body" class="mt-1 text-xs text-danger">{{ threadForm.errors.body }}</p>
                    </div>
                    <ForumAttachmentPicker
                        v-model="threadForm.attachments"
                        :max-attachments="maxAttachments"
                        :max-upload-bytes="maxUploadBytes"
                        :max-upload-label="maxUploadLabel"
                        :max-request-bytes="maxRequestBytes"
                        :max-request-label="maxRequestLabel"
                        :error="firstAttachmentError(threadForm.errors)"
                    />
                    <label v-if="canModerate" class="flex items-center gap-2 text-sm text-ink-muted">
                        <input v-model="threadForm.is_pinned" type="checkbox" class="rounded border-line text-accent focus:ring-accent" />
                        Pin to top
                    </label>
                    <div class="flex justify-end gap-2 border-t border-line pt-3">
                        <button type="button" @click="showNewThreadModal = false" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink">Cancel</button>
                        <button type="submit" :disabled="threadForm.processing" class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60">
                            {{ threadForm.processing ? (threadForm.progress ? `Publishing ${threadForm.progress.percentage}%` : 'Publishing…') : 'Submit thread' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Categories / Labels Modal -->
        <div
            v-if="showCategoriesModal && canManageCategories"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="showCategoriesModal = false"
        >
            <div class="max-h-[90dvh] w-full max-w-xl overflow-y-auto rounded-md border border-line bg-surface shadow-xl">
                <div class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5">
                    <h3 class="text-base font-semibold text-ink">Manage categories</h3>
                    <button type="button" @click="showCategoriesModal = false" class="text-sm text-ink-subtle hover:text-ink">&#10005;</button>
                </div>

                <div class="space-y-3 p-4">
                    <form @submit.prevent="submitCategory" class="space-y-2.5 rounded-md border border-line bg-canvas-inset p-3">
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-12">
                            <input v-model="categoryForm.name" type="text" required placeholder="Label name" class="rounded-md border border-line bg-canvas px-2.5 py-1.5 text-base text-ink outline-none focus:border-link sm:col-span-6 sm:text-sm" />
                            <select v-model="categoryForm.color" class="rounded-md border border-line bg-canvas px-2.5 py-1.5 text-base capitalize text-ink outline-none focus:border-link sm:col-span-3 sm:text-sm">
                                <option v-for="c in colorOptions" :key="c" :value="c" class="bg-surface text-ink">{{ c }}</option>
                            </select>
                            <input v-model.number="categoryForm.sort_order" type="number" min="0" max="999" placeholder="Order" class="rounded-md border border-line bg-canvas px-2.5 py-1.5 text-base text-ink outline-none focus:border-link sm:col-span-3 sm:text-sm" />
                        </div>
                        <input v-model="categoryForm.description" type="text" placeholder="Optional description" class="block w-full rounded-md border border-line bg-canvas px-2.5 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <label class="flex items-center gap-2 text-sm text-ink-muted">
                                <input v-model="categoryForm.admin_only_threads" type="checkbox" class="rounded border-line text-accent" />
                                Admins only start threads
                            </label>
                            <div class="flex gap-2">
                                <button v-if="editingCategory" type="button" @click="resetCategoryForm" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink">Cancel</button>
                                <button type="submit" :disabled="categoryForm.processing" class="rounded-md bg-accent px-3 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover">
                                    {{ editingCategory ? 'Update' : 'Add' }}
                                </button>
                            </div>
                        </div>
                    </form>

                    <!-- Categories List: stacked on mobile, wrapped table on desktop -->
                    <div class="overflow-hidden rounded-md border border-line">
                        <ul class="divide-y divide-line md:hidden">
                            <li v-for="cat in categories" :key="cat.id" class="flex items-start justify-between gap-2 px-3 py-2.5">
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="rounded-full border px-2 py-0.5 text-xs font-medium" :class="categoryClass(cat.color)">{{ cat.name }}</span>
                                        <span class="text-xs text-ink-subtle">{{ cat.threads_count }} thread(s)</span>
                                        <span v-if="cat.admin_only_threads" class="text-xs text-amber-700 dark:text-amber-300">Admins only</span>
                                    </div>
                                    <p v-if="cat.description" class="mt-1 break-words text-xs text-ink-subtle">{{ cat.description }}</p>
                                </div>
                                <ActionMenu :items="categoryActions(cat)" :label="`Actions for ${cat.name}`" class="shrink-0" />
                            </li>
                        </ul>

                        <div class="hidden overflow-x-auto md:block">
                            <table class="min-w-[420px] w-full divide-y divide-line text-left text-sm">
                                <tbody class="divide-y divide-line">
                                    <tr v-for="cat in categories" :key="cat.id" class="hover:bg-surface-muted/40">
                                        <td class="px-3 py-2.5">
                                            <span class="rounded-full border px-2 py-0.5 text-xs font-medium" :class="categoryClass(cat.color)">{{ cat.name }}</span>
                                            <span v-if="cat.admin_only_threads" class="ml-1.5 text-xs text-amber-700 dark:text-amber-300">Admins only</span>
                                            <p v-if="cat.description" class="mt-0.5 truncate text-xs text-ink-subtle">{{ cat.description }}</p>
                                        </td>
                                        <td class="w-16 px-2 py-2.5 text-right text-ink-subtle">{{ cat.threads_count }}</td>
                                        <td class="w-12 px-2 py-2.5 text-right">
                                            <ActionMenu :items="categoryActions(cat)" :label="`Actions for ${cat.name}`" />
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
