<script setup>
import { computed, ref, watch } from "vue";
import { Link, router, useForm } from "@inertiajs/vue3";
import ActionMenu from "@/Components/ActionMenu.vue";
import AppLayout from "@/Layouts/AppLayout.vue";
import { useConfirm } from "@/composables/useConfirm";

const { confirm } = useConfirm();

const props = defineProps({
    isAdmin: Boolean,
    currentUserId: Number,
    search: String,
    canCreateFolder: Boolean,
    canUploadHere: Boolean,
    maxUploadLabel: String,
    maxUploadBytes: Number,
    phpPostMaxBytes: Number,
    maxUploadCappedByPhp: Boolean,
    currentFolder: Object,
    breadcrumbs: Array,
    sharedFolders: Array,
    folders: Array,
    files: Array,
    folderPermissions: Array,
    assignableUsers: Array,
    isSuperAdmin: { type: Boolean, default: false },
    mountedDirectories: { type: Array, default: () => [] },
});

const readStored = (key, fallback) => {
    try {
        return window.localStorage.getItem(key) || fallback;
    } catch {
        return fallback;
    }
};

const writeStored = (key, value) => {
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // Ignore storage errors in private/restricted browsers
    }
};

const viewMode = ref(readStored("gog.drive.viewMode", "grid"));
const sortBy = ref(readStored("gog.drive.sortBy", "newest"));
const typeFilter = ref("all");
const uploaderFilter = ref("all");
const searchInput = ref(props.search ?? "");
const isDragging = ref(false);
const failedThumbs = ref({});

watch(viewMode, (v) => writeStored("gog.drive.viewMode", v));
watch(sortBy, (v) => writeStored("gog.drive.sortBy", v));
watch(
    () => props.currentFolder?.id,
    () => {
        typeFilter.value = "all";
        uploaderFilter.value = "all";
    },
);

const showFolderModal = ref(false);
const editingFolder = ref(null);
const showUploadModal = ref(false);
const showPermissionsModal = ref(false);
const previewFile = ref(null);
const renamingFile = ref(null);

const folderForm = useForm({
    name: "",
    visibility: "restricted",
    parent_id: null,
});

const uploadForm = useForm({
    folder_id: null,
    files: [],
});

const permissionForm = useForm({
    user_id: "",
    can_view: true,
    can_upload: false,
});

const renameFileForm = useForm({
    original_name: "",
});

const fileInputRef = ref(null);

const uploadErrors = computed(() =>
    Object.values(uploadForm.errors ?? {}).filter(Boolean),
);

const folderList = computed(() => props.folders ?? []);
const fileList = computed(() => props.files ?? []);
const sharedList = computed(() => props.sharedFolders ?? []);
const permissionList = computed(() => props.folderPermissions ?? []);
const breadcrumbList = computed(() => props.breadcrumbs ?? []);

const canManageAnyFolder = computed(
    () => props.isAdmin || folderList.value.some((f) => f.can_manage),
);

const categoryMeta = [
    { id: "image", label: "Images" },
    { id: "video", label: "Videos" },
    { id: "audio", label: "Audio" },
    { id: "document", label: "Docs" },
    { id: "code", label: "Code & Text" },
    { id: "archive", label: "Archives" },
    { id: "other", label: "Other" },
];

const categoryCounts = computed(() => {
    const counts = {};
    for (const file of fileList.value) {
        const key = file.category || "other";
        counts[key] = (counts[key] || 0) + 1;
    }
    return counts;
});

const filterChips = computed(() => {
    const chips = [
        {
            id: "all",
            label: "All",
            count: folderList.value.length + fileList.value.length,
        },
    ];
    if (folderList.value.length > 0 || typeFilter.value === "folders") {
        chips.push({
            id: "folders",
            label: "Folders",
            count: folderList.value.length,
        });
    }
    for (const meta of categoryMeta) {
        const count = categoryCounts.value[meta.id] || 0;
        if (count > 0 || typeFilter.value === meta.id) {
            chips.push({ id: meta.id, label: meta.label, count });
        }
    }
    return chips;
});

const availableUploaders = computed(() => {
    const map = new Map();
    for (const file of fileList.value) {
        if (file.uploaded_by_id != null && !map.has(file.uploaded_by_id)) {
            map.set(file.uploaded_by_id, file.uploaded_by || "User");
        }
    }
    return Array.from(map.entries())
        .map(([id, name]) => ({ id, name }))
        .sort((a, b) => a.name.localeCompare(b.name));
});

const hasActiveFilter = computed(
    () => typeFilter.value !== "all" || uploaderFilter.value !== "all",
);

const resetFilters = () => {
    typeFilter.value = "all";
    uploaderFilter.value = "all";
};

const filteredFolders = computed(() => {
    if (typeFilter.value !== "all" && typeFilter.value !== "folders") return [];
    if (uploaderFilter.value !== "all") return [];

    const items = [...folderList.value];
    if (sortBy.value === "name_desc") {
        items.sort((a, b) => b.name.localeCompare(a.name));
    } else if (sortBy.value === "newest") {
        items.sort(
            (a, b) =>
                (b.updated_at_ts || 0) - (a.updated_at_ts || 0) ||
                a.name.localeCompare(b.name),
        );
    } else if (sortBy.value === "oldest") {
        items.sort(
            (a, b) =>
                (a.updated_at_ts || 0) - (b.updated_at_ts || 0) ||
                a.name.localeCompare(b.name),
        );
    } else {
        items.sort((a, b) => a.name.localeCompare(b.name));
    }
    return items;
});

const filteredFiles = computed(() => {
    if (typeFilter.value === "folders") return [];

    let items = fileList.value.filter((file) => {
        if (
            typeFilter.value !== "all" &&
            (file.category || "other") !== typeFilter.value
        ) {
            return false;
        }
        if (uploaderFilter.value === "me") {
            return file.uploaded_by_id === props.currentUserId;
        }
        if (uploaderFilter.value !== "all") {
            return String(file.uploaded_by_id) === String(uploaderFilter.value);
        }
        return true;
    });

    items = [...items];
    switch (sortBy.value) {
        case "oldest":
            items.sort(
                (a, b) => (a.created_at_ts || 0) - (b.created_at_ts || 0),
            );
            break;
        case "name_asc":
            items.sort((a, b) =>
                a.original_name.localeCompare(b.original_name),
            );
            break;
        case "name_desc":
            items.sort((a, b) =>
                b.original_name.localeCompare(a.original_name),
            );
            break;
        case "size_desc":
            items.sort((a, b) => (b.size_bytes || 0) - (a.size_bytes || 0));
            break;
        case "size_asc":
            items.sort((a, b) => (a.size_bytes || 0) - (b.size_bytes || 0));
            break;
        default:
            items.sort(
                (a, b) => (b.created_at_ts || 0) - (a.created_at_ts || 0),
            );
            break;
    }

    return items;
});

const totalVisibleCount = computed(
    () => filteredFolders.value.length + filteredFiles.value.length,
);

const thumbKey = (file) => `${file.id}-${file.thumbnail_url}`;
const showThumb = (file) =>
    Boolean(file.thumbnail_url) && !failedThumbs.value[thumbKey(file)];
const markThumbFailed = (file) => {
    failedThumbs.value[thumbKey(file)] = true;
};

const previewableFiles = computed(() =>
    filteredFiles.value.filter((f) => f.can_preview),
);
const previewIndex = computed(() => {
    if (!previewFile.value) return -1;
    return previewableFiles.value.findIndex(
        (f) => f.id === previewFile.value.id,
    );
});
const stepPreview = (delta) => {
    const list = previewableFiles.value;
    if (list.length < 2 || previewIndex.value < 0) return;
    const next = (previewIndex.value + delta + list.length) % list.length;
    previewFile.value = list[next];
};

const isFileOversized = (file) =>
    (props.maxUploadBytes || 0) > 0 && file.size > props.maxUploadBytes;
const oversizedCount = computed(
    () => uploadForm.files.filter(isFileOversized).length,
);
const totalQueuedBytes = computed(() =>
    uploadForm.files.reduce((sum, f) => sum + (f.size || 0), 0),
);
const batchExceedsPostLimit = computed(
    () =>
        (props.phpPostMaxBytes || 0) > 0 &&
        totalQueuedBytes.value > props.phpPostMaxBytes,
);
const canSubmitUpload = computed(
    () =>
        !uploadForm.processing &&
        uploadForm.files.length > 0 &&
        uploadForm.files.length <= 20 &&
        oversizedCount.value === 0 &&
        !batchExceedsPostLimit.value,
);

const applySearch = () => {
    router.get(
        "/drive",
        { search: searchInput.value.trim() || undefined },
        { preserveState: true, replace: true },
    );
};

const clearSearch = () => {
    searchInput.value = "";
    resetFilters();
    router.get("/drive", {}, { preserveState: true, replace: true });
};

const openCreateFolder = () => {
    editingFolder.value = null;
    folderForm.clearErrors();
    folderForm.name = "";
    folderForm.visibility = "restricted";
    folderForm.parent_id = props.currentFolder?.id ?? null;
    showFolderModal.value = true;
};

const openEditFolder = (folder) => {
    editingFolder.value = folder;
    folderForm.clearErrors();
    folderForm.name = folder.name;
    folderForm.visibility = folder.visibility;
    folderForm.parent_id = props.currentFolder?.id ?? null;
    showFolderModal.value = true;
};

const submitFolder = () => {
    if (editingFolder.value) {
        folderForm.patch(`/drive/folders/${editingFolder.value.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showFolderModal.value = false;
                editingFolder.value = null;
            },
        });
        return;
    }

    folderForm.post("/drive/folders", {
        preserveScroll: true,
        onSuccess: () => {
            showFolderModal.value = false;
            folderForm.reset();
        },
    });
};

const deleteFolder = async (folder) => {
    const ok = await confirm({
        title: "Delete folder?",
        message: `Delete folder "${folder.name}" and ALL files and subfolders inside it? This cannot be undone.`,
        confirmText: "Delete folder",
        variant: "danger",
    });
    if (!ok) return;
    router.delete(`/drive/folders/${folder.id}`, { preserveScroll: true });
};

const openUploadModal = () => {
    uploadForm.clearErrors();
    uploadForm.folder_id = props.currentFolder?.id ?? null;
    uploadForm.files = [];
    if (fileInputRef.value) fileInputRef.value.value = "";
    showUploadModal.value = true;
};

const onFilesSelected = (event) => {
    uploadForm.clearErrors();
    uploadForm.files = Array.from(event.target.files ?? []);
};

const removeQueuedFile = (index) => {
    uploadForm.files = uploadForm.files.filter((_, i) => i !== index);
};

const onDragLeave = (event) => {
    if (!event.currentTarget.contains(event.relatedTarget)) {
        isDragging.value = false;
    }
};

const onDrop = (event) => {
    isDragging.value = false;
    if (!props.canUploadHere) return;
    const dropped = Array.from(event.dataTransfer?.files ?? []);
    if (!dropped.length) return;
    uploadForm.clearErrors();
    uploadForm.folder_id = props.currentFolder?.id ?? null;
    uploadForm.files = dropped;
    showUploadModal.value = true;
};

const submitUpload = () => {
    if (!canSubmitUpload.value) return;
    uploadForm.folder_id = props.currentFolder?.id ?? null;
    uploadForm.post("/drive/files", {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            showUploadModal.value = false;
            uploadForm.reset();
            if (fileInputRef.value) fileInputRef.value.value = "";
        },
    });
};

const openRenameFile = (file) => {
    renamingFile.value = file;
    renameFileForm.clearErrors();
    renameFileForm.original_name = file.original_name;
};

const submitRenameFile = () => {
    if (!renamingFile.value) return;
    renameFileForm.patch(`/drive/files/${renamingFile.value.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            renamingFile.value = null;
            renameFileForm.reset();
        },
    });
};

const deleteFile = async (file) => {
    const ok = await confirm({
        title: "Delete file?",
        message: `Delete "${file.original_name}" permanently from private storage? This cannot be undone.`,
        confirmText: "Delete file",
        variant: "danger",
    });
    if (!ok) return;
    router.delete(`/drive/files/${file.id}`, { preserveScroll: true });
};

const onToggleUploadPerm = () => {
    if (permissionForm.can_upload) permissionForm.can_view = true;
};

const submitPermission = () => {
    if (!props.currentFolder) return;
    permissionForm.put(`/drive/folders/${props.currentFolder.id}/permissions`, {
        preserveScroll: true,
        onSuccess: () => {
            permissionForm.reset();
            permissionForm.can_view = true;
            permissionForm.can_upload = false;
        },
    });
};

const editExistingPermission = (perm) => {
    permissionForm.user_id = perm.user_id;
    permissionForm.can_view = perm.can_view;
    permissionForm.can_upload = perm.can_upload;
};

const removePermission = async (perm) => {
    if (!props.currentFolder) return;
    const ok = await confirm({
        title: "Remove permission?",
        message: `Remove custom permission for ${perm.user_name}?`,
        confirmText: "Remove",
        variant: "warning",
    });
    if (!ok) return;
    router.delete(
        `/drive/folders/${props.currentFolder.id}/permissions/${perm.id}`,
        {
            preserveScroll: true,
        },
    );
};

const folderActions = (folder) => [
    { label: "Open folder", href: `/drive?folder=${folder.id}` },
    { divider: true, show: Boolean(folder.can_manage) },
    {
        label: "Edit folder",
        show: Boolean(folder.can_manage),
        onClick: () => openEditFolder(folder),
    },
    {
        label: "Delete folder",
        danger: true,
        show: Boolean(folder.can_manage),
        onClick: () => deleteFolder(folder),
    },
];

const fileActions = (file) => {
    const items = [];
    if (file.can_preview) {
        items.push({
            label: "Preview",
            onClick: () => {
                previewFile.value = file;
            },
        });
    }
    items.push({ label: "Download", href: file.download_url, download: true });
    if (file.can_rename || file.can_delete) items.push({ divider: true });
    if (file.can_rename)
        items.push({ label: "Rename", onClick: () => openRenameFile(file) });
    if (file.can_delete)
        items.push({
            label: "Delete",
            danger: true,
            onClick: () => deleteFile(file),
        });
    return items;
};

const permissionActions = (perm) => [
    { label: "Edit access", onClick: () => editExistingPermission(perm) },
    { divider: true },
    {
        label: "Remove access",
        danger: true,
        onClick: () => removePermission(perm),
    },
];

const formatBytes = (bytes) => {
    if (!bytes || bytes < 1024) return `${bytes || 0} B`;
    const kb = bytes / 1024;
    if (kb < 1024) return `${kb.toFixed(1)} KB`;
    const mb = kb / 1024;
    if (mb < 1024) return `${mb.toFixed(1)} MB`;
    return `${(mb / 1024).toFixed(2)} GB`;
};

const extBadgeClass = (file) => {
    const ext = (file.extension || "").toLowerCase();
    if (file.category === "image")
        return "border-accent-line bg-accent-soft text-accent-ink";
    if (ext === "pdf")
        return "border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300";
    if (["xls", "xlsx", "ods", "csv"].includes(ext))
        return "border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300";
    if (["ppt", "pptx", "odp"].includes(ext))
        return "border-orange-200 bg-orange-50 text-orange-700 dark:border-orange-800/60 dark:bg-orange-950/50 dark:text-orange-300";
    if (["doc", "docx", "odt", "rtf"].includes(ext))
        return "border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-800/60 dark:bg-blue-950/50 dark:text-blue-300";
    if (file.category === "video")
        return "border-indigo-200 bg-indigo-50 text-indigo-700 dark:border-indigo-800/60 dark:bg-indigo-950/50 dark:text-indigo-300";
    if (file.category === "audio")
        return "border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300";
    if (file.category === "code")
        return "border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800/60 dark:bg-sky-950/50 dark:text-sky-300";
    if (file.category === "archive")
        return "border-purple-200 bg-purple-50 text-purple-700 dark:border-purple-800/60 dark:bg-purple-950/50 dark:text-purple-300";
    return "border-line bg-canvas-inset text-ink-muted";
};

const tileTintClass = (file) => {
    const ext = (file.extension || "").toLowerCase();
    if (file.category === "image") return "bg-accent-soft/40 text-accent-ink";
    if (ext === "pdf") return "bg-rose-500/10 text-rose-600 dark:text-rose-400";
    if (["xls", "xlsx", "ods", "csv"].includes(ext))
        return "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400";
    if (["ppt", "pptx", "odp"].includes(ext))
        return "bg-orange-500/10 text-orange-600 dark:text-orange-400";
    if (["doc", "docx", "odt", "rtf"].includes(ext))
        return "bg-blue-500/10 text-blue-600 dark:text-blue-400";
    if (file.category === "video")
        return "bg-indigo-500/10 text-indigo-600 dark:text-indigo-400";
    if (file.category === "audio")
        return "bg-amber-500/10 text-amber-600 dark:text-amber-400";
    if (file.category === "code")
        return "bg-sky-500/10 text-sky-600 dark:text-sky-400";
    if (file.category === "archive")
        return "bg-purple-500/10 text-purple-600 dark:text-purple-400";
    return "bg-canvas-inset text-ink-muted";
};

const visibilityBadgeClass = (visibility) =>
    visibility === "members"
        ? "border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800/60 dark:bg-sky-950/50 dark:text-sky-300"
        : "border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300";
</script>

<template>
    <AppLayout
        :title="currentFolder ? `Drive — ${currentFolder.name}` : 'Drive'"
    >
        <div
            @dragover.prevent="canUploadHere && (isDragging = true)"
            @dragleave="onDragLeave"
            @drop.prevent="onDrop"
            class="relative space-y-4"
        >
            <!-- Drag Overlay -->
            <div
                v-if="isDragging && canUploadHere"
                class="pointer-events-none fixed inset-0 z-40 flex items-center justify-center bg-black/45 p-4 backdrop-blur-xs"
            >
                <div
                    class="rounded-md border-2 border-dashed border-accent-line bg-surface px-8 py-6 text-center shadow-xl"
                >
                    <p class="text-base font-semibold text-accent-ink">
                        Drop files to upload
                    </p>
                    <p class="mt-1 text-xs text-ink-subtle">
                        Into
                        {{ currentFolder ? currentFolder.name : "My Drive" }}
                        (max {{ maxUploadLabel }} per file)
                    </p>
                </div>
            </div>

            <!-- Super Admin Custom Directories -->
            <section
                v-if="!currentFolder && ((mountedDirectories?.length ?? 0) > 0 || (isSuperAdmin && !search))"
                class="overflow-hidden rounded-md border border-line bg-surface"
            >
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas-inset px-3.5 py-2 sm:px-4">
                    <div class="flex min-w-0 items-center gap-2">
                        <h2 class="text-sm font-semibold text-ink">{{ isSuperAdmin ? 'Custom directories' : 'Shared directories' }}</h2>
                        <span
                            v-if="isSuperAdmin"
                            class="rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-semibold leading-none text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/60 dark:text-amber-300"
                        >
                            Super Admin
                        </span>
                        <span
                            v-else
                            class="rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-[11px] font-semibold leading-none text-sky-800 dark:border-sky-800/60 dark:bg-sky-950/60 dark:text-sky-300"
                        >
                            Shared with you
                        </span>
                    </div>
                    <Link v-if="isSuperAdmin" href="/settings" class="text-xs font-medium text-link hover:underline">
                        Manage in Settings
                    </Link>
                </div>

                <div
                    v-if="mountedDirectories && mountedDirectories.length"
                    class="grid grid-cols-1 gap-2.5 p-3 sm:grid-cols-2 sm:px-4 lg:grid-cols-3"
                >
                    <Link
                        v-for="mount in mountedDirectories"
                        :key="mount.id"
                        :href="mount.url"
                        class="group flex min-w-0 items-center gap-3 rounded-md border border-line bg-canvas p-3 transition hover:border-link/60 hover:bg-surface-muted/40"
                    >
                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-md border border-line bg-surface">
                            <svg class="h-5 w-5 text-amber-500 dark:text-amber-400" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path d="M3 6.75A2.75 2.75 0 0 1 5.75 4h3.9c.73 0 1.43.29 1.94.8l1.15 1.15c.23.23.54.35.86.35h4.65A2.75 2.75 0 0 1 21 9.05v8.2A2.75 2.75 0 0 1 18.25 20H5.75A2.75 2.75 0 0 1 3 17.25V6.75Z" />
                            </svg>
                        </div>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center gap-1.5">
                                <p class="truncate text-sm font-semibold text-ink group-hover:text-link">{{ mount.name }}</p>
                                <span
                                    v-if="!mount.accessible"
                                    class="shrink-0 rounded-full border border-danger-line bg-danger-soft px-1.5 py-0.5 text-[10px] font-semibold leading-none text-danger"
                                >
                                    Offline
                                </span>
                                <span
                                    v-else
                                    class="shrink-0 rounded-full border px-1.5 py-0.5 text-[10px] font-semibold leading-none"
                                    :class="
                                        mount.effective_writable
                                            ? 'border-accent-line bg-accent-soft text-accent-ink'
                                            : 'border-line bg-surface text-ink-muted'
                                    "
                                >
                                    {{ mount.effective_writable ? 'RW' : 'RO' }}
                                </span>
                            </div>
                            <p v-if="mount.root_path" class="truncate font-mono text-[11px] text-ink-subtle" :title="mount.root_path">
                                {{ mount.root_path }}
                            </p>
                            <p v-else class="truncate text-[11px] text-ink-subtle">
                                {{ mount.effective_writable ? 'Read & write access' : 'Read-only access' }}
                            </p>
                            <p v-if="mount.free_space_human" class="truncate text-[11px] text-ink-muted">
                                {{ mount.free_space_human }} free
                                <template v-if="mount.total_space_human"> / {{ mount.total_space_human }}</template>
                            </p>
                        </div>
                    </Link>
                </div>

                <div v-else class="flex flex-wrap items-center justify-between gap-2 px-3.5 py-3 text-xs text-ink-muted sm:px-4">
                    <span>Mount an existing local media folder directly in Drive without moving or copying files.</span>
                    <Link
                        href="/settings"
                        class="shrink-0 rounded-md border border-line bg-btn-bg px-2.5 py-1 font-medium text-ink hover:bg-btn-hover"
                    >
                        Add custom directory
                    </Link>
                </div>
            </section>

            <!-- Header & Toolbar Card -->
            <section
                class="overflow-hidden rounded-md border border-line bg-surface"
            >
                <!-- Breadcrumb & Status Strip -->
                <div
                    class="flex flex-col gap-2 border-b border-line bg-canvas-inset px-3.5 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:px-4"
                >
                    <nav
                        class="flex min-w-0 flex-wrap items-center gap-1 text-sm font-medium text-ink-subtle"
                        aria-label="Breadcrumb"
                    >
                        <Link
                            href="/drive"
                            class="inline-flex items-center gap-1.5 rounded-md px-1.5 py-0.5 hover:bg-surface-muted hover:text-ink"
                            :class="
                                !currentFolder && !search
                                    ? 'font-semibold text-ink'
                                    : ''
                            "
                        >
                            <svg
                                class="h-4 w-4 shrink-0 text-ink-muted"
                                fill="none"
                                viewBox="0 0 24 24"
                                stroke="currentColor"
                                stroke-width="1.8"
                            >
                                <path
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z"
                                />
                            </svg>
                            <span>My Drive</span>
                        </Link>
                        <template
                            v-for="crumb in breadcrumbList"
                            :key="crumb.id"
                        >
                            <span class="text-ink-subtle">/</span>
                            <Link
                                :href="`/drive?folder=${crumb.id}`"
                                class="max-w-[180px] truncate rounded-md px-1.5 py-0.5 hover:bg-surface-muted hover:text-ink"
                                :class="
                                    crumb.id === currentFolder?.id
                                        ? 'font-semibold text-ink'
                                        : ''
                                "
                            >
                                {{ crumb.name }}
                            </Link>
                        </template>
                        <template v-if="search">
                            <span class="text-ink-subtle">/</span>
                            <span class="truncate font-semibold text-accent-ink"
                                >Search: "{{ search }}"</span
                            >
                        </template>
                    </nav>

                    <div class="flex shrink-0 flex-wrap items-center gap-1.5">
                        <span
                            v-if="currentFolder"
                            class="inline-flex rounded-full border px-2 py-0.5 text-xs font-medium leading-none"
                            :class="
                                visibilityBadgeClass(currentFolder.visibility)
                            "
                        >
                            {{
                                currentFolder.visibility === "members"
                                    ? "All Members (View)"
                                    : "Restricted"
                            }}
                        </span>
                        <span
                            class="inline-flex rounded-full border px-2 py-0.5 text-xs font-medium leading-none"
                            :class="
                                canUploadHere
                                    ? 'border-accent-line bg-accent-soft text-accent-ink'
                                    : 'border-line bg-surface text-ink-muted'
                            "
                        >
                            {{
                                canUploadHere ? "Upload permitted" : "Read only"
                            }}
                        </span>
                    </div>
                </div>

                <!-- Controls Toolbar -->
                <div class="space-y-2.5 p-3 sm:px-4">
                    <div
                        class="flex flex-col gap-2.5 lg:flex-row lg:items-center lg:justify-between"
                    >
                        <!-- Search -->
                        <form
                            @submit.prevent="applySearch"
                            class="flex w-full min-w-0 items-center gap-1.5 lg:max-w-sm"
                        >
                            <input
                                v-model="searchInput"
                                type="text"
                                placeholder="Search Drive…"
                                class="w-full min-w-0 rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none placeholder:text-ink-subtle/70 focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                            />
                            <button
                                v-if="search"
                                type="button"
                                @click="clearSearch"
                                class="shrink-0 rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                            >
                                Clear
                            </button>
                        </form>

                        <!-- View Toggle + Access + Create/Upload -->
                        <div
                            class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-end"
                        >
                            <div
                                class="flex items-center justify-between gap-2"
                            >
                                <div
                                    class="inline-flex shrink-0 rounded-md border border-line bg-canvas-inset p-0.5"
                                >
                                    <button
                                        type="button"
                                        @click="viewMode = 'grid'"
                                        class="rounded-md px-3 py-1 text-sm font-medium transition"
                                        :class="
                                            viewMode === 'grid'
                                                ? 'bg-surface font-semibold text-ink ring-1 ring-line'
                                                : 'text-ink-muted hover:text-ink'
                                        "
                                    >
                                        Grid
                                    </button>
                                    <button
                                        type="button"
                                        @click="viewMode = 'list'"
                                        class="rounded-md px-3 py-1 text-sm font-medium transition"
                                        :class="
                                            viewMode === 'list'
                                                ? 'bg-surface font-semibold text-ink ring-1 ring-line'
                                                : 'text-ink-muted hover:text-ink'
                                        "
                                    >
                                        List
                                    </button>
                                </div>

                                <button
                                    v-if="isAdmin && currentFolder && !search"
                                    type="button"
                                    @click="showPermissionsModal = true"
                                    class="shrink-0 rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink transition hover:bg-btn-hover"
                                >
                                    Access ({{ permissionList.length }})
                                </button>
                                <span
                                    v-else
                                    class="text-xs font-medium text-ink-subtle sm:hidden"
                                >
                                    {{ totalVisibleCount }}
                                    {{
                                        totalVisibleCount === 1
                                            ? "item"
                                            : "items"
                                    }}
                                </span>
                            </div>

                            <div
                                v-if="canCreateFolder || canUploadHere"
                                class="grid gap-2 sm:flex sm:items-center"
                                :class="
                                    canCreateFolder && canUploadHere
                                        ? 'grid-cols-2'
                                        : 'grid-cols-1'
                                "
                            >
                                <button
                                    v-if="canCreateFolder"
                                    type="button"
                                    @click="openCreateFolder"
                                    class="inline-flex items-center justify-center whitespace-nowrap rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink transition hover:bg-btn-hover"
                                >
                                    New folder
                                </button>
                                <button
                                    v-if="canUploadHere"
                                    type="button"
                                    @click="openUploadModal"
                                    class="inline-flex items-center justify-center whitespace-nowrap rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent transition hover:bg-accent-hover"
                                >
                                    Upload files
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Filter Chips + Sort / Uploader Bar -->
                    <div
                        v-if="folderList.length || fileList.length"
                        class="flex flex-col gap-2 border-t border-line/70 pt-2.5 md:flex-row md:items-center md:justify-between"
                    >
                        <div
                            class="flex items-center gap-1.5 overflow-x-auto pb-0.5"
                        >
                            <button
                                v-for="chip in filterChips"
                                :key="chip.id"
                                type="button"
                                @click="typeFilter = chip.id"
                                class="inline-flex shrink-0 items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-medium transition"
                                :class="
                                    typeFilter === chip.id
                                        ? 'border-accent-line bg-accent-soft text-accent-ink'
                                        : 'border-line bg-canvas text-ink-muted hover:bg-surface-muted hover:text-ink'
                                "
                            >
                                <span>{{ chip.label }}</span>
                                <span class="opacity-70">{{ chip.count }}</span>
                            </button>
                            <button
                                v-if="hasActiveFilter"
                                type="button"
                                @click="resetFilters"
                                class="shrink-0 rounded-full px-2 py-1 text-xs font-medium text-link hover:underline"
                            >
                                Reset
                            </button>
                        </div>

                        <div class="flex shrink-0 items-center gap-2">
                            <select
                                v-if="availableUploaders.length > 0"
                                v-model="uploaderFilter"
                                aria-label="Filter by uploader"
                                class="min-w-0 flex-1 rounded-md border border-line bg-canvas px-2.5 py-1 text-xs font-medium text-ink outline-none focus:border-link md:flex-none"
                            >
                                <option value="all" class="bg-surface text-ink">
                                    All uploaders
                                </option>
                                <option value="me" class="bg-surface text-ink">
                                    Uploaded by me
                                </option>
                                <option
                                    v-for="u in availableUploaders"
                                    :key="u.id"
                                    :value="String(u.id)"
                                    class="bg-surface text-ink"
                                >
                                    {{ u.name }}
                                </option>
                            </select>

                            <select
                                v-model="sortBy"
                                aria-label="Sort items"
                                class="min-w-0 flex-1 rounded-md border border-line bg-canvas px-2.5 py-1 text-xs font-medium text-ink outline-none focus:border-link md:flex-none"
                            >
                                <option
                                    value="newest"
                                    class="bg-surface text-ink"
                                >
                                    Newest first
                                </option>
                                <option
                                    value="oldest"
                                    class="bg-surface text-ink"
                                >
                                    Oldest first
                                </option>
                                <option
                                    value="name_asc"
                                    class="bg-surface text-ink"
                                >
                                    Name (A–Z)
                                </option>
                                <option
                                    value="name_desc"
                                    class="bg-surface text-ink"
                                >
                                    Name (Z–A)
                                </option>
                                <option
                                    value="size_desc"
                                    class="bg-surface text-ink"
                                >
                                    Largest first
                                </option>
                                <option
                                    value="size_asc"
                                    class="bg-surface text-ink"
                                >
                                    Smallest first
                                </option>
                            </select>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Directly Shared Subfolders Strip (Members Only) -->
            <section v-if="sharedList.length && !hasActiveFilter">
                <h2
                    class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-subtle"
                >
                    Shared With You
                </h2>
                <div
                    class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <Link
                        v-for="sf in sharedList"
                        :key="sf.id"
                        :href="`/drive?folder=${sf.id}`"
                        class="flex items-center gap-3 rounded-md border border-accent-line bg-accent-soft/50 px-3.5 py-2.5 transition hover:bg-accent-soft"
                    >
                        <svg
                            class="h-6 w-6 shrink-0 text-accent-ink"
                            fill="currentColor"
                            viewBox="0 0 24 24"
                        >
                            <path
                                d="M10 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8l-2-2Z"
                            />
                        </svg>
                        <div class="min-w-0">
                            <p class="truncate text-sm font-semibold text-ink">
                                {{ sf.name }}
                            </p>
                            <p class="text-xs font-medium text-accent-ink">
                                {{
                                    sf.can_upload
                                        ? "Can view & upload"
                                        : "View only"
                                }}
                            </p>
                        </div>
                    </Link>
                </div>
            </section>

            <!-- Folders Section -->
            <section v-if="filteredFolders.length">
                <template v-if="viewMode === 'grid'">
                    <h2
                        class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-subtle"
                    >
                        Folders ({{ filteredFolders.length }})
                    </h2>
                    <div
                        class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-4"
                    >
                        <div
                            v-for="folder in filteredFolders"
                            :key="folder.id"
                            class="group relative flex flex-col justify-between rounded-md border border-line bg-surface p-3 transition hover:border-link/60"
                        >
                            <div
                                class="flex items-start justify-between gap-1.5"
                            >
                                <Link
                                    :href="`/drive?folder=${folder.id}`"
                                    class="flex min-w-0 flex-1 flex-col gap-1.5"
                                >
                                    <svg
                                        class="h-7 w-7 shrink-0 text-amber-500"
                                        fill="currentColor"
                                        viewBox="0 0 24 24"
                                    >
                                        <path
                                            d="M10 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8l-2-2Z"
                                        />
                                    </svg>
                                    <div class="min-w-0">
                                        <p
                                            class="truncate text-sm font-semibold text-ink group-hover:text-link"
                                        >
                                            {{ folder.name }}
                                        </p>
                                        <p
                                            class="truncate text-xs text-ink-subtle"
                                        >
                                            {{ folder.files_count }} file(s)
                                            &middot;
                                            {{ folder.subfolders_count }} dir
                                        </p>
                                    </div>
                                </Link>
                                <ActionMenu
                                    v-if="folder.can_manage"
                                    :items="folderActions(folder)"
                                    :label="`Actions for ${folder.name}`"
                                    class="-mr-1 -mt-1 shrink-0"
                                />
                            </div>

                            <div
                                class="mt-2.5 flex items-center justify-between gap-1.5 border-t border-line pt-2"
                            >
                                <span
                                    class="rounded-full border px-2 py-0.5 text-[11px] font-medium leading-none"
                                    :class="
                                        visibilityBadgeClass(folder.visibility)
                                    "
                                >
                                    {{
                                        folder.visibility === "members"
                                            ? "Members"
                                            : "Restricted"
                                    }}
                                </span>
                                <span
                                    class="hidden truncate text-[11px] text-ink-subtle sm:inline"
                                    >{{ folder.updated_at }}</span
                                >
                            </div>
                        </div>
                    </div>
                </template>

                <!-- Folders List View -->
                <div
                    v-else
                    class="overflow-hidden rounded-md border border-line bg-surface"
                >
                    <div
                        class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2"
                    >
                        <h2 class="text-sm font-semibold text-ink">
                            Folders ({{ filteredFolders.length }})
                        </h2>
                    </div>

                    <ul class="divide-y divide-line md:hidden">
                        <li
                            v-for="folder in filteredFolders"
                            :key="folder.id"
                            class="px-3.5 py-3 hover:bg-surface-muted/40"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <Link
                                    :href="`/drive?folder=${folder.id}`"
                                    class="flex min-w-0 flex-1 items-center gap-2.5"
                                >
                                    <svg
                                        class="h-5 w-5 shrink-0 text-amber-500"
                                        fill="currentColor"
                                        viewBox="0 0 24 24"
                                    >
                                        <path
                                            d="M10 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8l-2-2Z"
                                        />
                                    </svg>
                                    <span
                                        class="truncate text-sm font-semibold text-ink hover:text-link hover:underline"
                                    >
                                        {{ folder.name }}
                                    </span>
                                </Link>
                                <ActionMenu
                                    v-if="folder.can_manage"
                                    :items="folderActions(folder)"
                                    :label="`Actions for ${folder.name}`"
                                    class="-mr-1 shrink-0"
                                />
                            </div>
                            <div
                                class="mt-2 flex flex-wrap items-center gap-x-2.5 gap-y-1.5 text-xs text-ink-subtle"
                            >
                                <span
                                    class="rounded-full border px-2 py-0.5 font-medium leading-none"
                                    :class="
                                        visibilityBadgeClass(folder.visibility)
                                    "
                                >
                                    {{
                                        folder.visibility === "members"
                                            ? "All Members"
                                            : "Restricted"
                                    }}
                                </span>
                                <span
                                    >{{ folder.files_count }} file(s),
                                    {{ folder.subfolders_count }}
                                    folder(s)</span
                                >
                                <span class="whitespace-nowrap">{{
                                    folder.updated_at
                                }}</span>
                            </div>
                        </li>
                    </ul>

                    <div class="hidden overflow-x-auto md:block">
                        <table
                            class="min-w-[600px] w-full divide-y divide-line text-left text-sm"
                        >
                            <thead
                                class="bg-canvas-inset/60 text-xs font-semibold uppercase tracking-wide text-ink-subtle"
                            >
                                <tr>
                                    <th class="px-4 py-2.5">Folder</th>
                                    <th class="px-4 py-2.5">Visibility</th>
                                    <th class="px-4 py-2.5">Contents</th>
                                    <th class="px-4 py-2.5">Updated</th>
                                    <th
                                        v-if="canManageAnyFolder"
                                        class="w-16 px-3 py-2.5 text-right"
                                    >
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                <tr
                                    v-for="folder in filteredFolders"
                                    :key="folder.id"
                                    class="hover:bg-surface-muted/40"
                                >
                                    <td class="px-4 py-2.5">
                                        <Link
                                            :href="`/drive?folder=${folder.id}`"
                                            class="flex items-center gap-2.5 font-semibold text-ink hover:text-link hover:underline"
                                        >
                                            <svg
                                                class="h-5 w-5 shrink-0 text-amber-500"
                                                fill="currentColor"
                                                viewBox="0 0 24 24"
                                            >
                                                <path
                                                    d="M10 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8l-2-2Z"
                                                />
                                            </svg>
                                            <span class="truncate">{{
                                                folder.name
                                            }}</span>
                                        </Link>
                                    </td>
                                    <td
                                        class="whitespace-nowrap px-4 py-2.5 text-xs"
                                    >
                                        <span
                                            class="rounded-full border px-2 py-0.5 font-medium leading-none"
                                            :class="
                                                visibilityBadgeClass(
                                                    folder.visibility,
                                                )
                                            "
                                        >
                                            {{
                                                folder.visibility === "members"
                                                    ? "All Members"
                                                    : "Restricted"
                                            }}
                                        </span>
                                    </td>
                                    <td
                                        class="whitespace-nowrap px-4 py-2.5 text-ink-muted"
                                    >
                                        {{ folder.files_count }} file(s),
                                        {{ folder.subfolders_count }} folder(s)
                                    </td>
                                    <td
                                        class="whitespace-nowrap px-4 py-2.5 text-xs text-ink-subtle"
                                    >
                                        {{ folder.updated_at }}
                                    </td>
                                    <td
                                        v-if="canManageAnyFolder"
                                        class="px-3 py-2.5 text-right"
                                    >
                                        <ActionMenu
                                            v-if="folder.can_manage"
                                            :items="folderActions(folder)"
                                            :label="`Actions for ${folder.name}`"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Files Section -->
            <section v-if="filteredFiles.length">
                <template v-if="viewMode === 'grid'">
                    <h2
                        class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-subtle"
                    >
                        Files ({{ filteredFiles.length
                        }}<template v-if="hasActiveFilter">
                            of {{ fileList.length }}</template
                        >)
                    </h2>
                    <div
                        class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5"
                    >
                        <article
                            v-for="file in filteredFiles"
                            :key="file.id"
                            class="group relative flex flex-col rounded-md border border-line bg-surface transition hover:border-link/60"
                        >
                            <!-- Floating Action Menu (outside overflow-hidden so dropdown never clips) -->
                            <div
                                class="absolute right-1.5 top-1.5 z-10 rounded-md border border-line/70 bg-surface/85 shadow-xs backdrop-blur-xs"
                            >
                                <ActionMenu
                                    :items="fileActions(file)"
                                    :label="`Actions for ${file.original_name}`"
                                />
                            </div>

                            <!-- Preview / Thumbnail Tile -->
                            <component
                                :is="file.can_preview ? 'button' : 'a'"
                                :type="file.can_preview ? 'button' : undefined"
                                :href="
                                    !file.can_preview
                                        ? file.download_url
                                        : undefined
                                "
                                @click="
                                    file.can_preview
                                        ? (previewFile = file)
                                        : null
                                "
                                class="relative block aspect-[4/3] w-full overflow-hidden rounded-t-md border-b border-line bg-canvas-inset text-left focus:outline-none focus:ring-2 focus:ring-inset focus:ring-link"
                            >
                                <!-- Real Raster Thumbnail -->
                                <template v-if="showThumb(file)">
                                    <img
                                        :src="file.thumbnail_url"
                                        :alt="file.original_name"
                                        loading="lazy"
                                        decoding="async"
                                        @error="markThumbFailed(file)"
                                        class="h-full w-full object-cover transition duration-200 group-hover:scale-[1.03]"
                                    />
                                    <!-- Play Overlay for Videos -->
                                    <span
                                        v-if="file.category === 'video'"
                                        class="pointer-events-none absolute inset-0 flex items-center justify-center bg-black/20"
                                    >
                                        <span
                                            class="flex h-9 w-9 items-center justify-center rounded-full bg-black/65 text-white ring-1 ring-white/40"
                                        >
                                            <svg
                                                class="ml-0.5 h-4 w-4"
                                                fill="currentColor"
                                                viewBox="0 0 24 24"
                                            >
                                                <path d="M8 5v14l11-7z" />
                                            </svg>
                                        </span>
                                    </span>
                                </template>

                                <!-- Escaped Miniature Text/Code Snippet -->
                                <div
                                    v-else-if="file.text_snippet"
                                    class="h-full w-full bg-canvas px-2.5 pb-2 pt-7"
                                >
                                    <pre
                                        class="h-full overflow-hidden whitespace-pre-wrap break-all font-mono text-[9px] leading-relaxed text-ink-muted"
                                        >{{ file.text_snippet }}</pre
                                    >
                                </div>

                                <!-- Category Icon Fallback Tile -->
                                <div
                                    v-else
                                    class="flex h-full w-full flex-col items-center justify-center gap-1.5"
                                    :class="tileTintClass(file)"
                                >
                                    <svg
                                        v-if="file.category === 'image'"
                                        class="h-9 w-9 opacity-85"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke="currentColor"
                                        stroke-width="1.6"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909M3.75 19.5h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Z"
                                        />
                                    </svg>
                                    <svg
                                        v-else-if="file.category === 'video'"
                                        class="h-9 w-9 opacity-85"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke="currentColor"
                                        stroke-width="1.6"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="m15.75 10.5 4.72-4.72a.75.75 0 0 1 1.28.53v11.38a.75.75 0 0 1-1.28.53l-4.72-4.72M4.5 18.75h9a2.25 2.25 0 0 0 2.25-2.25v-9a2.25 2.25 0 0 0-2.25-2.25h-9A2.25 2.25 0 0 0 2.25 7.5v9a2.25 2.25 0 0 0 2.25 2.25Z"
                                        />
                                    </svg>
                                    <svg
                                        v-else-if="file.category === 'audio'"
                                        class="h-9 w-9 opacity-85"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke="currentColor"
                                        stroke-width="1.6"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="m9 9 10.5-3m0 6.553v3.75a2.25 2.25 0 0 1-1.632 2.163l-1.32.377a1.803 1.803 0 1 1-.99-3.467l2.31-.66a2.25 2.25 0 0 0 1.632-2.163Zm0 0V2.25L9 5.25v10.303m0 0v3.75a2.25 2.25 0 0 1-1.632 2.163l-1.32.377a1.803 1.803 0 0 1-.99-3.467l2.31-.66A2.25 2.25 0 0 0 9 15.553Z"
                                        />
                                    </svg>
                                    <svg
                                        v-else-if="file.category === 'archive'"
                                        class="h-9 w-9 opacity-85"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke="currentColor"
                                        stroke-width="1.6"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="m20.25 7.5-.625 10.632a2.25 2.25 0 0 1-2.247 2.118H6.622a2.25 2.25 0 0 1-2.247-2.118L3.75 7.5m8.25 3v6.75m0 0-3-3m3 3 3-3M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125Z"
                                        />
                                    </svg>
                                    <svg
                                        v-else-if="file.category === 'code'"
                                        class="h-9 w-9 opacity-85"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke="currentColor"
                                        stroke-width="1.6"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="M17.25 6.75 22.5 12l-5.25 5.25m-10.5 0L1.5 12l5.25-5.25m7.5-3-4.5 16.5"
                                        />
                                    </svg>
                                    <svg
                                        v-else
                                        class="h-9 w-9 opacity-85"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke="currentColor"
                                        stroke-width="1.6"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z"
                                        />
                                    </svg>
                                    <span
                                        class="font-mono text-[11px] font-semibold uppercase tracking-wide opacity-90"
                                    >
                                        {{
                                            (file.extension ?? "FILE").slice(
                                                0,
                                                5,
                                            )
                                        }}
                                    </span>
                                </div>

                                <!-- Corner Format Pill -->
                                <span
                                    v-if="showThumb(file) || file.text_snippet"
                                    class="pointer-events-none absolute left-1.5 top-1.5 rounded px-1.5 py-0.5 font-mono text-[10px] font-semibold uppercase leading-none"
                                    :class="
                                        showThumb(file)
                                            ? 'bg-black/65 text-white backdrop-blur-xs'
                                            : ['border', extBadgeClass(file)]
                                    "
                                >
                                    {{ (file.extension ?? "FILE").slice(0, 5) }}
                                </span>
                            </component>

                            <!-- Card Footer -->
                            <div
                                class="flex flex-1 flex-col justify-between p-2.5"
                            >
                                <button
                                    v-if="file.can_preview"
                                    type="button"
                                    @click="previewFile = file"
                                    class="block w-full truncate text-left text-xs font-semibold text-ink hover:text-link hover:underline sm:text-sm"
                                    :title="file.original_name"
                                >
                                    {{ file.original_name }}
                                </button>
                                <a
                                    v-else
                                    :href="file.download_url"
                                    class="block truncate text-xs font-semibold text-ink hover:text-link hover:underline sm:text-sm"
                                    :title="file.original_name"
                                >
                                    {{ file.original_name }}
                                </a>

                                <div class="mt-1 space-y-0.5">
                                    <p
                                        class="truncate text-[11px] text-ink-subtle"
                                    >
                                        {{ file.size_human }} &middot;
                                        {{ file.uploaded_by }}
                                    </p>
                                    <p
                                        v-if="search"
                                        class="truncate text-[11px] font-medium text-accent-ink"
                                    >
                                        In: {{ file.folder_name }}
                                    </p>
                                </div>
                            </div>
                        </article>
                    </div>
                </template>

                <!-- Files List View -->
                <div
                    v-else
                    class="overflow-hidden rounded-md border border-line bg-surface"
                >
                    <div
                        class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2"
                    >
                        <h2 class="text-sm font-semibold text-ink">
                            Files ({{ filteredFiles.length
                            }}<template v-if="hasActiveFilter">
                                of {{ fileList.length }}</template
                            >)
                        </h2>
                    </div>

                    <ul class="divide-y divide-line md:hidden">
                        <li
                            v-for="file in filteredFiles"
                            :key="file.id"
                            class="px-3.5 py-3 hover:bg-surface-muted/40"
                        >
                            <div class="flex items-start gap-2.5">
                                <img
                                    v-if="showThumb(file)"
                                    :src="file.thumbnail_url"
                                    :alt="file.original_name"
                                    loading="lazy"
                                    @error="markThumbFailed(file)"
                                    class="h-10 w-10 shrink-0 rounded border border-line object-cover"
                                />
                                <span
                                    v-else
                                    class="flex h-10 w-10 shrink-0 items-center justify-center rounded border font-mono text-[10px] font-semibold uppercase"
                                    :class="extBadgeClass(file)"
                                >
                                    {{ (file.extension ?? "").slice(0, 4) }}
                                </span>
                                <div class="min-w-0 flex-1">
                                    <button
                                        v-if="file.can_preview"
                                        type="button"
                                        @click="previewFile = file"
                                        class="block max-w-full break-words text-left text-sm font-semibold leading-snug text-ink hover:text-link hover:underline"
                                    >
                                        {{ file.original_name }}
                                    </button>
                                    <a
                                        v-else
                                        :href="file.download_url"
                                        class="block break-words text-sm font-semibold leading-snug text-ink hover:text-link hover:underline"
                                    >
                                        {{ file.original_name }}
                                    </a>
                                    <p
                                        v-if="search"
                                        class="mt-0.5 text-xs font-medium text-accent-ink"
                                    >
                                        In: {{ file.folder_name }}
                                    </p>
                                    <div
                                        class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-subtle"
                                    >
                                        <span>{{ file.size_human }}</span>
                                        <span>&middot;</span>
                                        <span class="text-ink-muted">{{
                                            file.uploaded_by
                                        }}</span>
                                        <span>&middot;</span>
                                        <span class="whitespace-nowrap">{{
                                            file.created_at
                                        }}</span>
                                    </div>
                                </div>
                                <ActionMenu
                                    :items="fileActions(file)"
                                    :label="`Actions for ${file.original_name}`"
                                    class="-mr-1 shrink-0"
                                />
                            </div>
                        </li>
                    </ul>

                    <div class="hidden overflow-x-auto md:block">
                        <table
                            class="min-w-[640px] w-full divide-y divide-line text-left text-sm"
                        >
                            <thead
                                class="bg-canvas-inset/60 text-xs font-semibold uppercase tracking-wide text-ink-subtle"
                            >
                                <tr>
                                    <th class="px-4 py-2.5">File Name</th>
                                    <th class="px-4 py-2.5">Size</th>
                                    <th class="px-4 py-2.5">Uploaded By</th>
                                    <th class="px-4 py-2.5">Date</th>
                                    <th class="w-16 px-3 py-2.5 text-right">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-line">
                                <tr
                                    v-for="file in filteredFiles"
                                    :key="file.id"
                                    class="hover:bg-surface-muted/40"
                                >
                                    <td class="px-4 py-2">
                                        <div class="flex items-center gap-2.5">
                                            <img
                                                v-if="showThumb(file)"
                                                :src="file.thumbnail_url"
                                                :alt="file.original_name"
                                                loading="lazy"
                                                @error="markThumbFailed(file)"
                                                class="h-8 w-8 shrink-0 rounded border border-line object-cover"
                                            />
                                            <span
                                                v-else
                                                class="shrink-0 rounded border px-1.5 py-0.5 font-mono text-xs font-semibold uppercase"
                                                :class="extBadgeClass(file)"
                                            >
                                                {{
                                                    (
                                                        file.extension ?? ""
                                                    ).slice(0, 5)
                                                }}
                                            </span>
                                            <button
                                                v-if="file.can_preview"
                                                type="button"
                                                @click="previewFile = file"
                                                class="truncate font-semibold text-ink hover:text-link hover:underline"
                                            >
                                                {{ file.original_name }}
                                            </button>
                                            <a
                                                v-else
                                                :href="file.download_url"
                                                class="truncate font-semibold text-ink hover:text-link hover:underline"
                                            >
                                                {{ file.original_name }}
                                            </a>
                                        </div>
                                        <p
                                            v-if="search"
                                            class="mt-0.5 text-xs font-medium text-accent-ink"
                                        >
                                            In: {{ file.folder_name }}
                                        </p>
                                    </td>
                                    <td
                                        class="whitespace-nowrap px-4 py-2.5 text-ink-muted"
                                    >
                                        {{ file.size_human }}
                                    </td>
                                    <td
                                        class="whitespace-nowrap px-4 py-2.5 text-ink-muted"
                                    >
                                        {{ file.uploaded_by }}
                                    </td>
                                    <td
                                        class="whitespace-nowrap px-4 py-2.5 text-xs text-ink-subtle"
                                    >
                                        {{ file.created_at }}
                                    </td>
                                    <td class="px-3 py-2.5 text-right">
                                        <ActionMenu
                                            :items="fileActions(file)"
                                            :label="`Actions for ${file.original_name}`"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Empty State -->
            <section
                v-if="!filteredFolders.length && !filteredFiles.length"
                class="rounded-md border border-dashed border-line bg-surface px-4 py-8 text-center sm:py-10"
            >
                <svg
                    class="mx-auto mb-2.5 h-8 w-8 text-ink-subtle/70"
                    fill="none"
                    viewBox="0 0 24 24"
                    stroke="currentColor"
                    stroke-width="1.6"
                >
                    <path
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z"
                    />
                </svg>
                <p class="text-base font-semibold text-ink">
                    {{
                        hasActiveFilter
                            ? "No items match the current filters."
                            : search
                              ? "No matching files or folders found."
                              : "This folder is empty."
                    }}
                </p>
                <p class="mx-auto mt-1 max-w-sm text-sm text-ink-subtle">
                    <template v-if="hasActiveFilter"
                        >Clear your type or uploader filters to view everything
                        here.</template
                    >
                    <template v-else-if="search"
                        >Try another keyword or clear your search
                        filter.</template
                    >
                    <template v-else-if="canUploadHere"
                        >Drag and drop files here, or upload directly
                        below.</template
                    >
                    <template v-else
                        >Only Admins or permitted users can upload files
                        here.</template
                    >
                </p>
                <div class="mt-4 flex flex-wrap justify-center gap-2">
                    <button
                        v-if="hasActiveFilter"
                        type="button"
                        @click="resetFilters"
                        class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                    >
                        Reset filters
                    </button>
                    <button
                        v-else-if="search"
                        type="button"
                        @click="clearSearch"
                        class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                    >
                        Clear search
                    </button>
                    <template v-else>
                        <button
                            v-if="canCreateFolder"
                            type="button"
                            @click="openCreateFolder"
                            class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                        >
                            New folder
                        </button>
                        <button
                            v-if="canUploadHere"
                            type="button"
                            @click="openUploadModal"
                            class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover"
                        >
                            Upload files
                        </button>
                    </template>
                </div>
            </section>
        </div>

        <!-- Folder Create / Edit Modal -->
        <div
            v-if="showFolderModal"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="showFolderModal = false"
        >
            <div
                class="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-md border border-line bg-surface shadow-xl"
            >
                <div
                    class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5"
                >
                    <h3 class="text-base font-semibold text-ink">
                        {{
                            editingFolder ? "Edit Folder" : "Create New Folder"
                        }}
                    </h3>
                    <button
                        type="button"
                        @click="showFolderModal = false"
                        class="text-sm text-ink-subtle hover:text-ink"
                        aria-label="Close"
                    >
                        &#10005;
                    </button>
                </div>

                <form @submit.prevent="submitFolder" class="space-y-3 p-4">
                    <div>
                        <label class="block text-sm font-semibold text-ink"
                            >Folder Name</label
                        >
                        <input
                            v-model="folderForm.name"
                            type="text"
                            required
                            autofocus
                            placeholder="e.g. Family Photos"
                            class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                        />
                        <p
                            v-if="folderForm.errors.name"
                            class="mt-1 text-xs text-danger"
                        >
                            {{ folderForm.errors.name }}
                        </p>
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-ink"
                            >Default Visibility</label
                        >
                        <select
                            v-model="folderForm.visibility"
                            class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm"
                        >
                            <option
                                value="restricted"
                                class="bg-surface text-ink"
                            >
                                Restricted (Admins + permitted users only)
                            </option>
                            <option value="members" class="bg-surface text-ink">
                                All Members (view-only, Admins + permitted
                                upload)
                            </option>
                        </select>
                    </div>

                    <div
                        class="flex justify-end gap-2 border-t border-line pt-3"
                    >
                        <button
                            type="button"
                            @click="showFolderModal = false"
                            class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            :disabled="folderForm.processing"
                            class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
                        >
                            {{
                                editingFolder ? "Save Changes" : "Create Folder"
                            }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Upload Modal -->
        <div
            v-if="showUploadModal"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="!uploadForm.processing && (showUploadModal = false)"
        >
            <div
                class="max-h-[90dvh] w-full max-w-lg overflow-y-auto rounded-md border border-line bg-surface shadow-xl"
            >
                <div
                    class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5"
                >
                    <h3 class="truncate text-base font-semibold text-ink">
                        Upload to
                        {{ currentFolder ? currentFolder.name : "My Drive" }}
                    </h3>
                    <button
                        type="button"
                        :disabled="uploadForm.processing"
                        @click="showUploadModal = false"
                        class="text-sm text-ink-subtle hover:text-ink disabled:opacity-50"
                        aria-label="Close"
                    >
                        &#10005;
                    </button>
                </div>

                <form @submit.prevent="submitUpload" class="space-y-3 p-4">
                    <p class="text-xs text-ink-subtle">
                        Stored privately outside
                        <code class="font-mono">public/</code>. Active limit:
                        <strong>{{ maxUploadLabel }}</strong> per file (max 20
                        files per batch).
                        <span
                            v-if="maxUploadCappedByPhp"
                            class="text-amber-600 dark:text-amber-400"
                        >
                            Capped by PHP server configuration.
                        </span>
                    </p>

                    <input
                        ref="fileInputRef"
                        type="file"
                        multiple
                        @change="onFilesSelected"
                        class="block w-full rounded-md border border-line bg-canvas px-3 py-2 text-base text-ink file:mr-3 file:rounded-md file:border-0 file:bg-accent file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-on-accent hover:file:bg-accent-hover sm:text-sm"
                    />

                    <ul
                        v-if="uploadForm.files.length"
                        class="max-h-48 space-y-1.5 overflow-y-auto rounded-md border border-line bg-canvas-inset p-3 text-xs"
                    >
                        <li
                            v-for="(file, idx) in uploadForm.files"
                            :key="`${file.name}-${idx}`"
                            class="flex items-center justify-between gap-2"
                        >
                            <span
                                class="truncate font-medium"
                                :class="
                                    isFileOversized(file)
                                        ? 'text-danger'
                                        : 'text-ink'
                                "
                            >
                                {{ file.name }}
                            </span>
                            <div
                                class="flex shrink-0 items-center gap-2 text-ink-subtle"
                            >
                                <span
                                    v-if="isFileOversized(file)"
                                    class="rounded border border-danger-line bg-danger-soft px-1.5 py-0.5 text-[10px] font-semibold text-danger"
                                >
                                    Too large
                                </span>
                                <span class="whitespace-nowrap">{{
                                    formatBytes(file.size)
                                }}</span>
                                <button
                                    type="button"
                                    @click="removeQueuedFile(idx)"
                                    class="text-danger hover:opacity-80"
                                    aria-label="Remove file"
                                >
                                    &#10005;
                                </button>
                            </div>
                        </li>
                    </ul>

                    <div
                        v-if="oversizedCount > 0"
                        class="rounded-md border border-danger-line bg-danger-soft px-3 py-2 text-xs text-danger"
                    >
                        {{ oversizedCount }} file(s) exceed the
                        {{ maxUploadLabel }} limit. Remove them to continue.
                    </div>
                    <div
                        v-else-if="batchExceedsPostLimit"
                        class="rounded-md border border-danger-line bg-danger-soft px-3 py-2 text-xs text-danger"
                    >
                        Total batch size ({{ formatBytes(totalQueuedBytes) }})
                        exceeds PHP post_max_size ({{
                            formatBytes(phpPostMaxBytes)
                        }}). Upload fewer files at once.
                    </div>
                    <div
                        v-else-if="uploadForm.files.length > 20"
                        class="rounded-md border border-danger-line bg-danger-soft px-3 py-2 text-xs text-danger"
                    >
                        Maximum 20 files per batch. Remove
                        {{ uploadForm.files.length - 20 }} file(s) to continue.
                    </div>

                    <div v-if="uploadForm.progress" class="space-y-1">
                        <div
                            class="h-2 w-full overflow-hidden rounded-full bg-line"
                        >
                            <div
                                class="h-full bg-accent transition-all"
                                :style="{
                                    width: `${uploadForm.progress.percentage}%`,
                                }"
                            />
                        </div>
                        <p
                            class="text-right text-xs font-medium text-ink-muted"
                        >
                            Uploading {{ uploadForm.progress.percentage }}%
                        </p>
                    </div>

                    <div
                        v-if="uploadErrors.length"
                        class="rounded-md border border-danger-line bg-danger-soft px-3 py-2 text-xs text-danger"
                    >
                        <p v-for="(err, idx) in uploadErrors" :key="idx">
                            {{ err }}
                        </p>
                    </div>

                    <div
                        class="flex justify-end gap-2 border-t border-line pt-3"
                    >
                        <button
                            type="button"
                            :disabled="uploadForm.processing"
                            @click="showUploadModal = false"
                            class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover disabled:opacity-60"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            :disabled="!canSubmitUpload"
                            class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
                        >
                            {{
                                uploadForm.processing
                                    ? "Uploading…"
                                    : `Upload ${uploadForm.files.length || ""} File(s)`
                            }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Permissions Modal -->
        <div
            v-if="showPermissionsModal && currentFolder"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="showPermissionsModal = false"
        >
            <div
                class="max-h-[90dvh] w-full max-w-xl overflow-y-auto rounded-md border border-line bg-surface shadow-xl"
            >
                <div
                    class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5"
                >
                    <h3 class="truncate text-base font-semibold text-ink">
                        Folder Access — {{ currentFolder.name }}
                    </h3>
                    <button
                        type="button"
                        @click="showPermissionsModal = false"
                        class="text-sm text-ink-subtle hover:text-ink"
                        aria-label="Close"
                    >
                        &#10005;
                    </button>
                </div>

                <div class="space-y-3 p-4">
                    <p class="text-xs text-ink-subtle">
                        Admins and Super Admins always have full access. Grant
                        view/upload access to Members below.
                    </p>

                    <form
                        @submit.prevent="submitPermission"
                        class="rounded-md border border-line bg-canvas-inset p-3"
                    >
                        <div
                            class="grid grid-cols-1 gap-3 sm:grid-cols-12 sm:items-end"
                        >
                            <div class="sm:col-span-6">
                                <label
                                    class="block text-sm font-semibold text-ink"
                                    >Select Member</label
                                >
                                <select
                                    v-model="permissionForm.user_id"
                                    required
                                    class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm"
                                >
                                    <option
                                        value=""
                                        disabled
                                        class="bg-surface text-ink"
                                    >
                                        Choose member…
                                    </option>
                                    <option
                                        v-for="member in assignableUsers"
                                        :key="member.id"
                                        :value="member.id"
                                        class="bg-surface text-ink"
                                    >
                                        {{ member.name }} (@{{
                                            member.username
                                        }})
                                    </option>
                                </select>
                            </div>

                            <div
                                class="flex items-center gap-4 pb-1 sm:col-span-4"
                            >
                                <label
                                    class="flex items-center gap-1.5 text-sm font-medium text-ink-muted"
                                >
                                    <input
                                        v-model="permissionForm.can_view"
                                        :disabled="permissionForm.can_upload"
                                        type="checkbox"
                                        class="rounded border-line text-accent focus:ring-accent"
                                    />
                                    View
                                </label>
                                <label
                                    class="flex items-center gap-1.5 text-sm font-medium text-ink-muted"
                                >
                                    <input
                                        v-model="permissionForm.can_upload"
                                        @change="onToggleUploadPerm"
                                        type="checkbox"
                                        class="rounded border-line text-accent focus:ring-accent"
                                    />
                                    Upload
                                </label>
                            </div>

                            <div class="sm:col-span-2">
                                <button
                                    type="submit"
                                    :disabled="permissionForm.processing"
                                    class="w-full rounded-md bg-accent px-3 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
                                >
                                    Save
                                </button>
                            </div>
                        </div>
                    </form>

                    <div class="overflow-hidden rounded-md border border-line">
                        <div
                            v-if="!permissionList.length"
                            class="px-4 py-6 text-center text-sm text-ink-subtle"
                        >
                            No custom overrides yet. Folder follows its default
                            visibility ({{ currentFolder.visibility }}).
                        </div>

                        <template v-else>
                            <ul class="divide-y divide-line md:hidden">
                                <li
                                    v-for="perm in permissionList"
                                    :key="perm.id"
                                    class="flex items-start justify-between gap-2 px-3.5 py-2.5"
                                >
                                    <div class="min-w-0">
                                        <p
                                            class="truncate text-sm font-semibold text-ink"
                                        >
                                            {{ perm.user_name }}
                                        </p>
                                        <p
                                            class="truncate font-mono text-xs text-ink-subtle"
                                        >
                                            @{{ perm.user_username }}
                                        </p>
                                        <span
                                            class="mt-1.5 inline-flex rounded-full border px-2 py-0.5 text-xs font-medium leading-none"
                                            :class="
                                                !perm.can_view
                                                    ? 'border-danger-line bg-danger-soft text-danger'
                                                    : perm.can_upload
                                                      ? 'border-accent-line bg-accent-soft text-accent-ink'
                                                      : 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800/60 dark:bg-sky-950/50 dark:text-sky-300'
                                            "
                                        >
                                            {{
                                                !perm.can_view
                                                    ? "Blocked"
                                                    : perm.can_upload
                                                      ? "View & Upload"
                                                      : "View Only"
                                            }}
                                        </span>
                                    </div>
                                    <ActionMenu
                                        :items="permissionActions(perm)"
                                        :label="`Actions for ${perm.user_name}`"
                                        class="-mr-1 shrink-0"
                                    />
                                </li>
                            </ul>

                            <div class="hidden overflow-x-auto md:block">
                                <table
                                    class="min-w-[440px] w-full divide-y divide-line text-left text-sm"
                                >
                                    <thead
                                        class="bg-canvas-inset/60 text-xs font-semibold uppercase tracking-wide text-ink-subtle"
                                    >
                                        <tr>
                                            <th class="px-4 py-2">Member</th>
                                            <th class="px-4 py-2">Access</th>
                                            <th
                                                class="w-16 px-3 py-2 text-right"
                                            >
                                                Actions
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-line">
                                        <tr
                                            v-for="perm in permissionList"
                                            :key="perm.id"
                                            class="hover:bg-surface-muted/40"
                                        >
                                            <td class="px-4 py-2.5">
                                                <p
                                                    class="font-semibold text-ink"
                                                >
                                                    {{ perm.user_name }}
                                                </p>
                                                <p
                                                    class="font-mono text-xs text-ink-subtle"
                                                >
                                                    @{{ perm.user_username }}
                                                </p>
                                            </td>
                                            <td
                                                class="whitespace-nowrap px-4 py-2.5"
                                            >
                                                <span
                                                    class="inline-flex rounded-full border px-2 py-0.5 text-xs font-medium leading-none"
                                                    :class="
                                                        !perm.can_view
                                                            ? 'border-danger-line bg-danger-soft text-danger'
                                                            : perm.can_upload
                                                              ? 'border-accent-line bg-accent-soft text-accent-ink'
                                                              : 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800/60 dark:bg-sky-950/50 dark:text-sky-300'
                                                    "
                                                >
                                                    {{
                                                        !perm.can_view
                                                            ? "Blocked"
                                                            : perm.can_upload
                                                              ? "View & Upload"
                                                              : "View Only"
                                                    }}
                                                </span>
                                            </td>
                                            <td class="px-3 py-2.5 text-right">
                                                <ActionMenu
                                                    :items="
                                                        permissionActions(perm)
                                                    "
                                                    :label="`Actions for ${perm.user_name}`"
                                                />
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </div>

        <!-- Rename File Modal -->
        <div
            v-if="renamingFile"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="renamingFile = null"
        >
            <div
                class="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-md border border-line bg-surface shadow-xl"
            >
                <div
                    class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5"
                >
                    <h3 class="text-base font-semibold text-ink">
                        Rename File
                    </h3>
                    <button
                        type="button"
                        @click="renamingFile = null"
                        class="text-sm text-ink-subtle hover:text-ink"
                        aria-label="Close"
                    >
                        &#10005;
                    </button>
                </div>
                <form @submit.prevent="submitRenameFile" class="space-y-3 p-4">
                    <div>
                        <label class="block text-sm font-semibold text-ink"
                            >File name</label
                        >
                        <input
                            v-model="renameFileForm.original_name"
                            type="text"
                            required
                            class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm"
                        />
                        <p
                            v-if="renameFileForm.errors.original_name"
                            class="mt-1 text-xs text-danger"
                        >
                            {{ renameFileForm.errors.original_name }}
                        </p>
                    </div>
                    <div
                        class="flex justify-end gap-2 border-t border-line pt-3"
                    >
                        <button
                            type="button"
                            @click="renamingFile = null"
                            class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            :disabled="renameFileForm.processing"
                            class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
                        >
                            Save
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Preview Modal -->
        <div
            v-if="previewFile"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/75 p-3 backdrop-blur-xs"
            @click.self="previewFile = null"
        >
            <div
                class="flex max-h-[90dvh] w-full max-w-4xl flex-col overflow-hidden rounded-md border border-line bg-surface shadow-2xl"
            >
                <div
                    class="flex items-center justify-between gap-2 border-b border-line bg-canvas-inset px-3 py-2.5 sm:px-4"
                >
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold text-ink">
                            {{ previewFile.original_name }}
                        </p>
                        <p class="truncate text-xs text-ink-subtle">
                            {{ previewFile.size_human }} &middot;
                            {{ previewFile.mime_type }}
                            <template
                                v-if="
                                    previewableFiles.length > 1 &&
                                    previewIndex >= 0
                                "
                            >
                                &middot; {{ previewIndex + 1 }} /
                                {{ previewableFiles.length }}
                            </template>
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-1.5">
                        <template v-if="previewableFiles.length > 1">
                            <button
                                type="button"
                                @click="stepPreview(-1)"
                                class="rounded-md border border-line bg-btn-bg px-2.5 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                                aria-label="Previous file"
                            >
                                &#8249;
                            </button>
                            <button
                                type="button"
                                @click="stepPreview(1)"
                                class="rounded-md border border-line bg-btn-bg px-2.5 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                                aria-label="Next file"
                            >
                                &#8250;
                            </button>
                        </template>
                        <a
                            :href="previewFile.download_url"
                            download
                            class="rounded-md bg-accent px-3 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover"
                        >
                            Download
                        </a>
                        <button
                            type="button"
                            @click="previewFile = null"
                            class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                        >
                            Close
                        </button>
                    </div>
                </div>

                <div
                    class="flex flex-1 items-center justify-center overflow-auto bg-canvas p-4"
                >
                    <img
                        v-if="previewFile.preview_kind === 'image'"
                        :src="previewFile.preview_url"
                        :alt="previewFile.original_name"
                        class="max-h-[75dvh] rounded-md object-contain"
                    />
                    <iframe
                        v-else-if="
                            previewFile.preview_kind === 'pdf' ||
                            previewFile.preview_kind === 'text'
                        "
                        :src="previewFile.preview_url"
                        class="h-[75dvh] w-full rounded-md border border-line bg-surface"
                    />
                    <video
                        v-else-if="previewFile.preview_kind === 'video'"
                        :src="previewFile.preview_url"
                        controls
                        class="max-h-[75dvh] w-full rounded-md bg-black"
                    />
                    <audio
                        v-else-if="previewFile.preview_kind === 'audio'"
                        :src="previewFile.preview_url"
                        controls
                        class="w-full max-w-md"
                    />
                </div>
            </div>
        </div>
    </AppLayout>
</template>
