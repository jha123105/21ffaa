<script setup>
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import ActionMenu from '@/Components/ActionMenu.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import ForumAttachmentPicker from '@/Components/ForumAttachmentPicker.vue';
import ForumAttachments from '@/Components/ForumAttachments.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { useConfirm } from '@/composables/useConfirm';

const { confirm } = useConfirm();

const props = defineProps({
    canModerate: Boolean,
    canReply: Boolean,
    canEditThread: Boolean,
    canDeleteThread: Boolean,
    categories: Array,
    thread: Object,
    posts: Object,
    maxAttachments: { type: Number, default: 10 },
    maxUploadBytes: { type: Number, default: 0 },
    maxUploadLabel: { type: String, default: '50 MB' },
    maxRequestBytes: { type: Number, default: null },
    maxRequestLabel: { type: String, default: null },
});

const editingThread = ref(false);
const editingPostId = ref(null);

const threadForm = useForm({
    _method: 'patch',
    title: props.thread.title,
    body: props.thread.body,
    category_id: props.thread.category_id,
    attachments: [],
});

const replyForm = useForm({ body: '', attachments: [] });
const editPostForm = useForm({ _method: 'patch', body: '', attachments: [] });

const firstAttachmentError = (errors) => {
    if (!errors) return '';
    if (errors.attachments) return errors.attachments;
    const key = Object.keys(errors).find((k) => k.startsWith('attachments.'));
    return key ? errors[key] : '';
};

const colorBadgeClasses = {
    emerald: 'bg-emerald-50 text-emerald-800 border-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-300 dark:border-emerald-800/60',
    sky: 'bg-sky-50 text-sky-800 border-sky-200 dark:bg-sky-950/60 dark:text-sky-300 dark:border-sky-800/60',
    amber: 'bg-amber-50 text-amber-800 border-amber-200 dark:bg-amber-950/60 dark:text-amber-300 dark:border-amber-800/60',
    rose: 'bg-rose-50 text-rose-700 border-rose-200 dark:bg-rose-950/60 dark:text-rose-300 dark:border-rose-800/60',
    indigo: 'bg-indigo-50 text-indigo-700 border-indigo-200 dark:bg-indigo-950/60 dark:text-indigo-300 dark:border-indigo-800/60',
    slate: 'bg-surface-muted text-ink-muted border-line',
};

const categoryClass = (color) => colorBadgeClasses[color] ?? colorBadgeClasses.slate;

const startEditThread = () => {
    threadForm.clearErrors();
    threadForm._method = 'patch';
    threadForm.title = props.thread.title;
    threadForm.body = props.thread.body;
    threadForm.category_id = props.thread.category_id;
    threadForm.attachments = [];
    editingThread.value = true;
};

const submitEditThread = () => {
    threadForm.post(`/forum/threads/${props.thread.id}`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            editingThread.value = false;
            threadForm.attachments = [];
        },
    });
};

const togglePin = () => router.post(`/forum/threads/${props.thread.id}/pin`, {}, { preserveScroll: true });
const toggleLock = () => router.post(`/forum/threads/${props.thread.id}/lock`, {}, { preserveScroll: true });

const deleteThread = async () => {
    const ok = await confirm({
        title: 'Delete thread?',
        message: 'Delete this thread and all its replies permanently? This cannot be undone.',
        confirmText: 'Delete thread',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/forum/threads/${props.thread.id}`);
};

const threadMenuItems = () => [
    { label: props.thread.is_pinned ? 'Unpin thread' : 'Pin thread', show: props.canModerate, onClick: togglePin },
    { label: props.thread.is_locked ? 'Unlock thread' : 'Lock thread', show: props.canModerate, onClick: toggleLock },
    { label: 'Edit thread', show: props.canEditThread && !editingThread.value, onClick: startEditThread },
    { divider: true, show: props.canDeleteThread },
    { label: 'Delete thread', danger: true, show: props.canDeleteThread, onClick: deleteThread },
];

const submitReply = () => {
    replyForm.post(`/forum/threads/${props.thread.id}/posts`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            replyForm.reset('body');
            replyForm.attachments = [];
        },
    });
};

const startEditPost = (post) => {
    editingPostId.value = post.id;
    editPostForm.clearErrors();
    editPostForm._method = 'patch';
    editPostForm.body = post.body;
    editPostForm.attachments = [];
};

const submitEditPost = (postId) => {
    editPostForm.post(`/forum/posts/${postId}`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            editingPostId.value = null;
            editPostForm.reset('body');
            editPostForm.attachments = [];
        },
    });
};

const removeAttachment = async (attachment) => {
    const ok = await confirm({
        title: 'Remove attachment?',
        message: `Delete "${attachment.original_name}" permanently? This cannot be undone.`,
        confirmText: 'Remove',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/forum/attachments/${attachment.id}`, {
        preserveScroll: true,
        preserveState: true,
    });
};

const deletePost = async (post) => {
    const ok = await confirm({
        title: 'Delete reply?',
        message: 'Delete this reply permanently? This cannot be undone.',
        confirmText: 'Delete reply',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/forum/posts/${post.id}`, { preserveScroll: true });
};

const postMenuItems = (post) => [
    { label: 'Edit reply', show: post.can_edit && editingPostId.value !== post.id, onClick: () => startEditPost(post) },
    { divider: true, show: post.can_edit && post.can_delete },
    { label: 'Delete reply', danger: true, show: post.can_delete, onClick: () => deletePost(post) },
];

const cleanPageLabel = (label) =>
    String(label ?? '')
        .replace(/&laquo;/g, '‹')
        .replace(/&raquo;/g, '›')
        .replace(/&hellip;/g, '…');
</script>

<template>
    <AppLayout :title="thread.title">
        <!-- Issue Header -->
        <div class="mb-3 border-b border-line pb-3">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <h2 class="text-xl font-semibold tracking-tight text-ink">
                    {{ thread.title }}
                    <span class="font-normal text-ink-subtle">#{{ thread.id }}</span>
                </h2>
                <Link href="/forum" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover">
                    &larr; All threads
                </Link>
            </div>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-ink-muted">
                <span
                    class="rounded-full px-2.5 py-0.5 text-xs font-semibold text-white"
                    :class="thread.is_locked ? 'bg-danger' : 'bg-accent'"
                >
                    {{ thread.is_locked ? 'Locked' : 'Open' }}
                </span>
                <span v-if="thread.is_pinned" class="rounded-full border border-accent-line bg-accent-soft px-2 py-0.5 text-xs font-semibold text-accent-ink">
                    Pinned
                </span>
                <Link
                    v-if="thread.category"
                    :href="`/forum?category=${thread.category.slug}`"
                    class="rounded-full border px-2 py-0.5 text-xs font-medium"
                    :class="categoryClass(thread.category.color)"
                >
                    {{ thread.category.name }}
                </Link>
                <span>
                    <strong class="font-semibold text-ink">{{ thread.author_name }}</strong> opened {{ thread.created_at_human }} &middot; {{ thread.posts_count }} replies
                </span>
            </div>
        </div>

        <!-- Original Post Comment Box -->
        <article class="overflow-hidden rounded-md border border-line bg-surface">
            <div class="flex items-center justify-between gap-2 border-b border-line bg-canvas-inset px-3 py-2 text-xs">
                <div class="flex items-center gap-2 text-ink-muted">
                    <UserAvatar :name="thread.author_name" :seed="thread.author_name" size="xs" :src="thread.author_avatar_url ?? ''" />
                    <strong class="font-semibold text-ink">{{ thread.author_name }}</strong>
                    <span v-if="thread.author_role_label" class="rounded-full border border-line bg-surface px-1.5 py-0 text-xs font-medium">{{ thread.author_role_label }}</span>
                    <span :title="thread.created_at_full">{{ thread.created_at_human }}</span>
                    <span v-if="thread.is_edited" class="italic" :title="`Edited ${thread.edited_at_full}`">(edited)</span>
                </div>
                <ActionMenu
                    v-if="canModerate || canEditThread || canDeleteThread"
                    :items="threadMenuItems()"
                    label="Thread actions"
                />
            </div>

            <div v-if="!editingThread" class="whitespace-pre-wrap break-words p-4 text-base leading-relaxed text-ink">
                {{ thread.body }}
            </div>

            <form v-else @submit.prevent="submitEditThread" class="space-y-3 p-4">
                <div v-if="canModerate && categories.length">
                    <select v-model="threadForm.category_id" class="block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base sm:text-sm text-ink outline-none focus:border-link sm:w-64">
                        <option v-for="cat in categories" :key="cat.id" :value="cat.id" class="bg-surface text-ink">{{ cat.name }}</option>
                    </select>
                </div>
                <input v-model="threadForm.title" type="text" required class="block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base sm:text-sm text-ink outline-none focus:border-link" />
                <p v-if="threadForm.errors.title" class="text-xs text-danger">{{ threadForm.errors.title }}</p>
                <textarea v-model="threadForm.body" rows="5" required class="block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base sm:text-sm text-ink outline-none focus:border-link" />
                <p v-if="threadForm.errors.body" class="text-xs text-danger">{{ threadForm.errors.body }}</p>
                <ForumAttachmentPicker
                    v-model="threadForm.attachments"
                    :max-attachments="maxAttachments"
                    :max-upload-bytes="maxUploadBytes"
                    :max-upload-label="maxUploadLabel"
                    :max-request-bytes="maxRequestBytes"
                    :max-request-label="maxRequestLabel"
                    :existing-count="(thread.attachments || []).length"
                    :error="firstAttachmentError(threadForm.errors)"
                    button-label="Add files"
                />
                <div class="flex justify-end gap-2">
                    <button type="button" @click="editingThread = false" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink">Cancel</button>
                    <button type="submit" :disabled="threadForm.processing" class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60">
                        {{ threadForm.processing ? (threadForm.progress ? `Saving ${threadForm.progress.percentage}%` : 'Saving…') : 'Update' }}
                    </button>
                </div>
            </form>

            <ForumAttachments
                :attachments="thread.attachments || []"
                :can-remove="editingThread"
                @remove="removeAttachment"
            />
        </article>

        <!-- Replies Timeline -->
        <section class="mt-3 space-y-3">
            <article
                v-for="(post, idx) in posts.data"
                :key="post.id"
                class="overflow-hidden rounded-md border border-line bg-surface"
            >
                <div class="flex items-center justify-between gap-2 border-b border-line bg-canvas-inset px-3 py-2 text-xs">
                    <div class="flex flex-wrap items-center gap-2 text-ink-muted">
                        <UserAvatar :name="post.author_name" :seed="post.author_name" size="xs" :src="post.author_avatar_url ?? ''" />
                        <strong class="font-semibold text-ink">{{ post.author_name }}</strong>
                        <span v-if="post.author_role_label" class="rounded-full border border-line bg-surface px-1.5 py-0 text-xs font-medium">{{ post.author_role_label }}</span>
                        <span :title="post.created_at_full">{{ post.created_at_human }}</span>
                        <span v-if="post.is_edited" class="italic" :title="`Edited ${post.edited_at_full}`">(edited)</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="font-mono text-xs text-ink-subtle">#{{ (posts.from ?? 1) + idx }}</span>
                        <ActionMenu v-if="post.can_edit || post.can_delete" :items="postMenuItems(post)" label="Reply actions" />
                    </div>
                </div>

                <div v-if="editingPostId !== post.id" class="whitespace-pre-wrap break-words p-4 text-base leading-relaxed text-ink">
                    {{ post.body }}
                </div>

                <form v-else @submit.prevent="submitEditPost(post.id)" class="space-y-2 p-4">
                    <textarea v-model="editPostForm.body" rows="4" required class="block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base sm:text-sm text-ink outline-none focus:border-link" />
                    <p v-if="editPostForm.errors.body" class="text-xs text-danger">{{ editPostForm.errors.body }}</p>
                    <ForumAttachmentPicker
                        v-model="editPostForm.attachments"
                        :max-attachments="maxAttachments"
                        :max-upload-bytes="maxUploadBytes"
                        :max-upload-label="maxUploadLabel"
                        :max-request-bytes="maxRequestBytes"
                        :max-request-label="maxRequestLabel"
                        :existing-count="(post.attachments || []).length"
                        :error="firstAttachmentError(editPostForm.errors)"
                        button-label="Add files"
                    />
                    <div class="flex justify-end gap-2">
                        <button type="button" @click="editingPostId = null" class="rounded-md border border-line bg-btn-bg px-3 py-1 text-sm font-medium text-ink">Cancel</button>
                        <button type="submit" :disabled="editPostForm.processing" class="rounded-md bg-accent px-3.5 py-1 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60">
                            {{ editPostForm.processing ? (editPostForm.progress ? `Saving ${editPostForm.progress.percentage}%` : 'Saving…') : 'Save' }}
                        </button>
                    </div>
                </form>

                <ForumAttachments
                    :attachments="post.attachments || []"
                    :can-remove="editingPostId === post.id"
                    @remove="removeAttachment"
                />
            </article>

            <div v-if="posts.last_page > 1" class="flex flex-wrap justify-end gap-1 text-xs">
                <template v-for="(link, idx) in posts.links" :key="idx">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        class="rounded-md border px-2 py-0.5 font-medium"
                        :class="link.active ? 'border-link bg-link text-white' : 'border-line bg-surface text-ink-muted hover:text-ink'"
                    >
                        {{ cleanPageLabel(link.label) }}
                    </Link>
                    <span v-else class="rounded-md border border-line px-2 py-0.5 text-ink-subtle/40">{{ cleanPageLabel(link.label) }}</span>
                </template>
            </div>
        </section>

        <!-- Reply Composer Box -->
        <section class="mt-4 overflow-hidden rounded-md border border-line bg-surface">
            <div class="border-b border-line bg-canvas-inset px-3 py-2 text-sm font-semibold text-ink">
                Add a reply
            </div>
            <div v-if="!canReply" class="p-4 text-center text-xs text-ink-subtle">
                This thread is locked. Only Admins and Super Admins can reply.
            </div>
            <form v-else @submit.prevent="submitReply" class="space-y-2.5 p-3">
                <textarea
                    v-model="replyForm.body"
                    rows="3"
                    required
                    placeholder="Leave a comment…"
                    class="block w-full rounded-md border border-line bg-canvas px-3 py-2 text-base text-ink outline-none focus:border-link sm:text-sm"
                />
                <p v-if="replyForm.errors.body" class="text-xs text-danger">{{ replyForm.errors.body }}</p>
                <ForumAttachmentPicker
                    v-model="replyForm.attachments"
                    :max-attachments="maxAttachments"
                    :max-upload-bytes="maxUploadBytes"
                    :max-upload-label="maxUploadLabel"
                    :max-request-bytes="maxRequestBytes"
                    :max-request-label="maxRequestLabel"
                    :error="firstAttachmentError(replyForm.errors)"
                />
                <div class="flex items-center justify-between">
                    <span v-if="thread.is_locked && canModerate" class="text-xs text-amber-700 dark:text-amber-300">Moderator override</span>
                    <span v-else />
                    <button type="submit" :disabled="replyForm.processing" class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60">
                        {{ replyForm.processing ? (replyForm.progress ? `Posting ${replyForm.progress.percentage}%` : 'Posting…') : 'Comment' }}
                    </button>
                </div>
            </form>
        </section>
    </AppLayout>
</template>
