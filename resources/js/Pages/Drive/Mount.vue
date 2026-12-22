<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import ActionMenu from '@/Components/ActionMenu.vue';
import { readCsrfHeaders } from '@/echo';
import { useConfirm } from '@/composables/useConfirm';

const { confirm } = useConfirm();

const props = defineProps({
    mount: Object,
    isSuperAdmin: { type: Boolean, default: false },
    allMounts: { type: Array, default: () => [] },
    currentPath: { type: String, default: '' },
    breadcrumbs: { type: Array, default: () => [] },
    entries: { type: Array, default: () => [] },
    counts: { type: Object, default: () => ({ folders: 0, files: 0, total_items: 0 }) },
    pagination: { type: Object, default: () => ({ page: 1, per_page: 60, total: 0, last_page: 1, has_prev: false, has_next: false }) },
    filters: { type: Object, default: () => ({ q: '', sort: 'name', dir: 'asc' }) },
    error: { type: String, default: null },
    maxUploadBytes: { type: Number, default: 100 * 1024 * 1024 },
    maxUploadLabel: { type: String, default: '100 MB' },
    maxRequestBytes: { type: Number, default: 0 },
    maxRequestLabel: { type: String, default: '' },
});

const viewMode = ref('grid');
const searchInput = ref(props.filters.q || '');
const sortField = ref(props.filters.sort || 'name');
const sortDir = ref(props.filters.dir || 'asc');

const isDragging = ref(false);
const fileInputEl = ref(null);
const uploadProgress = ref(null);
const uploadPhase = ref('idle');
const uploadLabel = ref('');
const actionError = ref('');
const actionSuccess = ref('');
let activeUploadXhr = null;
let searchDebounce = null;

// Modals
const showNewFolderModal = ref(false);
const newFolderName = ref('');
const creatingFolder = ref(false);

const renameTarget = ref(null);
const renameValue = ref('');
const savingRename = ref(false);

// Lightbox
const previewItem = ref(null);
const textContent = ref('');
const textTruncated = ref(false);
const textLoading = ref(false);
const textError = ref('');
const videoFailed = ref(false);
const failedThumbs = ref({});
let previewAbort = null;

const canWrite = computed(() => Boolean(props.mount?.effective_writable));
const previewableFiles = computed(() =>
    props.entries.filter((e) => e.type === 'file' && e.preview_kind !== null)
);
const previewIndex = computed(() => {
    if (!previewItem.value) return -1;
    return previewableFiles.value.findIndex((e) => e.path === previewItem.value.path);
});

const badgeClass = (entry) => {
    const k = entry.preview_kind;
    if (k === 'video') return 'border-indigo-200 bg-indigo-50 text-indigo-700 dark:border-indigo-800/60 dark:bg-indigo-950/60 dark:text-indigo-300';
    if (k === 'image') return 'border-accent-line bg-accent-soft text-accent-ink';
    if (k === 'audio') return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/60 dark:text-amber-300';
    if (k === 'pdf') return 'border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/60 dark:text-rose-300';
    if (k === 'text') return 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800/60 dark:bg-sky-950/60 dark:text-sky-300';
    return 'border-line bg-canvas-inset text-ink-muted';
};

const formatBytes = (bytes) => {
    if (!Number.isFinite(bytes) || bytes <= 0) return '0 B';
    if (bytes >= 1024 * 1024 * 1024) return `${(bytes / (1024 * 1024 * 1024)).toFixed(1)} GB`;
    if (bytes >= 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    return `${Math.max(1, Math.round(bytes / 1024))} KB`;
};

const visit = (overrides = {}) => {
    const params = {
        path: overrides.path !== undefined ? overrides.path : props.currentPath,
        q: overrides.q !== undefined ? overrides.q : searchInput.value.trim(),
        sort: overrides.sort !== undefined ? overrides.sort : sortField.value,
        dir: overrides.dir !== undefined ? overrides.dir : sortDir.value,
        page: overrides.page !== undefined ? overrides.page : 1,
    };

    if (!params.path) delete params.path;
    if (!params.q) delete params.q;
    if (params.sort === 'name') delete params.sort;
    if (params.dir === 'asc') delete params.dir;
    if (params.page === 1) delete params.page;

    router.get(`/drive/mounts/${props.mount.id}`, params, {
        preserveScroll: overrides.preserveScroll ?? false,
        preserveState: overrides.preserveState ?? false,
    });
};

const openFolder = (path) => {
    searchInput.value = '';
    visit({ path, q: '', page: 1 });
};

const goUp = () => {
    if (!props.currentPath) return;
    const parts = props.currentPath.split('/');
    parts.pop();
    visit({ path: parts.join('/'), page: 1 });
};

const toggleSortDir = () => {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    visit({ page: 1 });
};

const onSortChange = () => visit({ page: 1 });

watch(searchInput, (val) => {
    window.clearTimeout(searchDebounce);
    searchDebounce = window.setTimeout(() => {
        if (val.trim() !== (props.filters.q || '')) {
            visit({ q: val.trim(), page: 1, preserveState: true, preserveScroll: true });
        }
    }, 320);
});

watch(
    () => props.filters.q,
    (val) => {
        if ((val || '') !== searchInput.value) {
            searchInput.value = val || '';
        }
    }
);

const setViewMode = (mode) => {
    viewMode.value = mode;
    try {
        window.localStorage.setItem('gog_mount_view', mode);
    } catch {}
};

const markThumbFailed = (path) => {
    failedThumbs.value = { ...failedThumbs.value, [path]: true };
};

const canShowThumb = (entry) =>
    Boolean(entry.thumbnail_url) && !failedThumbs.value[entry.path];

// Preview lightbox
const openEntry = (entry) => {
    if (entry.type === 'dir') {
        openFolder(entry.path);
        return;
    }
    if (entry.preview_kind) {
        previewItem.value = entry;
    } else if (entry.download_url) {
        window.location.href = entry.download_url;
    }
};

const stepPreview = (delta) => {
    const idx = previewIndex.value;
    if (idx === -1) return;
    const nextIdx = idx + delta;
    if (nextIdx >= 0 && nextIdx < previewableFiles.value.length) {
        previewItem.value = previewableFiles.value[nextIdx];
    }
};

watch(previewItem, async (item) => {
    if (previewAbort) {
        previewAbort.abort();
        previewAbort = null;
    }
    textContent.value = '';
    textTruncated.value = false;
    textError.value = '';
    textLoading.value = false;
    videoFailed.value = false;

    if (!item || item.preview_kind !== 'text') return;

    textLoading.value = true;
    const controller = new AbortController();
    previewAbort = controller;

    try {
        const res = await fetch(item.stream_url, {
            credentials: 'same-origin',
            signal: controller.signal,
        });
        if (!res.ok) throw new Error(`Could not load preview (HTTP ${res.status}).`);
        textTruncated.value = res.headers.get('X-Preview-Truncated') === '1';
        textContent.value = await res.text();
    } catch (err) {
        if (err?.name !== 'AbortError') {
            textError.value = err?.message || 'Could not load text preview.';
        }
    } finally {
        if (previewAbort === controller) {
            previewAbort = null;
            textLoading.value = false;
        }
    }
});

// Uploads
const handleUploadFiles = async (fileList) => {
    if (!canWrite.value) return;
    const files = Array.from(fileList ?? []);
    if (!files.length) return;

    actionError.value = '';
    actionSuccess.value = '';

    if (files.length > 20) {
        actionError.value = 'Upload up to 20 files at a time.';
        return;
    }

    let totalBytes = 0;
    for (const f of files) {
        if (props.maxUploadBytes > 0 && f.size > props.maxUploadBytes) {
            actionError.value = `"${f.name}" (${formatBytes(f.size)}) exceeds the ${props.maxUploadLabel} upload limit.`;
            return;
        }
        totalBytes += f.size;
    }

    if (props.maxRequestBytes > 0 && totalBytes > props.maxRequestBytes) {
        actionError.value = `Combined upload (${formatBytes(totalBytes)}) exceeds PHP's ${props.maxRequestLabel} request limit.`;
        return;
    }

    const formData = new FormData();
    if (props.currentPath) formData.append('path', props.currentPath);
    files.forEach((f) => formData.append('files[]', f, f.name));

    uploadProgress.value = 0;
    uploadPhase.value = 'uploading';
    uploadLabel.value = files.length === 1 ? files[0].name : `${files.length} files`;

    try {
        const res = await new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.__cancelled = false;
            activeUploadXhr = xhr;
            xhr.open('POST', `/drive/mounts/${props.mount.id}/files`, true);
            xhr.withCredentials = true;
            const headers = readCsrfHeaders(false);
            Object.entries(headers).forEach(([k, v]) => xhr.setRequestHeader(k, v));

            xhr.upload.onprogress = (ev) => {
                if (ev.lengthComputable && ev.total > 0) {
                    const pct = Math.min(100, Math.round((ev.loaded / ev.total) * 100));
                    uploadProgress.value = pct;
                    uploadPhase.value = pct >= 100 ? 'processing' : 'uploading';
                }
            };

            xhr.onload = () => {
                if (activeUploadXhr === xhr) activeUploadXhr = null;
                let data = {};
                try {
                    data = JSON.parse(xhr.responseText || '{}');
                } catch {}
                if (xhr.status >= 200 && xhr.status < 300) {
                    resolve(data);
                } else {
                    const firstFieldError = data?.errors
                        ? Object.values(data.errors).flat().find((m) => typeof m === 'string' && m)
                        : '';
                    const msg =
                        firstFieldError ||
                        data.message ||
                        (xhr.status === 413
                            ? `Upload exceeds server size limit (${props.maxUploadLabel}${props.maxRequestLabel ? ` / ${props.maxRequestLabel} total` : ''}).`
                            : xhr.status === 419
                              ? 'Your session expired — refresh the page and try again.'
                              : `Upload failed (HTTP ${xhr.status}).`);
                    reject(new Error(msg));
                }
            };

            xhr.onabort = () => {
                if (activeUploadXhr === xhr) activeUploadXhr = null;
                const err = new Error('Upload cancelled.');
                err.cancelled = Boolean(xhr.__cancelled);
                reject(err);
            };

            xhr.onerror = () => {
                if (activeUploadXhr === xhr) activeUploadXhr = null;
                reject(new Error('Network error while uploading.'));
            };

            xhr.send(formData);
        });

        actionSuccess.value = res.message || 'Uploaded.';
        router.reload({ only: ['entries', 'counts', 'pagination', 'mount'] });
    } catch (err) {
        if (!err?.cancelled) {
            actionError.value = err?.message || 'Upload failed.';
        }
    } finally {
        activeUploadXhr = null;
        uploadProgress.value = null;
        uploadPhase.value = 'idle';
        uploadLabel.value = '';
    }
};

const onFilePicked = (event) => {
    handleUploadFiles(event.target.files);
    if (event.target) event.target.value = '';
};

const cancelUpload = () => {
    if (activeUploadXhr) {
        activeUploadXhr.__cancelled = true;
        activeUploadXhr.abort();
    }
};

const onDrop = (event) => {
    isDragging.value = false;
    if (!canWrite.value) return;
    handleUploadFiles(event.dataTransfer?.files);
};

// Folder create / Rename / Delete
const submitNewFolder = () => {
    const name = newFolderName.value.trim();
    if (!name || creatingFolder.value) return;
    creatingFolder.value = true;
    router.post(
        `/drive/mounts/${props.mount.id}/folders`,
        { path: props.currentPath, name },
        {
            preserveScroll: true,
            onSuccess: (p) => {
                if (!p?.props?.flash?.error) {
                    showNewFolderModal.value = false;
                    newFolderName.value = '';
                }
            },
            onFinish: () => {
                creatingFolder.value = false;
            },
        }
    );
};

const openRename = (entry) => {
    renameTarget.value = entry;
    renameValue.value = entry.name;
};

const submitRename = () => {
    if (!renameTarget.value || !renameValue.value.trim() || savingRename.value) return;
    savingRename.value = true;
    router.patch(
        `/drive/mounts/${props.mount.id}/rename`,
        { path: renameTarget.value.path, name: renameValue.value.trim() },
        {
            preserveScroll: true,
            onSuccess: (p) => {
                if (!p?.props?.flash?.error) {
                    renameTarget.value = null;
                    renameValue.value = '';
                }
            },
            onFinish: () => {
                savingRename.value = false;
            },
        }
    );
};

const deleteEntry = async (entry) => {
    const ok = await confirm({
        title: entry.type === 'dir' ? `Delete folder "${entry.name}"?` : `Delete "${entry.name}"?`,
        message:
            entry.type === 'dir'
                ? 'This permanently removes the folder and everything inside it from your disk.'
                : 'This permanently deletes the file from your disk.',
        confirmText: 'Delete from disk',
        variant: 'danger',
    });
    if (!ok) return;

    router.delete(`/drive/mounts/${props.mount.id}/item`, {
        data: { path: entry.path },
        preserveScroll: true,
    });
};

const menuItemsFor = (entry) => [
    {
        label: entry.type === 'dir' ? 'Open folder' : entry.preview_kind ? 'Preview' : 'Download',
        onClick: () => openEntry(entry),
    },
    {
        label: 'Download',
        href: entry.download_url,
        download: true,
        show: entry.type === 'file' && Boolean(entry.download_url),
    },
    { divider: true, show: canWrite.value },
    {
        label: 'Rename',
        show: canWrite.value,
        onClick: () => openRename(entry),
    },
    {
        label: 'Delete',
        danger: true,
        show: canWrite.value,
        onClick: () => deleteEntry(entry),
    },
];

const onKeydown = (e) => {
    if (!previewItem.value) return;
    if (e.key === 'Escape') previewItem.value = null;
    else if (e.key === 'ArrowLeft') stepPreview(-1);
    else if (e.key === 'ArrowRight') stepPreview(1);
};

onMounted(() => {
    try {
        const saved = window.localStorage.getItem('gog_mount_view');
        if (saved === 'list' || saved === 'grid') viewMode.value = saved;
    } catch {}
    window.addEventListener('keydown', onKeydown);
});

onBeforeUnmount(() => {
    window.clearTimeout(searchDebounce);
    window.removeEventListener('keydown', onKeydown);
    if (previewAbort) previewAbort.abort();
    if (activeUploadXhr) activeUploadXhr.abort();
});
</script>

<template>
    <AppLayout :title="mount.name">
        <template #actions>
            <input ref="fileInputEl" type="file" multiple class="hidden" @change="onFilePicked" />
            <button
                v-if="canWrite"
                type="button"
                @click="showNewFolderModal = true"
                class="hidden rounded-md border border-line bg-btn-bg px-2.5 py-1.5 text-xs font-medium text-ink hover:bg-btn-hover sm:inline-flex"
            >
                New folder
            </button>
            <button
                v-if="canWrite"
                type="button"
                :disabled="uploadProgress !== null"
                @click="fileInputEl?.click()"
                class="inline-flex rounded-md bg-accent px-2.5 py-1.5 text-xs font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
            >
                Upload
            </button>
        </template>

        <div
            class="relative space-y-3"
            @dragover.prevent="canWrite && (isDragging = true)"
            @dragleave.self="isDragging = false"
            @drop.prevent="onDrop"
        >
            <!-- Drop overlay -->
            <div
                v-if="isDragging && canWrite"
                class="pointer-events-none fixed inset-0 z-40 flex items-center justify-center bg-black/50 p-4 backdrop-blur-xs"
            >
                <div class="rounded-lg border-2 border-dashed border-accent-line bg-surface px-8 py-6 text-center shadow-xl">
                    <p class="text-base font-semibold text-accent-ink">Drop files to upload to "{{ mount.name }}"</p>
                    <p class="mt-1 text-xs text-ink-subtle">Max {{ maxUploadLabel }} per file</p>
                </div>
            </div>

            <!-- Top Bar: Back + Mount switcher + Status -->
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-line bg-surface p-3">
                <div class="flex min-w-0 flex-wrap items-center gap-2">
                    <Link
                        href="/drive"
                        class="inline-flex items-center gap-1 rounded-md border border-line bg-btn-bg px-2.5 py-1 text-xs font-medium text-ink hover:bg-btn-hover"
                    >
                        &larr; Drive
                    </Link>

                    <span
                        v-if="isSuperAdmin"
                        class="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/60 dark:text-amber-300"
                    >
                        Super Admin
                    </span>
                    <span
                        v-else
                        class="rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-xs font-semibold text-sky-800 dark:border-sky-800/60 dark:bg-sky-950/60 dark:text-sky-300"
                    >
                        Shared folder
                    </span>

                    <span
                        class="rounded-full border px-2 py-0.5 text-xs font-semibold"
                        :class="canWrite ? 'border-accent-line bg-accent-soft text-accent-ink' : 'border-line bg-canvas-inset text-ink-muted'"
                    >
                        {{ canWrite ? 'Read & write' : 'Read-only' }}
                    </span>

                    <span v-if="mount.free_space_human" class="text-xs text-ink-subtle">
                        {{ mount.free_space_human }} free
                        <template v-if="mount.total_space_human"> / {{ mount.total_space_human }}</template>
                    </span>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <select
                        v-if="allMounts.length > 1"
                        :value="mount.id"
                        @change="router.get(`/drive/mounts/${$event.target.value}`)"
                        class="rounded-md border border-line bg-canvas px-2 py-1 text-xs text-ink outline-none focus:border-link"
                    >
                        <option v-for="m in allMounts" :key="m.id" :value="m.id">{{ m.name }}</option>
                    </select>
                    <button
                        v-if="canWrite"
                        type="button"
                        @click="showNewFolderModal = true"
                        class="rounded-md border border-line bg-btn-bg px-2.5 py-1 text-xs font-medium text-ink hover:bg-btn-hover sm:hidden"
                    >
                        + Folder
                    </button>
                    <Link
                        v-if="isSuperAdmin"
                        href="/settings"
                        class="text-xs font-medium text-link hover:underline"
                    >
                        Manage in Settings
                    </Link>
                </div>
            </div>

            <!-- Inline feedback banners -->
            <div
                v-if="actionError"
                class="flex items-center justify-between gap-2 rounded-md border border-danger-line bg-danger-soft px-3 py-2 text-xs font-medium text-danger"
            >
                <span class="min-w-0 break-words">{{ actionError }}</span>
                <button type="button" @click="actionError = ''" class="shrink-0 font-bold">&#10005;</button>
            </div>
            <div
                v-if="actionSuccess"
                class="flex items-center justify-between gap-2 rounded-md border border-accent-line bg-accent-soft px-3 py-2 text-xs font-medium text-accent-ink"
            >
                <span class="min-w-0 break-words">{{ actionSuccess }}</span>
                <button type="button" @click="actionSuccess = ''" class="shrink-0 font-bold">&#10005;</button>
            </div>

            <!-- Upload progress -->
            <div v-if="uploadProgress !== null" class="rounded-md border border-line bg-surface p-3 space-y-1.5">
                <div class="flex items-center justify-between gap-2 text-xs font-medium text-ink-muted">
                    <span class="truncate">
                        {{ uploadPhase === 'processing' ? `Saving ${uploadLabel}…` : `Uploading ${uploadLabel} (${uploadProgress}%)` }}
                    </span>
                    <button
                        v-if="uploadPhase !== 'processing'"
                        type="button"
                        @click="cancelUpload"
                        class="shrink-0 font-semibold text-danger hover:underline"
                    >
                        Cancel
                    </button>
                </div>
                <div class="h-1.5 w-full overflow-hidden rounded-full bg-line">
                    <div
                        class="h-full bg-accent transition-all"
                        :class="uploadPhase === 'processing' ? 'animate-pulse' : ''"
                        :style="{ width: `${uploadProgress}%` }"
                    />
                </div>
            </div>

            <!-- Breadcrumbs & Path -->
            <div class="flex flex-wrap items-center justify-between gap-2 px-0.5 text-xs">
                <nav class="flex min-w-0 flex-wrap items-center gap-1" aria-label="Breadcrumb">
                    <button
                        v-if="currentPath"
                        type="button"
                        @click="goUp"
                        class="mr-1 rounded border border-line bg-surface px-1.5 py-0.5 font-medium text-ink hover:bg-surface-muted"
                        title="Go up"
                    >
                        &uarr;
                    </button>
                    <button
                        type="button"
                        @click="openFolder('')"
                        class="rounded px-1.5 py-0.5 font-semibold hover:bg-surface-muted"
                        :class="!currentPath ? 'text-ink' : 'text-link'"
                    >
                        {{ mount.name }}
                    </button>
                    <template v-for="crumb in breadcrumbs" :key="crumb.path">
                        <span class="text-ink-subtle">/</span>
                        <button
                            type="button"
                            @click="openFolder(crumb.path)"
                            class="max-w-[200px] truncate rounded px-1.5 py-0.5 hover:bg-surface-muted"
                            :class="crumb.path === currentPath ? 'font-semibold text-ink' : 'text-link'"
                        >
                            {{ crumb.name }}
                        </button>
                    </template>
                </nav>
                <span v-if="mount.root_path" class="truncate font-mono text-[11px] text-ink-subtle" :title="mount.root_path">
                    {{ counts.folders }} folders &middot; {{ counts.files }} files
                </span>
            </div>

            <!-- Toolbar -->
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-line bg-surface p-2.5">
                <div class="relative min-w-0 flex-1 sm:max-w-xs">
                    <input
                        v-model="searchInput"
                        type="search"
                        placeholder="Filter this folder…"
                        class="w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-sm text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/20"
                    />
                </div>

                <div class="flex items-center gap-1.5">
                    <select
                        v-model="sortField"
                        @change="onSortChange"
                        class="rounded-md border border-line bg-canvas px-2 py-1.5 text-xs text-ink outline-none focus:border-link"
                    >
                        <option value="name">Name</option>
                        <option value="mtime">Modified</option>
                        <option value="size">Size</option>
                        <option value="type">Type</option>
                    </select>
                    <button
                        type="button"
                        @click="toggleSortDir"
                        class="rounded-md border border-line bg-btn-bg px-2 py-1.5 text-xs font-medium text-ink hover:bg-btn-hover"
                        :title="sortDir === 'asc' ? 'Ascending' : 'Descending'"
                    >
                        {{ sortDir === 'asc' ? '↑' : '↓' }}
                    </button>
                    <div class="ml-1 flex overflow-hidden rounded-md border border-line">
                        <button
                            type="button"
                            @click="setViewMode('grid')"
                            class="px-2.5 py-1.5 text-xs font-medium transition"
                            :class="viewMode === 'grid' ? 'bg-accent-soft text-accent-ink' : 'bg-btn-bg text-ink-muted hover:text-ink'"
                        >
                            Grid
                        </button>
                        <button
                            type="button"
                            @click="setViewMode('list')"
                            class="border-l border-line px-2.5 py-1.5 text-xs font-medium transition"
                            :class="viewMode === 'list' ? 'bg-accent-soft text-accent-ink' : 'bg-btn-bg text-ink-muted hover:text-ink'"
                        >
                            List
                        </button>
                    </div>
                </div>
            </div>

            <!-- Error / Empty -->
            <div v-if="error" class="rounded-md border border-danger-line bg-danger-soft p-6 text-center text-sm text-danger">
                {{ error }}
            </div>
            <div
                v-else-if="!entries.length"
                class="rounded-md border border-dashed border-line bg-surface p-10 text-center text-sm text-ink-subtle"
            >
                <template v-if="filters.q">No items matching "{{ filters.q }}" in this folder.</template>
                <template v-else>This folder is empty.</template>
            </div>

            <!-- Grid View -->
            <div
                v-else-if="viewMode === 'grid'"
                class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6"
            >
                <div
                    v-for="entry in entries"
                    :key="entry.path"
                    class="group flex min-w-0 flex-col rounded-md border border-line bg-surface transition hover:border-link/60"
                >
                    <button
                        type="button"
                        @click="openEntry(entry)"
                        class="relative flex aspect-[4/3] w-full items-center justify-center overflow-hidden rounded-t-md border-b border-line bg-canvas-inset text-left"
                    >
                        <template v-if="entry.type === 'dir'">
                            <svg class="h-12 w-12 text-amber-500 dark:text-amber-400" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M3 6.75A2.75 2.75 0 0 1 5.75 4h3.9c.73 0 1.43.29 1.94.8l1.15 1.15c.23.23.54.35.86.35h4.65A2.75 2.75 0 0 1 21 9.05v8.2A2.75 2.75 0 0 1 18.25 20H5.75A2.75 2.75 0 0 1 3 17.25V6.75Z" />
                            </svg>
                        </template>
                        <template v-else-if="canShowThumb(entry)">
                            <img
                                :src="entry.thumbnail_url"
                                :alt="entry.name"
                                loading="lazy"
                                decoding="async"
                                @error="markThumbFailed(entry.path)"
                                class="h-full w-full object-cover transition group-hover:scale-[1.02]"
                            />
                            <span
                                v-if="entry.preview_kind === 'video'"
                                class="absolute inset-0 flex items-center justify-center bg-black/20"
                            >
                                <span class="flex h-9 w-9 items-center justify-center rounded-full bg-black/65 text-white shadow">
                                    &#9654;
                                </span>
                            </span>
                        </template>
                        <template v-else>
                            <span class="rounded border px-2 py-1 font-mono text-xs font-semibold uppercase" :class="badgeClass(entry)">
                                {{ entry.extension.slice(0, 6) }}
                            </span>
                        </template>
                    </button>

                    <div class="flex min-w-0 items-center justify-between gap-1 p-2">
                        <div class="min-w-0 flex-1">
                            <button
                                type="button"
                                @click="openEntry(entry)"
                                class="block w-full truncate text-left text-xs font-semibold text-ink hover:text-link"
                                :title="entry.name"
                            >
                                {{ entry.name }}
                            </button>
                            <p class="truncate text-[11px] text-ink-subtle">
                                <template v-if="entry.type === 'dir'">Folder</template>
                                <template v-else>{{ entry.size_human }}</template>
                                <template v-if="entry.mtime_human"> &middot; {{ entry.mtime_human }}</template>
                            </p>
                        </div>
                        <ActionMenu :items="menuItemsFor(entry)" label="Item actions" />
                    </div>
                </div>
            </div>

            <!-- List View -->
            <div v-else class="overflow-hidden rounded-md border border-line bg-surface">
                <div class="divide-y divide-line">
                    <div
                        v-for="entry in entries"
                        :key="entry.path"
                        class="flex min-w-0 items-center justify-between gap-3 px-3 py-2 transition hover:bg-surface-muted/60"
                    >
                        <button
                            type="button"
                            @click="openEntry(entry)"
                            class="flex min-w-0 flex-1 items-center gap-3 text-left"
                        >
                            <div class="flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded border border-line bg-canvas-inset">
                                <svg v-if="entry.type === 'dir'" class="h-5 w-5 text-amber-500 dark:text-amber-400" fill="currentColor" viewBox="0 0 24 24">
                                    <path d="M3 6.75A2.75 2.75 0 0 1 5.75 4h3.9c.73 0 1.43.29 1.94.8l1.15 1.15c.23.23.54.35.86.35h4.65A2.75 2.75 0 0 1 21 9.05v8.2A2.75 2.75 0 0 1 18.25 20H5.75A2.75 2.75 0 0 1 3 17.25V6.75Z" />
                                </svg>
                                <img
                                    v-else-if="canShowThumb(entry)"
                                    :src="entry.thumbnail_url"
                                    :alt="entry.name"
                                    loading="lazy"
                                    @error="markThumbFailed(entry.path)"
                                    class="h-full w-full object-cover"
                                />
                                <span v-else class="font-mono text-[10px] font-semibold uppercase text-ink-muted">
                                    {{ entry.extension.slice(0, 4) }}
                                </span>
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-ink" :title="entry.name">{{ entry.name }}</p>
                                <p class="truncate text-xs text-ink-subtle sm:hidden">
                                    {{ entry.type === 'dir' ? 'Folder' : entry.size_human }}
                                    <template v-if="entry.mtime_human"> &middot; {{ entry.mtime_human }}</template>
                                </p>
                            </div>
                        </button>
                        <div class="hidden shrink-0 items-center gap-4 text-xs text-ink-subtle sm:flex">
                            <span class="w-20 text-right font-mono">{{ entry.size_human }}</span>
                            <span class="w-28 text-right">{{ entry.mtime_human }}</span>
                        </div>
                        <ActionMenu :items="menuItemsFor(entry)" label="Item actions" />
                    </div>
                </div>
            </div>

            <!-- Pagination -->
            <div v-if="pagination.last_page > 1" class="flex items-center justify-between gap-2 pt-1 text-xs">
                <span class="text-ink-subtle">
                    Page {{ pagination.page }} of {{ pagination.last_page }} ({{ pagination.total }} items)
                </span>
                <div class="flex items-center gap-1.5">
                    <button
                        type="button"
                        :disabled="!pagination.has_prev"
                        @click="visit({ page: pagination.page - 1 })"
                        class="rounded-md border border-line bg-btn-bg px-3 py-1.5 font-medium text-ink hover:bg-btn-hover disabled:opacity-40"
                    >
                        Previous
                    </button>
                    <button
                        type="button"
                        :disabled="!pagination.has_next"
                        @click="visit({ page: pagination.page + 1 })"
                        class="rounded-md border border-line bg-btn-bg px-3 py-1.5 font-medium text-ink hover:bg-btn-hover disabled:opacity-40"
                    >
                        Next
                    </button>
                </div>
            </div>
        </div>

        <!-- Lightbox Modal -->
        <div
            v-if="previewItem"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/85 p-2 backdrop-blur-xs sm:p-4"
            @click.self="previewItem = null"
        >
            <div class="flex max-h-[94dvh] w-full max-w-5xl flex-col overflow-hidden rounded-lg border border-line bg-surface shadow-2xl">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas-inset px-3 py-2.5 sm:px-4">
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-ink">{{ previewItem.name }}</p>
                        <p class="truncate text-xs text-ink-subtle">
                            {{ previewItem.size_human }} &middot; {{ previewItem.mime_type }}
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-1.5">
                        <button
                            v-if="previewIndex > 0"
                            type="button"
                            @click="stepPreview(-1)"
                            class="rounded-md border border-line bg-btn-bg px-2 py-1 text-xs font-medium text-ink hover:bg-btn-hover"
                        >
                            &larr; Prev
                        </button>
                        <button
                            v-if="previewIndex !== -1 && previewIndex < previewableFiles.length - 1"
                            type="button"
                            @click="stepPreview(1)"
                            class="rounded-md border border-line bg-btn-bg px-2 py-1 text-xs font-medium text-ink hover:bg-btn-hover"
                        >
                            Next &rarr;
                        </button>
                        <a
                            :href="previewItem.download_url"
                            download
                            class="rounded-md bg-accent px-3 py-1 text-xs font-semibold text-on-accent hover:bg-accent-hover"
                        >
                            Download
                        </a>
                        <button
                            type="button"
                            @click="previewItem = null"
                            class="rounded-md border border-line bg-btn-bg px-2.5 py-1 text-xs font-medium text-ink hover:bg-btn-hover"
                        >
                            Close
                        </button>
                    </div>
                </div>

                <div v-if="previewItem.preview_kind === 'image'" class="flex min-h-[260px] flex-1 items-center justify-center overflow-auto bg-black/90 p-3">
                    <img :src="previewItem.stream_url" :alt="previewItem.name" class="max-h-[78dvh] max-w-full rounded object-contain" />
                </div>

                <div v-else-if="previewItem.preview_kind === 'video'" class="flex min-h-[260px] flex-1 flex-col items-center justify-center gap-3 overflow-auto bg-black p-3">
                    <video
                        v-if="!videoFailed"
                        :key="previewItem.path"
                        :src="previewItem.stream_url"
                        :poster="canShowThumb(previewItem) ? previewItem.thumbnail_url : undefined"
                        controls
                        autoplay
                        playsinline
                        @error="videoFailed = true"
                        class="max-h-[78dvh] w-full max-w-full"
                    />
                    <div v-else class="text-center text-sm text-gray-300 space-y-2 p-4">
                        <p>This video format or codec cannot play directly in your browser.</p>
                        <a :href="previewItem.download_url" download class="inline-block rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent">
                            Download video
                        </a>
                    </div>
                </div>

                <div v-else-if="previewItem.preview_kind === 'audio'" class="flex flex-1 items-center justify-center bg-canvas p-8">
                    <audio :key="previewItem.path" :src="previewItem.stream_url" controls autoplay class="w-full max-w-md" />
                </div>

                <div v-else-if="previewItem.preview_kind === 'pdf'" class="flex-1 bg-canvas">
                    <iframe :src="`${previewItem.stream_url}#view=FitH`" class="block h-[78dvh] w-full border-0 bg-white" />
                </div>

                <div v-else-if="previewItem.preview_kind === 'text'" class="min-h-[260px] flex-1 overflow-auto bg-canvas p-4">
                    <p v-if="textLoading" class="text-sm text-ink-subtle">Loading text…</p>
                    <p v-else-if="textError" class="text-sm text-danger">{{ textError }}</p>
                    <template v-else>
                        <p v-if="textTruncated" class="mb-2 text-xs text-amber-600 dark:text-amber-400">
                            Showing first 128 KB — download for full file.
                        </p>
                        <pre class="whitespace-pre-wrap break-words rounded-md border border-line bg-surface p-4 font-mono text-xs leading-relaxed text-ink sm:text-sm">{{ textContent }}</pre>
                    </template>
                </div>
            </div>
        </div>

        <!-- New Folder Modal -->
        <div
            v-if="showNewFolderModal"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="showNewFolderModal = false"
        >
            <form @submit.prevent="submitNewFolder" class="w-full max-w-md space-y-3 rounded-md border border-line bg-surface p-4 shadow-xl">
                <h3 class="text-base font-semibold text-ink">New folder</h3>
                <input
                    v-model="newFolderName"
                    type="text"
                    required
                    maxlength="255"
                    placeholder="Folder name"
                    class="w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-sm text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/20"
                />
                <div class="flex justify-end gap-2">
                    <button type="button" @click="showNewFolderModal = false" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm text-ink">Cancel</button>
                    <button type="submit" :disabled="creatingFolder" class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent disabled:opacity-60">
                        {{ creatingFolder ? 'Creating…' : 'Create' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Rename Modal -->
        <div
            v-if="renameTarget"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="renameTarget = null"
        >
            <form @submit.prevent="submitRename" class="w-full max-w-md space-y-3 rounded-md border border-line bg-surface p-4 shadow-xl">
                <h3 class="text-base font-semibold text-ink">Rename item</h3>
                <input
                    v-model="renameValue"
                    type="text"
                    required
                    maxlength="255"
                    class="w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-sm text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/20"
                />
                <div class="flex justify-end gap-2">
                    <button type="button" @click="renameTarget = null" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm text-ink">Cancel</button>
                    <button type="submit" :disabled="savingRename" class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent disabled:opacity-60">
                        {{ savingRename ? 'Saving…' : 'Rename' }}
                    </button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
