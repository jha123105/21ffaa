<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import ActionMenu from '@/Components/ActionMenu.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { getEcho, readCsrfHeaders } from '@/echo';
import { useConfirm } from '@/composables/useConfirm';

const { confirm } = useConfirm();

const props = defineProps({
    globalRoom: Object,
    conversations: Array,
    activeConversationKey: { type: String, default: 'global' },
    autoOpenThread: Boolean,
    directoryUsers: Array,
    initialMessages: Array,
    hasMoreMessages: Boolean,
    canModerate: Boolean,
    maxUploadBytes: { type: Number, default: 2 * 1024 * 1024 },
    maxUploadLabel: { type: String, default: '2 MB' },
    maxRequestBytes: { type: Number, default: 0 },
    maxRequestLabel: { type: String, default: '' },
    maxAttachmentsPerMessage: { type: Number, default: 5 },
    reverbConfigured: Boolean,
    currentUser: Object,
});

const page = usePage();
const chatTopic = computed(() => page.props.hub?.chatTopic ?? '');

const globalMeta = ref({
    ...(props.globalRoom ?? {
        key: 'global',
        id: null,
        type: 'global',
        display_name: 'Global Chat',
        last_message: null,
        last_message_at_iso: null,
    }),
});
const globalUnreadCount = ref(0);

const conversationList = ref([...(props.conversations ?? [])]);
const activeKey = ref(props.activeConversationKey || 'global');
const mobilePane = ref(props.autoOpenThread ? 'thread' : 'list');
const showInfoPanel = ref(false);

const sidebarSearch = ref('');
const sidebarFilter = ref('all');

const messages = ref([...(props.initialMessages ?? [])]);
const hasMore = ref(Boolean(props.hasMoreMessages));
const loadingThread = ref(false);
const loadingOlder = ref(false);

const onlineUsers = ref([]);
const connectionState = ref(props.reverbConfigured ? 'connecting' : 'unconfigured');
const broadcastWarning = ref('');
const actionError = ref('');

const draft = ref('');
const draftsByKey = ref({});
const pendingByKey = ref({});
const uploadProgress = ref(null);
const uploadPhase = ref('idle'); // 'idle' | 'uploading' | 'processing'
const isDraggingFile = ref(false);
const sending = ref(false);
const replyingTo = ref(null);

const previewAttachment = ref(null);
const previewMeta = ref(null);
const previewLoading = ref(false);
const previewError = ref('');
const previewZoom = ref(100);
const previewWrapText = ref(true);
const failedThumbIds = ref({});

let activeUploadXhr = null;
let previewAbortController = null;

const editingMessageId = ref(null);
const editBody = ref('');
const savingEdit = ref(false);

const typingByRoom = ref({});
let typingCleanupTimer = null;
let lastWhisperAt = 0;
let pendingIdCounter = 0;

// New Message / Group Modal
const showNewModal = ref(false);
const newModalTab = ref('direct');
const userSearch = ref('');
const groupName = ref('');
const selectedMemberIds = ref([]);
const creatingConversation = ref(false);

// Group management inside info panel
const renameGroupInput = ref('');
const savingGroupName = ref(false);
const addMemberUserId = ref('');
const addingMember = ref(false);

const scrollEl = ref(null);
const composerEl = ref(null);
const fileInputEl = ref(null);

let echo = null;
let globalChannel = null;
let userInboxChannel = null;
let activeConvChannel = null;
let activeConvChannelId = null;
let onConnectionChange = null;
let hasConnectedOnce = false;

const isDesktopViewport = () =>
    typeof window !== 'undefined' && window.matchMedia('(min-width: 768px)').matches;

const isTabVisible = () =>
    typeof document === 'undefined' || document.visibilityState === 'visible';

const isActivelyViewing = (key) =>
    activeKey.value === String(key) &&
    isTabVisible() &&
    (isDesktopViewport() || mobilePane.value === 'thread');

const pendingFiles = computed(() => pendingByKey.value[activeKey.value] ?? []);

const canSendComposer = computed(() =>
    !sending.value && (draft.value.trim().length > 0 || pendingFiles.value.length > 0)
);

const statusPill = computed(() => {
    if (connectionState.value === 'connected') {
        return { label: 'Live', cls: 'bg-accent-soft text-accent-ink border-accent-line', dot: 'bg-emerald-500' };
    }
    if (connectionState.value === 'connecting') {
        return { label: 'Connecting…', cls: 'bg-amber-50 text-amber-800 border-amber-200 dark:bg-amber-950/60 dark:text-amber-300 dark:border-amber-800/60', dot: 'bg-amber-400 animate-pulse' };
    }
    if (connectionState.value === 'unconfigured') {
        return { label: 'No key', cls: 'bg-surface-muted text-ink-muted border-line', dot: 'bg-ink-subtle' };
    }
    return { label: 'Offline', cls: 'bg-danger-soft text-danger border-danger-line', dot: 'bg-danger' };
});

const onlineUserIds = computed(() => new Set(onlineUsers.value.map((u) => Number(u.id))));

const sortedOnlineUsers = computed(() =>
    [...onlineUsers.value].sort((a, b) => {
        if (a.id === props.currentUser.id) return -1;
        if (b.id === props.currentUser.id) return 1;
        return String(a.name ?? '').localeCompare(String(b.name ?? ''));
    })
);

const activeConversation = computed(() => {
    if (activeKey.value === 'global') return null;
    return conversationList.value.find((c) => c.key === activeKey.value) ?? null;
});

const isGlobalActive = computed(() => activeKey.value === 'global' || !activeConversation.value);

const totalUnreadCount = computed(() =>
    globalUnreadCount.value +
    conversationList.value.reduce((sum, conv) => sum + Number(conv.unread_count || 0), 0)
);

const otherUnreadCount = computed(() => {
    const activeConvUnread = activeConversation.value
        ? Number(activeConversation.value.unread_count || 0)
        : globalUnreadCount.value;
    return Math.max(0, totalUnreadCount.value - activeConvUnread);
});

const sortedConversations = computed(() =>
    [...conversationList.value].sort((a, b) => {
        const at = a.last_message_at_iso ? new Date(a.last_message_at_iso).getTime() : 0;
        const bt = b.last_message_at_iso ? new Date(b.last_message_at_iso).getTime() : 0;
        if (bt !== at) return bt - at;
        return Number(b.id) - Number(a.id);
    })
);

const filteredConversations = computed(() => {
    const q = sidebarSearch.value.trim().toLowerCase();
    return sortedConversations.value.filter((conv) => {
        if (sidebarFilter.value === 'unread' && Number(conv.unread_count || 0) <= 0) {
            return false;
        }
        if (!q) return true;
        return (
            String(conv.display_name ?? '').toLowerCase().includes(q) ||
            String(conv.subtitle ?? '').toLowerCase().includes(q) ||
            String(conv.last_message?.body_excerpt ?? '').toLowerCase().includes(q)
        );
    });
});

const showGlobalInSidebar = computed(() => {
    if (sidebarFilter.value === 'unread' && globalUnreadCount.value <= 0) return false;
    const q = sidebarSearch.value.trim().toLowerCase();
    if (!q) return true;
    return (
        'global chat'.includes(q) ||
        String(globalMeta.value.last_message?.body_excerpt ?? '').toLowerCase().includes(q)
    );
});

const sidebarQuickPeople = computed(() => {
    const q = sidebarSearch.value.trim().toLowerCase();
    if (!q) return [];
    const existingDmUserIds = new Set(
        conversationList.value
            .filter((c) => c.type === 'direct' && c.other_user_id)
            .map((c) => Number(c.other_user_id))
    );
    return (props.directoryUsers ?? [])
        .filter((u) => !existingDmUserIds.has(Number(u.id)))
        .filter(
            (u) =>
                String(u.name ?? '').toLowerCase().includes(q) ||
                String(u.username ?? '').toLowerCase().includes(q)
        )
        .slice(0, 5);
});

const filteredDirectoryUsers = computed(() => {
    const q = userSearch.value.trim().toLowerCase();
    if (!q) return props.directoryUsers ?? [];
    return (props.directoryUsers ?? []).filter(
        (u) =>
            String(u.name ?? '').toLowerCase().includes(q) ||
            String(u.username ?? '').toLowerCase().includes(q)
    );
});

const addableGroupUsers = computed(() => {
    if (!activeConversation.value) return [];
    const currentIds = new Set((activeConversation.value.participants ?? []).map((p) => Number(p.id)));
    return (props.directoryUsers ?? []).filter((u) => !currentIds.has(Number(u.id)));
});

const typingText = computed(() => {
    const roomMap = typingByRoom.value[activeKey.value] ?? {};
    const names = Object.values(roomMap).map((entry) => entry.name);
    if (!names.length) return '';
    if (names.length === 1) return `${names[0]} is typing…`;
    if (names.length === 2) return `${names[0]} and ${names[1]} are typing…`;
    return `${names.slice(0, 2).join(', ')} +${names.length - 2} typing…`;
});

const lastMyMessageId = computed(() => {
    for (let i = messages.value.length - 1; i >= 0; i--) {
        if (Number(messages.value[i].user_id) === Number(props.currentUser.id)) {
            return messages.value[i].id;
        }
    }
    return null;
});

const seenLabel = computed(() => {
    if (isGlobalActive.value || !activeConversation.value || !lastMyMessageId.value) return '';
    const seenBy = (activeConversation.value.participants ?? []).filter(
        (p) =>
            Number(p.id) !== Number(props.currentUser.id) &&
            Number(p.last_read_message_id ?? 0) >= Number(lastMyMessageId.value)
    );
    if (!seenBy.length) return '';
    if (activeConversation.value.type === 'direct') return 'Seen';
    if (seenBy.length === 1) return `Seen by ${seenBy[0].name}`;
    return `Seen by ${seenBy.length}`;
});

const activeGroupOnlineCount = computed(() => {
    if (!activeConversation.value || activeConversation.value.type !== 'group') return 0;
    return (activeConversation.value.participants ?? []).filter((p) =>
        onlineUserIds.value.has(Number(p.id))
    ).length;
});

const formatBytes = (bytes) => {
    if (!bytes || bytes < 1024) return `${bytes || 0} B`;
    const kb = bytes / 1024;
    if (kb < 1024) return `${kb.toFixed(1)} KB`;
    return `${(kb / 1024).toFixed(1)} MB`;
};

const formatTime = (iso) => {
    if (!iso) return '';
    return new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
};

const formatListTime = (iso) => {
    if (!iso) return '';
    const dt = new Date(iso);
    const now = new Date();
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const target = new Date(dt.getFullYear(), dt.getMonth(), dt.getDate());
    const diffDays = Math.round((today - target) / 86400000);
    if (diffDays === 0) return dt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    if (diffDays === 1) return 'Yesterday';
    if (diffDays < 7) return dt.toLocaleDateString([], { weekday: 'short' });
    return dt.toLocaleDateString([], { month: 'short', day: 'numeric' });
};

const formatDateDivider = (date) => {
    const now = new Date();
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    const target = new Date(date.getFullYear(), date.getMonth(), date.getDate());
    const diffDays = Math.round((today - target) / 86400000);
    if (diffDays === 0) return 'Today';
    if (diffDays === 1) return 'Yesterday';
    return date.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' });
};

const attachmentBadgeClass = (att) => {
    const kind = att.preview_kind;
    if (kind === 'image') return 'border-accent-line bg-accent-soft text-accent-ink';
    if (kind === 'pdf') return 'border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300';
    if (kind === 'office') return 'border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-800/60 dark:bg-blue-950/50 dark:text-blue-300';
    if (kind === 'video') return 'border-indigo-200 bg-indigo-50 text-indigo-700 dark:border-indigo-800/60 dark:bg-indigo-950/50 dark:text-indigo-300';
    if (kind === 'audio') return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300';
    if (kind === 'text') return 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800/60 dark:bg-sky-950/50 dark:text-sky-300';
    return 'border-line bg-canvas-inset text-ink-muted';
};

const markThumbFailed = (id) => {
    if (!id || failedThumbIds.value[id]) return;
    failedThumbIds.value = { ...failedThumbIds.value, [id]: true };
};

const imageThumbSrc = (att) => {
    if (att.thumbnail_url && !failedThumbIds.value[att.id]) return att.thumbnail_url;
    return att.preview_url;
};

const canShowDocThumb = (att) =>
    ['pdf', 'office', 'text'].includes(att.preview_kind) &&
    Boolean(att.thumbnail_url) &&
    !failedThumbIds.value[att.id];

const canOpenModalPreview = (att) =>
    ['pdf', 'office', 'text'].includes(att.preview_kind) && Boolean(att.preview_url);

const pendingTotalBytes = computed(() =>
    pendingFiles.value.reduce((sum, item) => sum + (Number(item.size) || 0), 0)
);

const pendingExceedsRequestLimit = computed(() =>
    props.maxRequestBytes > 0 && pendingTotalBytes.value > props.maxRequestBytes
);

const adjustPreviewZoom = (delta) => {
    previewZoom.value = Math.max(60, Math.min(200, previewZoom.value + delta));
};

const resetPreviewZoom = () => {
    previewZoom.value = 100;
};

const cancelActiveUpload = () => {
    if (activeUploadXhr) {
        activeUploadXhr.__cancelledByUser = true;
        activeUploadXhr.abort();
    }
};

watch(previewAttachment, async (att) => {
    if (previewAbortController) {
        previewAbortController.abort();
        previewAbortController = null;
    }

    previewMeta.value = null;
    previewError.value = '';
    previewZoom.value = 100;

    if (!att) {
        previewLoading.value = false;
        return;
    }

    if (!['pdf', 'office', 'text'].includes(att.preview_kind)) {
        previewLoading.value = false;
        return;
    }

    previewLoading.value = true;
    const controller = new AbortController();
    previewAbortController = controller;

    const metaUrl = att.preview_meta_url || `/chat/attachments/${att.id}/preview-meta`;

    try {
        const res = await fetch(metaUrl, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        });
        const data = await res.json().catch(() => ({}));
        if (controller.signal.aborted) return;

        if (!res.ok) {
            throw new Error(data.message || `Preview unavailable (HTTP ${res.status}).`);
        }

        previewMeta.value = data;
    } catch (error) {
        if (error?.name === 'AbortError') return;
        if (att.preview_kind === 'pdf' && att.preview_url) {
            previewMeta.value = { mode: 'iframe', raw_pdf_url: att.preview_url };
        } else {
            previewError.value = error?.message || 'Could not load document preview.';
        }
    } finally {
        if (previewAbortController === controller) {
            previewAbortController = null;
            previewLoading.value = false;
        }
    }
});

const imageAttachments = (msg) =>
    (msg.attachments ?? []).filter((a) => a.preview_kind === 'image' && a.preview_url);

const nonImageAttachments = (msg) =>
    (msg.attachments ?? []).filter((a) => !(a.preview_kind === 'image' && a.preview_url));

const summarizeMessageAttachments = (attachments = []) => {
    if (!attachments.length) return '';
    const allImages = attachments.every((a) => a.preview_kind === 'image');
    if (allImages) return attachments.length === 1 ? 'Sent a photo' : `Sent ${attachments.length} photos`;
    if (attachments.length === 1) return `Sent ${attachments[0].original_name}`;
    return `Sent ${attachments.length} files`;
};

const makeExcerpt = (msg) => {
    const compact = String(msg?.body ?? '').replace(/\s+/g, ' ').trim();
    if (compact) return compact.length > 80 ? `${compact.slice(0, 77)}…` : compact;
    return summarizeMessageAttachments(msg?.attachments ?? []) || 'Attachment';
};

const replyPreviewText = (msg) => {
    const compact = String(msg?.body ?? '').replace(/\s+/g, ' ').trim();
    return compact || summarizeMessageAttachments(msg?.attachments ?? []) || 'Attachment';
};

const previewLine = (summary) => {
    if (!summary) return 'No messages yet';
    const prefix = Number(summary.user_id) === Number(props.currentUser.id)
        ? 'You: '
        : (summary.author_name ? `${summary.author_name}: ` : '');
    return `${prefix}${summary.body_excerpt}`;
};

const groupedRows = computed(() => {
    const rows = [];
    let lastDateKey = '';
    let prev = null;

    for (const msg of messages.value) {
        const dt = msg.created_at_iso ? new Date(msg.created_at_iso) : null;
        const dateKey = dt ? dt.toDateString() : 'unknown';

        if (dateKey !== lastDateKey && dt) {
            rows.push({ type: 'divider', key: `date-${dateKey}`, label: formatDateDivider(dt) });
            lastDateKey = dateKey;
            prev = null;
        }

        const prevTime = prev?.created_at_iso ? new Date(prev.created_at_iso).getTime() : 0;
        const curTime = dt ? dt.getTime() : 0;
        const sameAuthor =
            prev &&
            prev.user_id !== null &&
            prev.user_id === msg.user_id &&
            !msg.reply_to &&
            curTime - prevTime < 5 * 60 * 1000;

        rows.push({
            type: 'message',
            key: `msg-${msg.id}`,
            message: msg,
            grouped: Boolean(sameAuthor),
            isMine: Number(msg.user_id) === Number(props.currentUser.id),
        });

        prev = msg;
    }

    return rows;
});

const isNearBottom = () => {
    const el = scrollEl.value;
    if (!el) return true;
    return el.scrollHeight - el.scrollTop - el.clientHeight < 160;
};

const scrollToBottom = async () => {
    await nextTick();
    if (scrollEl.value) scrollEl.value.scrollTop = scrollEl.value.scrollHeight;
};

const syncUrl = (key) => {
    try {
        const url = new URL(window.location.href);
        url.searchParams.set('c', key);
        window.history.replaceState({}, '', url.toString());
    } catch {
        // Ignore history restrictions
    }
};

const upsertMessage = (incoming) => {
    if (!incoming || !incoming.id) return;
    const idx = messages.value.findIndex((m) => m.id === incoming.id);
    if (idx !== -1) {
        messages.value[idx] = incoming;
        return;
    }
    messages.value.push(incoming);
    messages.value.sort((a, b) => a.id - b.id);
};

const removeMessageById = (id) => {
    messages.value = messages.value
        .filter((m) => m.id !== id)
        .map((m) => (m.reply_to_id === id ? { ...m, reply_to_id: null, reply_to: null } : m));
    if (replyingTo.value?.id === id) replyingTo.value = null;
    if (editingMessageId.value === id) {
        editingMessageId.value = null;
        editBody.value = '';
    }
};

const upsertConversation = (incoming) => {
    if (!incoming || !incoming.id) return;
    const idx = conversationList.value.findIndex((c) => Number(c.id) === Number(incoming.id));
    if (idx === -1) conversationList.value.push(incoming);
    else conversationList.value[idx] = incoming;
};

const updateRoomSummaryFromMessage = (msg, incrementUnreadIfInactive = false) => {
    const summary = {
        id: msg.id,
        user_id: msg.user_id,
        author_name: msg.author_name,
        body_excerpt: makeExcerpt(msg),
        created_at_iso: msg.created_at_iso,
    };

    if (msg.conversation_id === null || msg.conversation_id === undefined) {
        const isExistingLatest = globalMeta.value.last_message?.id === msg.id;
        globalMeta.value = {
            ...globalMeta.value,
            last_message: summary,
            last_message_at_iso: msg.created_at_iso,
        };
        if (
            incrementUnreadIfInactive &&
            !isExistingLatest &&
            Number(msg.user_id) !== Number(props.currentUser.id) &&
            !isActivelyViewing('global')
        ) {
            globalUnreadCount.value += 1;
        }
        return;
    }

    const idx = conversationList.value.findIndex((c) => Number(c.id) === Number(msg.conversation_id));
    if (idx === -1) return;

    const current = conversationList.value[idx];
    const shouldReplaceLatest =
        !current.last_message || Number(msg.id) >= Number(current.last_message.id);
    const nextUnread =
        incrementUnreadIfInactive &&
        Number(msg.user_id) !== Number(props.currentUser.id) &&
        !isActivelyViewing(current.key)
            ? Number(current.unread_count || 0) + 1
            : Number(current.unread_count || 0);

    conversationList.value[idx] = {
        ...current,
        last_message: shouldReplaceLatest ? summary : current.last_message,
        last_message_at_iso: shouldReplaceLatest ? msg.created_at_iso : current.last_message_at_iso,
        unread_count: nextUnread,
    };
};

const setTypingEntry = (roomKey, userId, name) => {
    const currentRoom = typingByRoom.value[roomKey] ?? {};
    typingByRoom.value = {
        ...typingByRoom.value,
        [roomKey]: {
            ...currentRoom,
            [userId]: { name: name ?? 'Someone', expiresAt: Date.now() + 3200 },
        },
    };
};

const clearTypingEntry = (roomKey, userId) => {
    const currentRoom = typingByRoom.value[roomKey];
    if (!currentRoom || !currentRoom[userId]) return;
    const nextRoom = { ...currentRoom };
    delete nextRoom[userId];
    typingByRoom.value = { ...typingByRoom.value, [roomKey]: nextRoom };
};

const upsertOnlineUser = (user) => {
    if (!user || !user.id) return;
    const idx = onlineUsers.value.findIndex((u) => u.id === user.id);
    if (idx === -1) onlineUsers.value.push(user);
    else onlineUsers.value[idx] = user;
};

const autoResizeComposer = () => {
    const el = composerEl.value;
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = `${Math.min(el.scrollHeight, 128)}px`;
};

// Staged attachment helpers
const addPendingFiles = (fileList) => {
    const incoming = Array.from(fileList ?? []);
    if (!incoming.length) return;

    const issues = [];
    const key = activeKey.value;
    const existing = [...(pendingByKey.value[key] ?? [])];
    let runningBytes = existing.reduce((sum, item) => sum + (Number(item.size) || 0), 0);

    for (const file of incoming) {
        const displayName = file.name || `upload-${pendingIdCounter + 1}`;
        if (existing.length >= props.maxAttachmentsPerMessage) {
            issues.push(`Maximum ${props.maxAttachmentsPerMessage} files per message.`);
            break;
        }
        if (file.size === 0) {
            issues.push(`"${displayName}" is empty (0 B) and was skipped.`);
            continue;
        }
        if (props.maxUploadBytes > 0 && file.size > props.maxUploadBytes) {
            issues.push(`"${displayName}" (${formatBytes(file.size)}) exceeds the ${props.maxUploadLabel} per-file limit.`);
            continue;
        }
        const isDuplicate = existing.some(
            (item) =>
                item.name === displayName &&
                item.size === file.size &&
                item.file?.lastModified === file.lastModified
        );
        if (isDuplicate) {
            issues.push(`"${displayName}" is already attached.`);
            continue;
        }
        const isImage =
            file.type.startsWith('image/') &&
            file.type !== 'image/svg+xml' &&
            !/\.(svgz?|html?|xml)$/i.test(displayName);
        existing.push({
            id: `pending-${++pendingIdCounter}`,
            file,
            name: displayName,
            size: file.size,
            isImage,
            previewUrl: isImage ? URL.createObjectURL(file) : null,
        });
        runningBytes += file.size;
    }

    if (props.maxRequestBytes > 0 && runningBytes > props.maxRequestBytes) {
        issues.push(
            `Combined attachments (${formatBytes(runningBytes)}) exceed PHP's ${props.maxRequestLabel || formatBytes(props.maxRequestBytes)} request limit — remove a file or send separately.`
        );
    }

    actionError.value = issues.join(' ');
    pendingByKey.value = { ...pendingByKey.value, [key]: existing };
};

const onFilePickerChange = (event) => {
    addPendingFiles(event.target.files);
    if (event.target) event.target.value = '';
};

const removePendingFile = (id) => {
    const key = activeKey.value;
    const current = pendingByKey.value[key] ?? [];
    const removed = current.find((item) => item.id === id);
    if (removed?.previewUrl) URL.revokeObjectURL(removed.previewUrl);
    pendingByKey.value = {
        ...pendingByKey.value,
        [key]: current.filter((item) => item.id !== id),
    };
};

const clearPendingFilesForKey = (key) => {
    const current = pendingByKey.value[key] ?? [];
    current.forEach((item) => {
        if (item.previewUrl) URL.revokeObjectURL(item.previewUrl);
    });
    const next = { ...pendingByKey.value };
    delete next[key];
    pendingByKey.value = next;
};

const onComposerPaste = (event) => {
    const items = Array.from(event.clipboardData?.items ?? []);
    const files = items
        .filter((item) => item.kind === 'file')
        .map((item) => item.getAsFile())
        .filter(Boolean);
    if (files.length) {
        addPendingFiles(files);
    }
};

const hasFileDrag = (event) =>
    Array.from(event.dataTransfer?.types ?? []).includes('Files');

const onThreadDragOver = (event) => {
    if (hasFileDrag(event)) {
        isDraggingFile.value = true;
    }
};

const onThreadDragLeave = (event) => {
    if (!event.currentTarget.contains(event.relatedTarget)) {
        isDraggingFile.value = false;
    }
};

const onThreadDrop = (event) => {
    isDraggingFile.value = false;
    if (event.dataTransfer?.files?.length) {
        addPendingFiles(event.dataTransfer.files);
    }
};

const extractErrorMessage = (data, status) => {
    if (data?.errors && typeof data.errors === 'object') {
        const first = Object.values(data.errors).flat().find(Boolean);
        if (first) return String(first);
    }
    return data?.message || `Request failed (${status}).`;
};

const subscribeActiveConversationChannel = (key) => {
    if (!echo) return;

    const targetId = key === 'global' ? null : Number(key);
    if (activeConvChannelId === targetId) return;

    if (activeConvChannelId !== null) {
        echo.leave(`chat.conversation.${activeConvChannelId}`);
        activeConvChannel = null;
        activeConvChannelId = null;
    }

    if (targetId !== null && Number.isFinite(targetId)) {
        activeConvChannelId = targetId;
        activeConvChannel = echo
            .private(`chat.conversation.${targetId}`)
            .listenForWhisper('typing', (event) => {
                if (!event?.id || Number(event.id) === Number(props.currentUser.id)) return;
                setTypingEntry(String(targetId), event.id, event.name);
            })
            .error((err) => {
                console.warn('Conversation channel error:', err);
            });
    }
};

const markConversationRead = async (conversationId, lastMessageId = null) => {
    const idx = conversationList.value.findIndex((c) => Number(c.id) === Number(conversationId));
    if (idx !== -1 && Number(conversationList.value[idx].unread_count || 0) !== 0) {
        conversationList.value[idx] = { ...conversationList.value[idx], unread_count: 0 };
    }

    try {
        await fetch(`/chat/conversations/${conversationId}/read`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: readCsrfHeaders(true),
            body: JSON.stringify(lastMessageId ? { last_read_message_id: lastMessageId } : {}),
        });
    } catch {
        // Ignore silent read-receipt errors
    }
};

const fetchConversation = async (conversationId) => {
    try {
        const res = await fetch(`/chat/conversations/${conversationId}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!res.ok) return null;
        const data = await res.json();
        if (data.conversation) {
            upsertConversation(data.conversation);
            if (activeKey.value === String(conversationId)) {
                renameGroupInput.value = data.conversation.display_name ?? '';
            }
            return data.conversation;
        }
    } catch {
        return null;
    }
    return null;
};

const refreshActiveThreadSilently = async () => {
    const keySnapshot = activeKey.value;
    try {
        const endpoint =
            keySnapshot === 'global'
                ? '/chat/messages'
                : `/chat/conversations/${encodeURIComponent(keySnapshot)}/messages`;
        const res = await fetch(endpoint, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!res.ok) return;
        const data = await res.json();
        if (activeKey.value !== keySnapshot) return;

        const stick = isNearBottom();
        const fresh = data.messages ?? [];
        fresh.forEach((m) => upsertMessage(m));
        if (fresh.length) {
            updateRoomSummaryFromMessage(fresh[fresh.length - 1], false);
        }
        if (stick) await scrollToBottom();
    } catch {
        // Ignore silent resync error
    }
};

const selectConversation = async (key, openOnMobile = true) => {
    const nextKey = String(key);
    draftsByKey.value[activeKey.value] = draft.value;

    activeKey.value = nextKey;
    draft.value = draftsByKey.value[nextKey] ?? '';
    replyingTo.value = null;
    editingMessageId.value = null;
    editBody.value = '';
    actionError.value = '';
    broadcastWarning.value = '';

    if (openOnMobile) mobilePane.value = 'thread';
    if (nextKey === 'global') {
        globalUnreadCount.value = 0;
        renameGroupInput.value = '';
    } else {
        const conv = conversationList.value.find((c) => c.key === nextKey);
        renameGroupInput.value = conv?.display_name ?? '';
    }

    syncUrl(nextKey);
    subscribeActiveConversationChannel(nextKey);

    loadingThread.value = true;
    try {
        const endpoint =
            nextKey === 'global'
                ? '/chat/messages'
                : `/chat/conversations/${encodeURIComponent(nextKey)}/messages`;
        const res = await fetch(endpoint, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!res.ok) throw new Error(`Could not load conversation (${res.status}).`);
        const data = await res.json();

        if (activeKey.value !== nextKey) return;
        messages.value = data.messages ?? [];
        hasMore.value = Boolean(data.has_more);

        if (nextKey !== 'global' && isTabVisible()) {
            const lastId = messages.value.length ? messages.value[messages.value.length - 1].id : null;
            markConversationRead(Number(nextKey), lastId);
        }

        await scrollToBottom();
        await nextTick();
        autoResizeComposer();
        if (isDesktopViewport()) composerEl.value?.focus();
    } catch (error) {
        actionError.value = error.message || 'Failed to load messages.';
    } finally {
        if (activeKey.value === nextKey) loadingThread.value = false;
    }
};

const goBackToInbox = () => {
    mobilePane.value = 'list';
    showInfoPanel.value = false;
};

const loadOlderMessages = async () => {
    if (loadingOlder.value || !hasMore.value || !messages.value.length) return;
    loadingOlder.value = true;
    actionError.value = '';

    const el = scrollEl.value;
    const previousHeight = el?.scrollHeight ?? 0;
    const oldestId = messages.value[0].id;
    const keySnapshot = activeKey.value;

    try {
        const endpoint =
            keySnapshot === 'global'
                ? `/chat/messages?before_id=${encodeURIComponent(oldestId)}`
                : `/chat/conversations/${encodeURIComponent(keySnapshot)}/messages?before_id=${encodeURIComponent(oldestId)}`;

        const res = await fetch(endpoint, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!res.ok) throw new Error(`Could not load earlier messages (${res.status}).`);
        const data = await res.json();

        if (activeKey.value !== keySnapshot) return;
        const existingIds = new Set(messages.value.map((m) => m.id));
        const older = (data.messages ?? []).filter((m) => !existingIds.has(m.id));
        messages.value = [...older, ...messages.value];
        hasMore.value = Boolean(data.has_more);
        await nextTick();
        if (el) el.scrollTop = el.scrollHeight - previousHeight;
    } catch (error) {
        actionError.value = error.message || 'Failed to load earlier messages.';
    } finally {
        loadingOlder.value = false;
    }
};

const emitTypingWhisper = () => {
    autoResizeComposer();
    if (connectionState.value !== 'connected') return;
    const channel = isGlobalActive.value ? globalChannel : activeConvChannel;
    if (!channel) return;

    const now = Date.now();
    if (now - lastWhisperAt < 1500) return;
    lastWhisperAt = now;
    try {
        channel.whisper('typing', { id: props.currentUser.id, name: props.currentUser.name });
    } catch {
        // Ignore if client whispers are disabled
    }
};

const postFormDataWithProgress = (url, formData) =>
    new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.__cancelledByUser = false;
        activeUploadXhr = xhr;

        xhr.open('POST', url, true);
        xhr.withCredentials = true;

        const headers = readCsrfHeaders(false);
        Object.entries(headers).forEach(([k, v]) => xhr.setRequestHeader(k, v));

        xhr.upload.onprogress = (event) => {
            if (event.lengthComputable && event.total > 0) {
                const pct = Math.min(100, Math.round((event.loaded / event.total) * 100));
                uploadProgress.value = pct;
                uploadPhase.value = pct >= 100 ? 'processing' : 'uploading';
            }
        };

        xhr.onload = () => {
            if (activeUploadXhr === xhr) activeUploadXhr = null;
            let data = {};
            try {
                data = JSON.parse(xhr.responseText || '{}');
            } catch {
                data = {};
            }
            if (xhr.status >= 200 && xhr.status < 300) {
                resolve(data);
            } else {
                const limitNote = props.maxRequestLabel
                    ? `${props.maxUploadLabel} per file / ${props.maxRequestLabel} total`
                    : props.maxUploadLabel;
                const msg = xhr.status === 413
                    ? `Upload too large for server limit (${limitNote}).`
                    : extractErrorMessage(data, xhr.status);
                reject(new Error(msg));
            }
        };

        xhr.onabort = () => {
            if (activeUploadXhr === xhr) activeUploadXhr = null;
            const err = new Error('Upload cancelled.');
            err.cancelled = Boolean(xhr.__cancelledByUser);
            reject(err);
        };

        xhr.onerror = () => {
            if (activeUploadXhr === xhr) activeUploadXhr = null;
            reject(new Error('Network error while uploading attachment(s).'));
        };

        xhr.send(formData);
    });

const sendMessage = async () => {
    const body = draft.value.trim();
    const keySnapshot = activeKey.value;
    const filesToSend = [...(pendingByKey.value[keySnapshot] ?? [])];

    if ((!body && !filesToSend.length) || sending.value) return;

    const totalFileBytes = filesToSend.reduce((sum, item) => sum + (Number(item.size) || 0), 0);
    if (filesToSend.length && props.maxRequestBytes > 0 && totalFileBytes > props.maxRequestBytes) {
        actionError.value = `Combined attachments (${formatBytes(totalFileBytes)}) exceed the server's ${props.maxRequestLabel || formatBytes(props.maxRequestBytes)} request limit. Remove a file or send them separately.`;
        return;
    }

    sending.value = true;
    actionError.value = '';
    broadcastWarning.value = '';

    const conversationId = keySnapshot === 'global' ? null : Number(keySnapshot);
    const replyToId = replyingTo.value?.id ?? null;

    try {
        let data;

        if (filesToSend.length) {
            uploadProgress.value = 0;
            uploadPhase.value = 'uploading';
            const formData = new FormData();
            formData.append('body', body);
            if (conversationId !== null) formData.append('conversation_id', String(conversationId));
            if (replyToId !== null) formData.append('reply_to_id', String(replyToId));
            filesToSend.forEach((item) => formData.append('attachments[]', item.file, item.name));
            data = await postFormDataWithProgress('/chat/messages', formData);
        } else {
            const res = await fetch('/chat/messages', {
                method: 'POST',
                credentials: 'same-origin',
                headers: readCsrfHeaders(true),
                body: JSON.stringify({
                    body,
                    reply_to_id: replyToId,
                    conversation_id: conversationId,
                }),
            });
            data = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(extractErrorMessage(data, res.status));
        }

        if (activeKey.value === keySnapshot) {
            upsertMessage(data.message);
        }
        updateRoomSummaryFromMessage(data.message, false);
        draft.value = '';
        draftsByKey.value[keySnapshot] = '';
        clearPendingFilesForKey(keySnapshot);
        replyingTo.value = null;
        await nextTick();
        autoResizeComposer();

        if (data.broadcasted === false) {
            broadcastWarning.value = 'Saved to history, but Reverb did not broadcast live.';
        }
        await scrollToBottom();
    } catch (error) {
        if (!error?.cancelled) {
            actionError.value = error.message || 'Could not send message.';
        }
    } finally {
        activeUploadXhr = null;
        uploadProgress.value = null;
        uploadPhase.value = 'idle';
        sending.value = false;
        composerEl.value?.focus();
    }
};

const onComposerKeydown = (event) => {
    if (event.key === 'Enter' && !event.shiftKey) {
        event.preventDefault();
        sendMessage();
    }
};

const startReply = (message) => {
    replyingTo.value = message;
    composerEl.value?.focus();
};

const startEdit = (message) => {
    editingMessageId.value = message.id;
    editBody.value = message.body ?? '';
    actionError.value = '';
};

const cancelEdit = () => {
    editingMessageId.value = null;
    editBody.value = '';
};

const saveEdit = async (message) => {
    const body = editBody.value.trim();
    const hasAttachments = Boolean(message.attachments?.length);
    if ((!body && !hasAttachments) || savingEdit.value) return;
    savingEdit.value = true;
    actionError.value = '';

    try {
        const res = await fetch(`/chat/messages/${message.id}`, {
            method: 'PATCH',
            credentials: 'same-origin',
            headers: readCsrfHeaders(true),
            body: JSON.stringify({ body }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(extractErrorMessage(data, res.status));
        upsertMessage(data.message);
        if (
            data.message.conversation_id === null &&
            globalMeta.value.last_message?.id === data.message.id
        ) {
            updateRoomSummaryFromMessage(data.message, false);
        } else if (data.message.conversation_id !== null) {
            const conv = conversationList.value.find((c) => Number(c.id) === Number(data.message.conversation_id));
            if (conv?.last_message?.id === data.message.id) {
                updateRoomSummaryFromMessage(data.message, false);
            }
        }
        cancelEdit();
    } catch (error) {
        actionError.value = error.message || 'Could not update message.';
    } finally {
        savingEdit.value = false;
    }
};

const deleteMessage = async (message) => {
    const ok = await confirm({
        title: 'Delete message?',
        message: 'Delete this chat message permanently? This cannot be undone.',
        confirmText: 'Delete message',
        variant: 'danger',
    });
    if (!ok) return;
    actionError.value = '';
    try {
        const res = await fetch(`/chat/messages/${message.id}`, {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: readCsrfHeaders(true),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(extractErrorMessage(data, res.status));
        removeMessageById(message.id);
        if (message.conversation_id !== null) {
            fetchConversation(message.conversation_id);
        }
    } catch (error) {
        actionError.value = error.message || 'Could not delete message.';
    }
};

const canDeleteMessage = (row) => {
    if (row.isMine) return true;
    if (isGlobalActive.value) return Boolean(props.canModerate);
    return Boolean(activeConversation.value?.can_manage);
};

const messageActions = (row) => [
    { label: 'Reply', onClick: () => startReply(row.message) },
    { label: 'Edit', show: row.isMine, onClick: () => startEdit(row.message) },
    { divider: true, show: canDeleteMessage(row) },
    { label: 'Delete', danger: true, show: canDeleteMessage(row), onClick: () => deleteMessage(row.message) },
];

const openNewModal = (tab = 'direct') => {
    newModalTab.value = tab;
    userSearch.value = '';
    groupName.value = '';
    selectedMemberIds.value = [];
    actionError.value = '';
    showNewModal.value = true;
};

const startDirectChat = async (userId) => {
    if (creatingConversation.value) return;
    creatingConversation.value = true;
    actionError.value = '';

    try {
        const res = await fetch('/chat/conversations/direct', {
            method: 'POST',
            credentials: 'same-origin',
            headers: readCsrfHeaders(true),
            body: JSON.stringify({ user_id: userId }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(extractErrorMessage(data, res.status));

        upsertConversation(data.conversation);
        sidebarSearch.value = '';
        showNewModal.value = false;
        showInfoPanel.value = false;
        await selectConversation(data.conversation.key, true);
    } catch (error) {
        actionError.value = error.message || 'Could not start direct message.';
    } finally {
        creatingConversation.value = false;
    }
};

const createGroupChat = async () => {
    const name = groupName.value.trim();
    if (!name || !selectedMemberIds.value.length || creatingConversation.value) return;
    creatingConversation.value = true;
    actionError.value = '';

    try {
        const res = await fetch('/chat/conversations/group', {
            method: 'POST',
            credentials: 'same-origin',
            headers: readCsrfHeaders(true),
            body: JSON.stringify({ name, participant_ids: selectedMemberIds.value }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(extractErrorMessage(data, res.status));

        upsertConversation(data.conversation);
        showNewModal.value = false;
        await selectConversation(data.conversation.key, true);
    } catch (error) {
        actionError.value = error.message || 'Could not create group chat.';
    } finally {
        creatingConversation.value = false;
    }
};

const toggleMemberSelection = (userId) => {
    const id = Number(userId);
    if (selectedMemberIds.value.includes(id)) {
        selectedMemberIds.value = selectedMemberIds.value.filter((x) => x !== id);
    } else {
        selectedMemberIds.value = [...selectedMemberIds.value, id];
    }
};

const saveGroupName = async () => {
    const conv = activeConversation.value;
    const name = renameGroupInput.value.trim();
    if (!conv || !name || savingGroupName.value) return;
    savingGroupName.value = true;
    actionError.value = '';

    try {
        const res = await fetch(`/chat/conversations/${conv.id}`, {
            method: 'PATCH',
            credentials: 'same-origin',
            headers: readCsrfHeaders(true),
            body: JSON.stringify({ name }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(extractErrorMessage(data, res.status));
        upsertConversation(data.conversation);
    } catch (error) {
        actionError.value = error.message || 'Could not rename group.';
    } finally {
        savingGroupName.value = false;
    }
};

const addGroupMember = async () => {
    const conv = activeConversation.value;
    const userId = Number(addMemberUserId.value);
    if (!conv || !userId || addingMember.value) return;
    addingMember.value = true;
    actionError.value = '';

    try {
        const res = await fetch(`/chat/conversations/${conv.id}/members`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: readCsrfHeaders(true),
            body: JSON.stringify({ user_ids: [userId] }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(extractErrorMessage(data, res.status));
        upsertConversation(data.conversation);
        addMemberUserId.value = '';
    } catch (error) {
        actionError.value = error.message || 'Could not add member.';
    } finally {
        addingMember.value = false;
    }
};

const leaveGroupChat = async () => {
    const conv = activeConversation.value;
    if (!conv || conv.type !== 'group') return;
    const ok = await confirm({
        title: 'Leave group chat?',
        message: `Leave "${conv.display_name}"? You will stop receiving messages from this group.`,
        confirmText: 'Leave group',
        variant: 'warning',
    });
    if (!ok) return;
    actionError.value = '';

    try {
        const res = await fetch(`/chat/conversations/${conv.id}/leave`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: readCsrfHeaders(true),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(extractErrorMessage(data, res.status));

        conversationList.value = conversationList.value.filter((c) => Number(c.id) !== Number(conv.id));
        showInfoPanel.value = false;
        await selectConversation('global', false);
        if (!isDesktopViewport()) mobilePane.value = 'list';
    } catch (error) {
        actionError.value = error.message || 'Could not leave group.';
    }
};

const handleIncomingMessage = async (payload) => {
    const roomKey =
        payload.conversation_id === null || payload.conversation_id === undefined
            ? 'global'
            : String(payload.conversation_id);

    if (roomKey !== 'global') {
        const exists = conversationList.value.some((c) => c.key === roomKey);
        if (!exists) {
            await fetchConversation(payload.conversation_id);
        }
    }

    const viewing = isActivelyViewing(roomKey);
    const isMine = Number(payload.user_id) === Number(props.currentUser.id);
    const stickToBottom = isNearBottom() || isMine;

    if (payload.user_id) {
        clearTypingEntry(roomKey, payload.user_id);
    }

    updateRoomSummaryFromMessage(payload, !viewing && !isMine);

    if (activeKey.value === roomKey) {
        upsertMessage(payload);
        if (stickToBottom) await scrollToBottom();
        if (viewing && roomKey !== 'global' && !isMine) {
            markConversationRead(Number(roomKey), payload.id);
        }
    }
};

const handleUpdatedMessage = (payload) => {
    const roomKey =
        payload.conversation_id === null || payload.conversation_id === undefined
            ? 'global'
            : String(payload.conversation_id);

    if (activeKey.value === roomKey) {
        upsertMessage(payload);
    }

    if (roomKey === 'global' && globalMeta.value.last_message?.id === payload.id) {
        updateRoomSummaryFromMessage(payload, false);
    } else if (roomKey !== 'global') {
        const conv = conversationList.value.find((c) => c.key === roomKey);
        if (conv?.last_message?.id === payload.id) {
            updateRoomSummaryFromMessage(payload, false);
        }
    }
};

const handleDeletedMessage = (payload) => {
    const roomKey =
        payload.conversation_id === null || payload.conversation_id === undefined
            ? 'global'
            : String(payload.conversation_id);

    if (activeKey.value === roomKey) {
        removeMessageById(payload.id);
    }
};

const onVisibilityChange = () => {
    if (document.visibilityState !== 'visible') return;
    if (activeKey.value === 'global') {
        if (isActivelyViewing('global')) globalUnreadCount.value = 0;
    } else if (isActivelyViewing(activeKey.value) && messages.value.length) {
        const lastId = messages.value[messages.value.length - 1].id;
        markConversationRead(Number(activeKey.value), lastId);
    }
};

const onGlobalKeydown = (event) => {
    if (event.key === 'Escape' && previewAttachment.value) {
        previewAttachment.value = null;
    }
};

const connectRealtime = () => {
    if (!props.reverbConfigured) {
        connectionState.value = 'unconfigured';
        return;
    }
    echo = getEcho();
    if (!echo) {
        connectionState.value = 'unconfigured';
        return;
    }

    const pusherConn = echo.connector?.pusher?.connection;
    if (pusherConn) {
        connectionState.value = pusherConn.state === 'connected' ? 'connected' : 'connecting';
        if (pusherConn.state === 'connected') hasConnectedOnce = true;
        onConnectionChange = (states) => {
            connectionState.value = states.current;
            if (states.current === 'connected') {
                if (hasConnectedOnce) {
                    refreshActiveThreadSilently();
                    conversationList.value.forEach((c) => fetchConversation(c.id));
                }
                hasConnectedOnce = true;
            }
        };
        pusherConn.bind('state_change', onConnectionChange);
    }

    globalChannel = echo
        .join('global-chat')
        .here((users) => {
            onlineUsers.value = [];
            (users ?? []).forEach(upsertOnlineUser);
        })
        .joining((user) => upsertOnlineUser(user))
        .leaving((user) => {
            onlineUsers.value = onlineUsers.value.filter((u) => u.id !== user.id);
            clearTypingEntry('global', user.id);
        })
        .listen('.message.sent', (payload) => handleIncomingMessage(payload))
        .listen('.message.updated', (payload) => handleUpdatedMessage(payload))
        .listen('.message.deleted', (payload) => handleDeletedMessage(payload))
        .listenForWhisper('typing', (event) => {
            if (!event?.id || Number(event.id) === Number(props.currentUser.id)) return;
            setTypingEntry('global', event.id, event.name);
        })
        .error((err) => {
            console.warn('Global chat channel error:', err);
            actionError.value = 'Realtime auth failed for Global Chat. Refresh the page and verify Reverb is running.';
        });

    userInboxChannel = echo
        .private(`chat.user.${props.currentUser.id}`)
        .listen('.message.sent', (payload) => handleIncomingMessage(payload))
        .listen('.message.updated', (payload) => handleUpdatedMessage(payload))
        .listen('.message.deleted', (payload) => handleDeletedMessage(payload))
        .listen('.conversation.updated', async (payload) => {
            if (!payload?.conversation_id) return;
            if (payload.action === 'removed') {
                conversationList.value = conversationList.value.filter(
                    (c) => Number(c.id) !== Number(payload.conversation_id)
                );
                if (activeKey.value === String(payload.conversation_id)) {
                    await selectConversation('global', false);
                    if (!isDesktopViewport()) mobilePane.value = 'list';
                }
                return;
            }
            await fetchConversation(payload.conversation_id);
        })
        .listen('.conversation.read', (payload) => {
            if (!payload?.conversation_id || !payload?.user_id) return;
            const idx = conversationList.value.findIndex(
                (c) => Number(c.id) === Number(payload.conversation_id)
            );
            if (idx === -1) return;
            const conv = conversationList.value[idx];
            const participants = (conv.participants ?? []).map((p) =>
                Number(p.id) === Number(payload.user_id)
                    ? { ...p, last_read_message_id: Number(payload.last_read_message_id) }
                    : p
            );
            conversationList.value[idx] = { ...conv, participants };
        })
        .error((err) => {
            console.warn('User inbox channel error:', err);
            actionError.value = 'Realtime auth failed for private messages. Verify Reverb is restarted.';
        });

    subscribeActiveConversationChannel(activeKey.value);
};

onMounted(async () => {
    await scrollToBottom();
    if (activeConversation.value) {
        renameGroupInput.value = activeConversation.value.display_name ?? '';
    }
    document.addEventListener('visibilitychange', onVisibilityChange);
    window.addEventListener('keydown', onGlobalKeydown);
    connectRealtime();

    typingCleanupTimer = window.setInterval(() => {
        const now = Date.now();
        let anyChanged = false;
        const nextAll = {};
        for (const [roomKey, roomMap] of Object.entries(typingByRoom.value)) {
            const nextRoom = {};
            for (const [uid, entry] of Object.entries(roomMap)) {
                if (entry.expiresAt > now) nextRoom[uid] = entry;
                else anyChanged = true;
            }
            if (Object.keys(nextRoom).length) nextAll[roomKey] = nextRoom;
        }
        if (anyChanged) typingByRoom.value = nextAll;
    }, 1000);
});

onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onVisibilityChange);
    window.removeEventListener('keydown', onGlobalKeydown);
    Object.values(pendingByKey.value).forEach((list) => {
        list.forEach((item) => {
            if (item.previewUrl) URL.revokeObjectURL(item.previewUrl);
        });
    });
    if (typingCleanupTimer) window.clearInterval(typingCleanupTimer);
    if (echo) {
        const pusherConn = echo.connector?.pusher?.connection;
        if (pusherConn && onConnectionChange) {
            pusherConn.unbind('state_change', onConnectionChange);
        }
        if (activeConvChannelId !== null) {
            echo.leave(`chat.conversation.${activeConvChannelId}`);
        }
        echo.leave(`chat.user.${props.currentUser.id}`);
        echo.leave('global-chat');
    }
});
</script>

<template>
    <AppLayout title="Chat" full-bleed>
        <template #actions>
            <span class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium" :class="statusPill.cls">
                <span class="h-1.5 w-1.5 rounded-full" :class="statusPill.dot" />
                {{ statusPill.label }}
            </span>
            <button
                type="button"
                @click="openNewModal('direct')"
                class="rounded-md bg-accent px-2.5 py-1 text-sm font-semibold text-on-accent transition hover:bg-accent-hover"
            >
                New chat
            </button>
        </template>

        <div
            class="grid h-full min-h-0 grid-cols-1 md:grid-cols-[300px_minmax(0,1fr)]"
            :class="showInfoPanel ? 'xl:grid-cols-[300px_minmax(0,1fr)_260px]' : ''"
        >
            <!-- Left Inbox Sidebar -->
            <aside
                class="min-h-0 flex-col border-r border-line bg-surface"
                :class="mobilePane === 'list' ? 'flex' : 'hidden md:flex'"
            >
                <div class="space-y-2.5 border-b border-line bg-canvas-inset px-3 py-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <h2 class="text-base font-semibold text-ink">Chats</h2>
                            <span
                                v-if="totalUnreadCount > 0"
                                class="rounded-full bg-accent px-2 py-0.5 text-xs font-semibold leading-none text-on-accent"
                            >
                                {{ totalUnreadCount }}
                            </span>
                        </div>
                        <button
                            type="button"
                            @click="openNewModal('direct')"
                            class="inline-flex h-8 w-8 items-center justify-center rounded-md border border-line bg-btn-bg text-ink transition hover:bg-btn-hover"
                            title="New message or group"
                            aria-label="New message or group"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487 19.5 7.125m-2.638-2.638-9.75 9.75L6 18l3.75-1.112 9.75-9.75ZM5 21h14" />
                            </svg>
                        </button>
                    </div>

                    <input
                        v-model="sidebarSearch"
                        type="text"
                        placeholder="Search chats or people…"
                        class="w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none placeholder:text-ink-subtle/70 focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                    />

                    <div class="flex items-center gap-1">
                        <button
                            type="button"
                            @click="sidebarFilter = 'all'"
                            class="rounded-full border px-2.5 py-0.5 text-xs font-medium transition"
                            :class="sidebarFilter === 'all' ? 'border-link bg-link/10 font-semibold text-link' : 'border-line bg-surface text-ink-muted hover:text-ink'"
                        >
                            All
                        </button>
                        <button
                            type="button"
                            @click="sidebarFilter = 'unread'"
                            class="rounded-full border px-2.5 py-0.5 text-xs font-medium transition"
                            :class="sidebarFilter === 'unread' ? 'border-link bg-link/10 font-semibold text-link' : 'border-line bg-surface text-ink-muted hover:text-ink'"
                        >
                            Unread<template v-if="totalUnreadCount > 0"> ({{ totalUnreadCount }})</template>
                        </button>
                    </div>
                </div>

                <div class="flex-1 overflow-y-auto">
                    <!-- Pinned Global Chat -->
                    <div v-if="showGlobalInSidebar" class="border-b border-line p-1.5">
                        <button
                            type="button"
                            @click="selectConversation('global', true)"
                            class="flex w-full items-center gap-2.5 rounded-md px-2.5 py-2 text-left transition"
                            :class="
                                isGlobalActive
                                    ? 'bg-accent-soft/70 ring-1 ring-accent-line'
                                    : 'hover:bg-surface-muted/70'
                            "
                        >
                            <div class="relative flex h-9 w-9 shrink-0 items-center justify-center rounded-full border border-accent-line bg-accent-soft text-accent-ink">
                                <svg class="h-4.5 w-4.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Zm-9-9h18M12 3c2.5 2.5 3.75 5.5 3.75 9S14.5 18.5 12 21m0-18c-2.5 2.5-3.75 5.5-3.75 9S9.5 18.5 12 21" />
                                </svg>
                                <span
                                    v-if="sortedOnlineUsers.length > 0"
                                    class="absolute -bottom-0.5 -right-0.5 h-2.5 w-2.5 rounded-full bg-emerald-500 ring-2 ring-surface"
                                />
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <div class="flex min-w-0 items-center gap-1.5">
                                        <span class="truncate text-sm text-ink" :class="globalUnreadCount > 0 ? 'font-bold' : 'font-semibold'">
                                            Global Chat
                                        </span>
                                        <span class="shrink-0 rounded-full border border-accent-line bg-accent-soft px-1.5 py-0 text-xs font-medium text-accent-ink">
                                            Pin
                                        </span>
                                    </div>
                                    <span class="shrink-0 whitespace-nowrap text-xs text-ink-subtle">
                                        {{ formatListTime(globalMeta.last_message_at_iso) }}
                                    </span>
                                </div>
                                <div class="mt-0.5 flex items-center justify-between gap-2">
                                    <p
                                        class="truncate text-xs"
                                        :class="globalUnreadCount > 0 ? 'font-semibold text-ink' : 'text-ink-subtle'"
                                    >
                                        {{ previewLine(globalMeta.last_message) }}
                                    </p>
                                    <span
                                        v-if="globalUnreadCount > 0"
                                        class="shrink-0 rounded-full bg-accent px-1.5 py-0.5 text-xs font-semibold leading-none text-on-accent"
                                    >
                                        {{ globalUnreadCount }}
                                    </span>
                                </div>
                            </div>
                        </button>
                    </div>

                    <!-- Direct & Group Chats -->
                    <div class="p-1.5">
                        <p class="px-2.5 pb-1 pt-1.5 text-xs font-semibold uppercase tracking-wide text-ink-subtle">
                            Messages
                        </p>

                        <ul v-if="filteredConversations.length" class="space-y-0.5">
                            <li v-for="conv in filteredConversations" :key="conv.key">
                                <button
                                    type="button"
                                    @click="selectConversation(conv.key, true)"
                                    class="flex w-full items-center gap-2.5 rounded-md px-2.5 py-2 text-left transition"
                                    :class="
                                        activeKey === conv.key
                                            ? 'bg-surface-muted ring-1 ring-line'
                                            : 'hover:bg-surface-muted/60'
                                    "
                                >
                                    <div class="relative shrink-0">
                                        <UserAvatar
                                            :name="conv.avatar_name"
                                            :seed="conv.avatar_seed"
                                            :src="conv.avatar_url ?? ''"
                                            size="sm"
                                        />
                                        <span
                                            v-if="conv.type === 'direct' && conv.other_user_id && onlineUserIds.has(Number(conv.other_user_id))"
                                            class="absolute -bottom-0.5 -right-0.5 h-2.5 w-2.5 rounded-full bg-emerald-500 ring-2 ring-surface"
                                        />
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center justify-between gap-2">
                                            <span
                                                class="truncate text-sm text-ink"
                                                :class="conv.unread_count > 0 ? 'font-bold' : 'font-semibold'"
                                            >
                                                {{ conv.display_name }}
                                            </span>
                                            <span class="shrink-0 whitespace-nowrap text-xs text-ink-subtle">
                                                {{ formatListTime(conv.last_message_at_iso) }}
                                            </span>
                                        </div>
                                        <div class="mt-0.5 flex items-center justify-between gap-2">
                                            <p
                                                class="truncate text-xs"
                                                :class="conv.unread_count > 0 ? 'font-semibold text-ink' : 'text-ink-subtle'"
                                            >
                                                {{ previewLine(conv.last_message) }}
                                            </p>
                                            <span
                                                v-if="conv.unread_count > 0"
                                                class="shrink-0 rounded-full bg-accent px-1.5 py-0.5 text-xs font-semibold leading-none text-on-accent"
                                            >
                                                {{ conv.unread_count }}
                                            </span>
                                        </div>
                                    </div>
                                </button>
                            </li>
                        </ul>

                        <p v-else-if="!sidebarQuickPeople.length" class="px-3 py-5 text-center text-xs text-ink-subtle">
                            <template v-if="sidebarFilter === 'unread'">No unread messages.</template>
                            <template v-else-if="sidebarSearch.trim()">No matching conversations.</template>
                            <template v-else>No direct or group chats yet. Tap <strong>New chat</strong> to start one.</template>
                        </p>

                        <div v-if="sidebarQuickPeople.length" class="mt-2 border-t border-line pt-2">
                            <p class="px-2.5 pb-1 text-xs font-semibold uppercase tracking-wide text-ink-subtle">
                                Start a chat
                            </p>
                            <ul class="space-y-0.5">
                                <li v-for="person in sidebarQuickPeople" :key="person.id">
                                    <button
                                        type="button"
                                        @click="startDirectChat(person.id)"
                                        class="flex w-full items-center gap-2.5 rounded-md px-2.5 py-2 text-left transition hover:bg-surface-muted/60"
                                    >
                                        <div class="relative shrink-0">
                                            <UserAvatar :name="person.name" :seed="String(person.id)" :src="person.avatar_url ?? ''" size="xs" />
                                            <span
                                                v-if="onlineUserIds.has(Number(person.id))"
                                                class="absolute -bottom-0.5 -right-0.5 h-2 w-2 rounded-full bg-emerald-500 ring-2 ring-surface"
                                            />
                                        </div>
                                        <div class="min-w-0 flex-1">
                                            <p class="truncate text-sm font-medium text-ink">{{ person.name }}</p>
                                            <p class="truncate font-mono text-xs text-ink-subtle">@{{ person.username }}</p>
                                        </div>
                                    </button>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </aside>

            <!-- Active Thread Pane (with Drag & Drop) -->
            <section
                class="relative min-h-0 min-w-0 flex-col overflow-hidden bg-canvas"
                :class="mobilePane === 'thread' ? 'flex' : 'hidden md:flex'"
                @dragover.prevent="onThreadDragOver"
                @dragleave="onThreadDragLeave"
                @drop.prevent="onThreadDrop"
            >
                <!-- Drop Overlay -->
                <div
                    v-if="isDraggingFile"
                    class="pointer-events-none absolute inset-0 z-30 flex items-center justify-center bg-black/45 p-4 backdrop-blur-xs"
                >
                    <div class="rounded-md border-2 border-dashed border-accent-line bg-surface px-8 py-6 text-center shadow-xl">
                        <p class="text-base font-semibold text-accent-ink">Drop files to attach</p>
                        <p class="mt-1 text-xs text-ink-subtle">
                            Up to {{ maxAttachmentsPerMessage }} files, max {{ maxUploadLabel }} each
                        </p>
                    </div>
                </div>

                <!-- Thread Header -->
                <header class="flex items-center justify-between gap-2 border-b border-line bg-canvas-inset px-3 py-2 sm:px-4">
                    <div class="flex min-w-0 items-center gap-2.5">
                        <button
                            type="button"
                            @click="goBackToInbox"
                            class="inline-flex shrink-0 items-center gap-1 rounded-md border border-line bg-btn-bg px-2 py-1 text-sm font-medium text-ink hover:bg-btn-hover md:hidden"
                            aria-label="Back to chats"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" />
                            </svg>
                            <span
                                v-if="otherUnreadCount > 0"
                                class="rounded-full bg-accent px-1.5 py-0 text-xs font-semibold text-on-accent"
                            >
                                {{ otherUnreadCount }}
                            </span>
                        </button>

                        <div
                            v-if="isGlobalActive"
                            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-accent-line bg-accent-soft text-accent-ink"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Zm-9-9h18M12 3c2.5 2.5 3.75 5.5 3.75 9S14.5 18.5 12 21m0-18c-2.5 2.5-3.75 5.5-3.75 9S9.5 18.5 12 21" />
                            </svg>
                        </div>
                        <div v-else class="relative shrink-0">
                            <UserAvatar
                                :name="activeConversation.avatar_name"
                                :seed="activeConversation.avatar_seed"
                                :src="activeConversation.avatar_url ?? ''"
                                size="sm"
                            />
                            <span
                                v-if="activeConversation.type === 'direct' && activeConversation.other_user_id && onlineUserIds.has(Number(activeConversation.other_user_id))"
                                class="absolute -bottom-0.5 -right-0.5 h-2.5 w-2.5 rounded-full bg-emerald-500 ring-2 ring-canvas-inset"
                            />
                        </div>

                        <div class="min-w-0">
                            <h2 class="truncate text-sm font-semibold leading-tight text-ink sm:text-base">
                                {{ isGlobalActive ? 'Global Chat' : activeConversation.display_name }}
                            </h2>
                            <p class="truncate text-xs text-ink-subtle">
                                <template v-if="isGlobalActive">
                                    {{ sortedOnlineUsers.length }} online<template v-if="chatTopic"> &middot; {{ chatTopic }}</template>
                                </template>
                                <template v-else-if="activeConversation.type === 'direct'">
                                    <span
                                        v-if="activeConversation.other_user_id && onlineUserIds.has(Number(activeConversation.other_user_id))"
                                        class="font-medium text-emerald-600 dark:text-emerald-400"
                                    >
                                        Active now
                                    </span>
                                    <template v-else>{{ activeConversation.subtitle }}</template>
                                </template>
                                <template v-else>
                                    {{ activeConversation.subtitle }}<template v-if="activeGroupOnlineCount > 0"> &middot; {{ activeGroupOnlineCount }} online</template>
                                </template>
                            </p>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click="showInfoPanel = !showInfoPanel"
                        class="inline-flex shrink-0 items-center gap-1.5 rounded-md border px-2.5 py-1 text-sm font-medium transition"
                        :class="
                            showInfoPanel
                                ? 'border-link bg-link/10 text-link'
                                : 'border-line bg-btn-bg text-ink hover:bg-btn-hover'
                        "
                        aria-label="Toggle chat info"
                    >
                        <span v-if="isGlobalActive" class="h-1.5 w-1.5 rounded-full bg-emerald-500" />
                        <span>{{ isGlobalActive ? sortedOnlineUsers.length : 'Info' }}</span>
                    </button>
                </header>

                <!-- Notices -->
                <div v-if="broadcastWarning" class="border-b border-amber-200 bg-amber-50 px-4 py-1.5 text-sm text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/60 dark:text-amber-300">
                    {{ broadcastWarning }}
                </div>
                <div v-if="actionError" class="flex items-center justify-between gap-2 border-b border-danger-line bg-danger-soft px-4 py-1.5 text-sm text-danger">
                    <span class="min-w-0 break-words">{{ actionError }}</span>
                    <button type="button" @click="actionError = ''" class="shrink-0 font-bold">&#10005;</button>
                </div>

                <!-- Messages Stream -->
                <div ref="scrollEl" class="min-w-0 flex-1 overflow-x-hidden overflow-y-auto px-3 py-3 sm:px-5">
                    <div v-if="loadingThread" role="status" aria-label="Loading messages" class="flex h-full flex-col justify-end gap-4 py-2">
                        <div class="flex items-start gap-2">
                            <div class="gog-skeleton h-7 w-7 shrink-0 rounded-full" />
                            <div class="gog-skeleton h-12 w-52 max-w-[75%] rounded-2xl" />
                        </div>
                        <div class="flex justify-end">
                            <div class="gog-skeleton h-10 w-44 max-w-[70%] rounded-2xl" />
                        </div>
                        <div class="flex items-start gap-2">
                            <div class="gog-skeleton h-7 w-7 shrink-0 rounded-full" />
                            <div class="gog-skeleton h-16 w-64 max-w-[80%] rounded-2xl" />
                        </div>
                        <div class="flex justify-end">
                            <div class="gog-skeleton h-11 w-40 max-w-[65%] rounded-2xl" />
                        </div>
                    </div>

                    <template v-else>
                        <div v-if="hasMore" class="mb-3 flex justify-center">
                            <button
                                type="button"
                                :disabled="loadingOlder"
                                @click="loadOlderMessages"
                                class="rounded-md border border-line bg-btn-bg px-3 py-1 text-sm font-medium text-ink hover:bg-btn-hover disabled:opacity-60"
                            >
                                {{ loadingOlder ? 'Loading…' : 'Load earlier messages' }}
                            </button>
                        </div>

                        <div v-if="!messages.length" class="flex h-full flex-col items-center justify-center px-4 text-center">
                            <p class="text-sm font-semibold text-ink">
                                {{ isGlobalActive ? 'Global Chat' : activeConversation.display_name }}
                            </p>
                            <p class="mt-1 text-xs text-ink-subtle">No messages yet. Say hello or share a file below.</p>
                        </div>

                        <template v-for="row in groupedRows" :key="row.key">
                            <div v-if="row.type === 'divider'" class="my-3 flex items-center gap-3">
                                <div class="h-px flex-1 bg-line" />
                                <span class="rounded-full border border-line bg-surface px-2.5 py-0.5 text-xs font-medium text-ink-subtle">
                                    {{ row.label }}
                                </span>
                                <div class="h-px flex-1 bg-line" />
                            </div>

                            <div
                                v-else
                                class="group flex min-w-0 items-start gap-2"
                                :class="[row.isMine ? 'justify-end' : 'justify-start', row.grouped ? 'mt-0.5' : 'mt-3']"
                            >
                                <div v-if="!row.isMine" class="w-7 shrink-0">
                                    <UserAvatar
                                        v-if="!row.grouped"
                                        :name="row.message.author_name"
                                        :seed="String(row.message.user_id ?? row.message.author_name)"
                                        :src="row.message.author_avatar_url ?? ''"
                                        size="xs"
                                        class="mt-0.5"
                                    />
                                </div>

                                <div class="flex min-w-0 max-w-[90%] flex-col sm:max-w-[70%]" :class="row.isMine ? 'items-end' : 'items-start'">
                                    <div v-if="!row.grouped" class="mb-0.5 flex flex-wrap items-center gap-1.5 text-xs text-ink-subtle">
                                        <span
                                            v-if="!row.isMine && (isGlobalActive || activeConversation?.type === 'group')"
                                            class="font-semibold text-ink"
                                        >
                                            {{ row.message.author_name }}
                                        </span>
                                        <span v-else-if="row.isMine" class="font-semibold text-ink">You</span>
                                        <span>{{ formatTime(row.message.created_at_iso) }}</span>
                                    </div>

                                    <div class="flex min-w-0 max-w-full items-start gap-1" :class="row.isMine ? 'flex-row-reverse' : 'flex-row'">
                                        <div
                                            class="min-w-0 max-w-full overflow-hidden rounded-2xl border px-3 py-2 text-base leading-normal"
                                            :class="
                                                row.isMine
                                                    ? 'border-accent-line bg-accent-soft text-ink'
                                                    : 'border-line bg-surface text-ink'
                                            "
                                        >
                                            <div v-if="row.message.reply_to" class="mb-1.5 rounded border-l-2 border-link bg-canvas-inset px-2 py-1 text-xs text-ink-muted">
                                                <span class="font-semibold text-ink">{{ row.message.reply_to.author_name }}:</span>
                                                {{ row.message.reply_to.excerpt }}
                                            </div>

                                            <!-- Message Images -->
                                            <div
                                                v-if="imageAttachments(row.message).length"
                                                class="grid gap-1.5"
                                                :class="[
                                                    imageAttachments(row.message).length > 1 ? 'grid-cols-2' : 'grid-cols-1',
                                                    row.message.body || nonImageAttachments(row.message).length ? 'mb-2' : '',
                                                ]"
                                            >
                                                <button
                                                    v-for="img in imageAttachments(row.message)"
                                                    :key="img.id"
                                                    type="button"
                                                    @click="previewAttachment = img"
                                                    class="block overflow-hidden rounded-lg border border-line bg-canvas text-left transition hover:opacity-95"
                                                >
                                                    <img
                                                        :src="imageThumbSrc(img)"
                                                        :alt="img.original_name"
                                                        loading="lazy"
                                                        decoding="async"
                                                        @error="markThumbFailed(img.id)"
                                                        class="max-h-64 w-full object-cover"
                                                    />
                                                </button>
                                            </div>

                                            <!-- Non-image Attachments -->
                                            <div
                                                v-if="nonImageAttachments(row.message).length"
                                                class="w-full min-w-0 max-w-full space-y-1.5"
                                                :class="row.message.body ? 'mb-2' : ''"
                                            >
                                                <div
                                                    v-for="att in nonImageAttachments(row.message)"
                                                    :key="att.id"
                                                    class="w-full min-w-0 max-w-full overflow-hidden rounded-lg border border-line bg-canvas sm:max-w-sm"
                                                >
                                                    <video
                                                        v-if="att.preview_kind === 'video' && att.preview_url"
                                                        :src="att.preview_url"
                                                        :poster="att.thumbnail_url || undefined"
                                                        controls
                                                        preload="metadata"
                                                        class="block max-h-80 w-full max-w-full bg-black object-contain"
                                                    />
                                                    <audio
                                                        v-else-if="att.preview_kind === 'audio' && att.preview_url"
                                                        :src="att.preview_url"
                                                        controls
                                                        preload="metadata"
                                                        class="block w-full min-w-0 max-w-full p-2 sm:w-64"
                                                    />
                                                    <button
                                                        v-else-if="canShowDocThumb(att)"
                                                        type="button"
                                                        @click="previewAttachment = att"
                                                        class="group relative block w-full overflow-hidden border-b border-line bg-white text-left"
                                                    >
                                                        <img
                                                            :src="att.thumbnail_url"
                                                            :alt="att.original_name"
                                                            loading="lazy"
                                                            decoding="async"
                                                            @error="markThumbFailed(att.id)"
                                                            class="mx-auto max-h-52 w-full object-contain object-top transition group-hover:opacity-95"
                                                        />
                                                        <span class="absolute right-2 bottom-2 rounded bg-black/65 px-1.5 py-0.5 text-[10px] font-medium text-white backdrop-blur-xs">
                                                            Preview
                                                        </span>
                                                    </button>

                                                    <div class="flex flex-wrap items-center justify-between gap-x-2.5 gap-y-1.5 px-2.5 py-2 sm:flex-nowrap">
                                                        <div class="flex min-w-0 flex-1 items-center gap-2">
                                                            <span
                                                                class="shrink-0 rounded border px-1.5 py-0.5 font-mono text-xs font-semibold uppercase"
                                                                :class="attachmentBadgeClass(att)"
                                                            >
                                                                {{ att.extension.slice(0, 5) }}
                                                            </span>
                                                            <div class="min-w-0">
                                                                <p class="truncate text-xs font-semibold text-ink" :title="att.original_name">
                                                                    {{ att.original_name }}
                                                                </p>
                                                                <p class="text-xs text-ink-subtle">{{ att.size_human }}</p>
                                                            </div>
                                                        </div>
                                                        <div class="flex shrink-0 items-center gap-1.5">
                                                            <button
                                                                v-if="canOpenModalPreview(att)"
                                                                type="button"
                                                                @click="previewAttachment = att"
                                                                class="rounded-md border border-line bg-surface px-2 py-0.5 text-xs font-medium text-ink hover:bg-btn-hover"
                                                            >
                                                                View
                                                            </button>
                                                            <a
                                                                :href="att.download_url"
                                                                download
                                                                class="rounded-md border border-line bg-surface px-2 py-0.5 text-xs font-medium text-ink hover:bg-btn-hover"
                                                            >
                                                                Download
                                                            </a>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Message Text / Edit -->
                                            <template v-if="editingMessageId !== row.message.id">
                                                <div v-if="row.message.body" class="whitespace-pre-wrap break-words">
                                                    {{ row.message.body }}
                                                    <span v-if="row.message.is_edited" class="ml-1 text-xs italic text-ink-subtle">(edited)</span>
                                                </div>
                                                <div v-else-if="row.message.is_edited" class="text-xs italic text-ink-subtle">
                                                    (edited)
                                                </div>
                                            </template>

                                            <form v-else @submit.prevent="saveEdit(row.message)" class="space-y-2">
                                                <textarea
                                                    v-model="editBody"
                                                    rows="2"
                                                    maxlength="2000"
                                                    :required="!row.message.attachments?.length"
                                                    class="w-60 max-w-full rounded-md border border-line bg-canvas px-2.5 py-1.5 text-base text-ink outline-none focus:border-link sm:w-80 sm:text-sm"
                                                />
                                                <div class="flex justify-end gap-1.5">
                                                    <button type="button" @click="cancelEdit" class="rounded-md border border-line bg-btn-bg px-2 py-1 text-sm font-medium text-ink">Cancel</button>
                                                    <button type="submit" :disabled="savingEdit" class="rounded-md bg-accent px-2.5 py-1 text-sm font-semibold text-on-accent hover:bg-accent-hover">Save</button>
                                                </div>
                                            </form>
                                        </div>

                                        <ActionMenu
                                            v-if="editingMessageId !== row.message.id"
                                            :items="messageActions(row)"
                                            label="Message actions"
                                            button-class="opacity-70 sm:opacity-0 sm:group-hover:opacity-100"
                                        />
                                    </div>

                                    <span
                                        v-if="row.isMine && row.message.id === lastMyMessageId && seenLabel"
                                        class="mt-0.5 text-xs text-ink-subtle"
                                    >
                                        {{ seenLabel }}
                                    </span>
                                </div>
                            </div>
                        </template>
                    </template>
                </div>

                <!-- Composer -->
                <form @submit.prevent="sendMessage" class="relative border-t border-line bg-canvas-inset p-2.5 sm:px-4">
                    <div
                        v-if="typingText"
                        class="pointer-events-none absolute bottom-full left-3 mb-1 rounded-md border border-line bg-surface px-2 py-0.5 text-xs italic text-ink-muted shadow-xs"
                    >
                        {{ typingText }}
                    </div>

                    <div v-if="replyingTo" class="mb-2 flex items-center justify-between gap-2 rounded-md border border-line bg-surface px-2.5 py-1 text-xs text-ink-muted">
                        <div class="min-w-0 truncate">
                            Replying to <strong class="text-ink">{{ replyingTo.author_name }}</strong>: {{ replyPreviewText(replyingTo) }}
                        </div>
                        <button type="button" @click="replyingTo = null" class="shrink-0 font-bold text-ink-subtle">&#10005;</button>
                    </div>

                    <!-- Staged Attachments Strip -->
                    <div v-if="pendingFiles.length" class="mb-2 space-y-1.5">
                        <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span :class="pendingExceedsRequestLimit ? 'font-semibold text-danger' : 'text-ink-subtle'">
                                {{ pendingFiles.length }} / {{ maxAttachmentsPerMessage }} files &middot; {{ formatBytes(pendingTotalBytes) }} total
                                <span v-if="maxUploadLabel"> (max {{ maxUploadLabel }} each<template v-if="maxRequestLabel">, {{ maxRequestLabel }} request</template>)</span>
                            </span>
                            <button
                                v-if="!sending && pendingFiles.length > 1"
                                type="button"
                                @click="clearPendingFilesForKey(activeKey)"
                                class="font-medium text-ink-subtle hover:text-danger"
                            >
                                Clear all
                            </button>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <div
                                v-for="item in pendingFiles"
                                :key="item.id"
                                class="flex max-w-[230px] items-center gap-2 rounded-md border border-line bg-surface p-1.5 pr-2"
                            >
                                <img
                                    v-if="item.isImage && item.previewUrl"
                                    :src="item.previewUrl"
                                    :alt="item.name"
                                    class="h-9 w-9 shrink-0 rounded object-cover"
                                />
                                <span
                                    v-else
                                    class="flex h-9 w-9 shrink-0 items-center justify-center rounded border border-line bg-canvas-inset font-mono text-xs font-semibold uppercase text-ink-muted"
                                >
                                    {{ (item.name.split('.').pop() || 'FILE').slice(0, 4) }}
                                </span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-xs font-medium text-ink">{{ item.name }}</p>
                                    <p class="text-xs text-ink-subtle">{{ formatBytes(item.size) }}</p>
                                </div>
                                <button
                                    type="button"
                                    :disabled="sending"
                                    @click="removePendingFile(item.id)"
                                    class="shrink-0 text-xs font-bold text-danger hover:opacity-80 disabled:opacity-40"
                                    aria-label="Remove attachment"
                                >
                                    &#10005;
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Upload Progress Bar -->
                    <div v-if="uploadProgress !== null" class="mb-2 space-y-1">
                        <div class="h-1.5 w-full overflow-hidden rounded-full bg-line">
                            <div
                                class="h-full bg-accent transition-all"
                                :class="uploadPhase === 'processing' ? 'animate-pulse' : ''"
                                :style="{ width: `${uploadProgress}%` }"
                            />
                        </div>
                        <div class="flex items-center justify-between gap-2 text-xs font-medium text-ink-muted">
                            <span>
                                {{ uploadPhase === 'processing' ? 'Saving on server…' : `Uploading ${uploadProgress}%` }}
                            </span>
                            <button
                                v-if="uploadPhase !== 'processing'"
                                type="button"
                                @click="cancelActiveUpload"
                                class="font-semibold text-danger hover:underline"
                            >
                                Cancel
                            </button>
                        </div>
                    </div>

                    <input
                        ref="fileInputEl"
                        type="file"
                        multiple
                        class="hidden"
                        @change="onFilePickerChange"
                    />

                    <div class="flex items-end gap-2">
                        <button
                            type="button"
                            :disabled="sending || pendingFiles.length >= maxAttachmentsPerMessage"
                            @click="fileInputEl?.click()"
                            class="inline-flex h-[2.375rem] w-[2.375rem] shrink-0 items-center justify-center rounded-md border border-line bg-btn-bg text-ink transition hover:bg-btn-hover disabled:opacity-45"
                            :title="`Attach files (max ${maxAttachmentsPerMessage}, up to ${maxUploadLabel} each)`"
                            aria-label="Attach files"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" />
                            </svg>
                        </button>

                        <textarea
                            ref="composerEl"
                            v-model="draft"
                            rows="1"
                            maxlength="2000"
                            :placeholder="isGlobalActive ? 'Message Global Chat…' : `Message ${activeConversation.display_name}…`"
                            @input="emitTypingWhisper"
                            @keydown="onComposerKeydown"
                            @paste="onComposerPaste"
                            class="max-h-32 min-h-[2.375rem] flex-1 resize-none rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none placeholder:text-ink-subtle/70 focus:border-link focus:ring-2 focus:ring-link/25"
                        />

                        <button
                            type="submit"
                            :disabled="!canSendComposer"
                            class="h-[2.375rem] shrink-0 rounded-md bg-accent px-4 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-45"
                        >
                            {{ sending ? '…' : 'Send' }}
                        </button>
                    </div>
                </form>
            </section>

            <!-- Desktop Right Info / Presence Panel -->
            <aside v-if="showInfoPanel" class="hidden min-h-0 flex-col border-l border-line bg-canvas-inset xl:flex">
                <div class="flex items-center justify-between border-b border-line px-3 py-2.5">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-ink-subtle">
                        {{ isGlobalActive ? `Online (${sortedOnlineUsers.length})` : (activeConversation.type === 'direct' ? 'Contact Info' : 'Group Info') }}
                    </h3>
                    <button type="button" @click="showInfoPanel = false" class="text-xs text-ink-subtle hover:text-ink">&#10005;</button>
                </div>

                <div class="flex-1 space-y-4 overflow-y-auto p-3">
                    <template v-if="isGlobalActive">
                        <p v-if="!sortedOnlineUsers.length" class="py-4 text-center text-xs text-ink-subtle">
                            {{ connectionState === 'connected' ? 'Syncing…' : 'Reverb offline' }}
                        </p>
                        <ul v-else class="space-y-1">
                            <li v-for="member in sortedOnlineUsers" :key="member.id" class="flex items-center justify-between gap-2 rounded-md px-2 py-1.5 hover:bg-surface-muted">
                                <div class="flex min-w-0 items-center gap-2">
                                    <div class="relative shrink-0">
                                        <UserAvatar :name="member.name" :seed="String(member.id)" :src="member.avatar_url ?? ''" size="xs" />
                                        <span class="absolute -bottom-0.5 -right-0.5 h-2 w-2 rounded-full bg-emerald-500 ring-2 ring-canvas-inset" />
                                    </div>
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-semibold text-ink">
                                            {{ member.name }}
                                            <span v-if="member.id === currentUser.id" class="font-normal text-ink-subtle">(you)</span>
                                        </p>
                                        <p class="truncate text-xs text-ink-subtle">{{ member.role_label }}</p>
                                    </div>
                                </div>
                                <button
                                    v-if="member.id !== currentUser.id"
                                    type="button"
                                    @click="startDirectChat(member.id)"
                                    class="shrink-0 rounded-md border border-line bg-surface px-2 py-0.5 text-xs font-medium text-ink hover:bg-btn-hover"
                                >
                                    Message
                                </button>
                            </li>
                        </ul>
                    </template>

                    <template v-else-if="activeConversation.type === 'direct'">
                        <div class="flex flex-col items-center rounded-md border border-line bg-surface p-4 text-center">
                            <UserAvatar :name="activeConversation.avatar_name" :seed="activeConversation.avatar_seed" :src="activeConversation.avatar_url ?? ''" size="md" />
                            <p class="mt-2.5 text-base font-semibold text-ink">{{ activeConversation.display_name }}</p>
                            <p class="font-mono text-xs text-ink-subtle">{{ activeConversation.subtitle }}</p>
                            <p v-if="activeConversation.other_user_role_label" class="mt-2 rounded-full border border-line bg-canvas-inset px-2.5 py-0.5 text-xs font-medium text-ink-muted">
                                {{ activeConversation.other_user_role_label }}
                            </p>
                        </div>
                    </template>

                    <template v-else>
                        <form v-if="activeConversation.can_manage" @submit.prevent="saveGroupName" class="space-y-2">
                            <label class="block text-xs font-semibold uppercase tracking-wide text-ink-subtle">Group name</label>
                            <div class="flex gap-1.5">
                                <input
                                    v-model="renameGroupInput"
                                    type="text"
                                    required
                                    maxlength="80"
                                    class="min-w-0 flex-1 rounded-md border border-line bg-canvas px-2.5 py-1.5 text-sm text-ink outline-none focus:border-link"
                                />
                                <button type="submit" :disabled="savingGroupName" class="shrink-0 rounded-md border border-line bg-btn-bg px-2.5 py-1.5 text-xs font-semibold text-ink hover:bg-btn-hover">
                                    Save
                                </button>
                            </div>
                        </form>

                        <div>
                            <p class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-ink-subtle">
                                Members ({{ activeConversation.participants?.length ?? 0 }})
                            </p>
                            <ul class="space-y-1">
                                <li v-for="member in activeConversation.participants" :key="member.id" class="flex items-center justify-between gap-2 rounded-md px-2 py-1.5 hover:bg-surface-muted">
                                    <div class="flex min-w-0 items-center gap-2">
                                        <div class="relative shrink-0">
                                            <UserAvatar :name="member.name" :seed="String(member.id)" :src="member.avatar_url ?? ''" size="xs" />
                                            <span
                                                v-if="onlineUserIds.has(Number(member.id))"
                                                class="absolute -bottom-0.5 -right-0.5 h-2 w-2 rounded-full bg-emerald-500 ring-2 ring-canvas-inset"
                                            />
                                        </div>
                                        <div class="min-w-0">
                                            <p class="truncate text-sm font-medium text-ink">
                                                {{ member.name }}
                                                <span v-if="member.id === currentUser.id" class="text-xs text-ink-subtle">(you)</span>
                                            </p>
                                            <p class="truncate font-mono text-xs text-ink-subtle">@{{ member.username }}</p>
                                        </div>
                                    </div>
                                    <button
                                        v-if="member.id !== currentUser.id"
                                        type="button"
                                        @click="startDirectChat(member.id)"
                                        class="shrink-0 rounded-md border border-line bg-surface px-2 py-0.5 text-xs font-medium text-ink hover:bg-btn-hover"
                                    >
                                        DM
                                    </button>
                                </li>
                            </ul>
                        </div>

                        <form v-if="activeConversation.can_manage && addableGroupUsers.length" @submit.prevent="addGroupMember" class="space-y-1.5 border-t border-line pt-3">
                            <label class="block text-xs font-semibold uppercase tracking-wide text-ink-subtle">Add member</label>
                            <div class="flex gap-1.5">
                                <select
                                    v-model="addMemberUserId"
                                    required
                                    class="min-w-0 flex-1 rounded-md border border-line bg-canvas px-2 py-1.5 text-sm text-ink outline-none focus:border-link"
                                >
                                    <option value="" disabled class="bg-surface text-ink">Choose…</option>
                                    <option v-for="person in addableGroupUsers" :key="person.id" :value="person.id" class="bg-surface text-ink">
                                        {{ person.name }}
                                    </option>
                                </select>
                                <button type="submit" :disabled="addingMember" class="shrink-0 rounded-md bg-accent px-2.5 py-1.5 text-xs font-semibold text-on-accent hover:bg-accent-hover">
                                    Add
                                </button>
                            </div>
                        </form>

                        <div class="border-t border-line pt-3">
                            <button
                                type="button"
                                @click="leaveGroupChat"
                                class="w-full rounded-md border border-danger-line bg-danger-soft px-3 py-1.5 text-sm font-semibold text-danger"
                            >
                                Leave group
                            </button>
                        </div>
                    </template>
                </div>
            </aside>
        </div>

        <!-- Mobile / Tablet Info Sheet (< xl) -->
        <div
            v-if="showInfoPanel"
            class="fixed inset-0 z-50 flex items-end bg-black/55 backdrop-blur-xs xl:hidden"
            @click.self="showInfoPanel = false"
        >
            <div class="max-h-[78dvh] w-full overflow-y-auto rounded-t-xl border-t border-line bg-surface px-4 pb-[calc(1rem+env(safe-area-inset-bottom))] pt-2.5 shadow-2xl">
                <div class="mx-auto mb-3 h-1 w-10 rounded-full bg-line" />
                <div class="mb-3 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-ink">
                        {{ isGlobalActive ? `Online (${sortedOnlineUsers.length})` : (activeConversation.type === 'direct' ? 'Contact Info' : 'Group Info') }}
                    </h3>
                    <button type="button" @click="showInfoPanel = false" class="text-sm text-ink-subtle">&#10005;</button>
                </div>

                <template v-if="isGlobalActive">
                    <p v-if="!sortedOnlineUsers.length" class="py-6 text-center text-sm text-ink-subtle">
                        {{ connectionState === 'connected' ? 'Syncing…' : 'Reverb offline.' }}
                    </p>
                    <ul v-else class="space-y-1.5">
                        <li v-for="member in sortedOnlineUsers" :key="member.id" class="flex items-center justify-between gap-2 rounded-md border border-line bg-canvas px-3 py-2">
                            <div class="flex min-w-0 items-center gap-2.5">
                                <UserAvatar :name="member.name" :seed="String(member.id)" :src="member.avatar_url ?? ''" size="xs" />
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium text-ink">{{ member.name }}</p>
                                    <p class="text-xs text-ink-subtle">{{ member.role_label }}</p>
                                </div>
                            </div>
                            <button
                                v-if="member.id !== currentUser.id"
                                type="button"
                                @click="startDirectChat(member.id)"
                                class="shrink-0 rounded-md border border-line bg-btn-bg px-2.5 py-1 text-xs font-semibold text-ink"
                            >
                                Message
                            </button>
                        </li>
                    </ul>
                </template>

                <template v-else-if="activeConversation.type === 'direct'">
                    <div class="flex flex-col items-center rounded-md border border-line bg-canvas p-4 text-center">
                        <UserAvatar :name="activeConversation.avatar_name" :seed="activeConversation.avatar_seed" :src="activeConversation.avatar_url ?? ''" size="md" />
                        <p class="mt-2.5 text-base font-semibold text-ink">{{ activeConversation.display_name }}</p>
                        <p class="font-mono text-xs text-ink-subtle">{{ activeConversation.subtitle }}</p>
                        <p v-if="activeConversation.other_user_role_label" class="mt-2 rounded-full border border-line bg-canvas-inset px-2.5 py-0.5 text-xs font-medium text-ink-muted">
                            {{ activeConversation.other_user_role_label }}
                        </p>
                    </div>
                </template>

                <template v-else>
                    <div class="space-y-4">
                        <form v-if="activeConversation.can_manage" @submit.prevent="saveGroupName" class="flex gap-2">
                            <input
                                v-model="renameGroupInput"
                                type="text"
                                required
                                maxlength="80"
                                class="min-w-0 flex-1 rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm"
                            />
                            <button type="submit" :disabled="savingGroupName" class="shrink-0 rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-semibold text-ink">
                                Save
                            </button>
                        </form>

                        <ul class="space-y-1.5">
                            <li v-for="member in activeConversation.participants" :key="member.id" class="flex items-center justify-between gap-2 rounded-md border border-line bg-canvas px-3 py-2">
                                <div class="flex min-w-0 items-center gap-2">
                                    <UserAvatar :name="member.name" :seed="String(member.id)" :src="member.avatar_url ?? ''" size="xs" />
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-medium text-ink">{{ member.name }}</p>
                                        <p class="truncate font-mono text-xs text-ink-subtle">@{{ member.username }}</p>
                                    </div>
                                </div>
                                <button
                                    v-if="member.id !== currentUser.id"
                                    type="button"
                                    @click="startDirectChat(member.id)"
                                    class="shrink-0 rounded-md border border-line bg-btn-bg px-2.5 py-1 text-xs font-semibold text-ink"
                                >
                                    DM
                                </button>
                            </li>
                        </ul>

                        <form v-if="activeConversation.can_manage && addableGroupUsers.length" @submit.prevent="addGroupMember" class="flex gap-2">
                            <select v-model="addMemberUserId" required class="min-w-0 flex-1 rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm">
                                <option value="" disabled class="bg-surface text-ink">Add member…</option>
                                <option v-for="person in addableGroupUsers" :key="person.id" :value="person.id" class="bg-surface text-ink">
                                    {{ person.name }}
                                </option>
                            </select>
                            <button type="submit" :disabled="addingMember" class="shrink-0 rounded-md bg-accent px-3 py-1.5 text-sm font-semibold text-on-accent">
                                Add
                            </button>
                        </form>

                        <button
                            type="button"
                            @click="leaveGroupChat"
                            class="w-full rounded-md border border-danger-line bg-danger-soft px-3 py-2 text-sm font-semibold text-danger"
                        >
                            Leave group
                        </button>
                    </div>
                </template>
            </div>
        </div>

        <!-- Attachment Lightbox Preview Modal -->
        <div
            v-if="previewAttachment"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-2 backdrop-blur-xs sm:p-4"
            @click.self="previewAttachment = null"
        >
            <div class="flex max-h-[94dvh] w-full max-w-5xl flex-col overflow-hidden rounded-lg border border-line bg-surface shadow-2xl">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas-inset px-3 py-2.5 sm:px-4">
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-ink">{{ previewAttachment.original_name }}</p>
                        <p class="truncate text-xs text-ink-subtle">
                            {{ previewAttachment.size_human }} &middot; {{ previewAttachment.mime_type }}
                            <template v-if="previewMeta?.total_pages">
                                &middot; {{ previewMeta.total_pages }} {{ previewMeta.total_pages === 1 ? 'page' : 'pages' }}
                            </template>
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center gap-1.5 sm:gap-2">
                        <a
                            v-if="previewMeta?.raw_pdf_url"
                            :href="previewMeta.raw_pdf_url"
                            target="_blank"
                            rel="noopener"
                            class="hidden rounded-md border border-line bg-btn-bg px-2.5 py-1.5 text-xs font-medium text-ink hover:bg-btn-hover sm:inline-flex"
                        >
                            Open raw PDF
                        </a>
                        <a
                            :href="previewAttachment.download_url"
                            download
                            class="rounded-md bg-accent px-3 py-1.5 text-xs font-semibold text-on-accent hover:bg-accent-hover sm:text-sm"
                        >
                            Download
                        </a>
                        <button
                            type="button"
                            @click="previewAttachment = null"
                            class="rounded-md border border-line bg-btn-bg px-2.5 py-1.5 text-xs font-medium text-ink hover:bg-btn-hover sm:px-3 sm:text-sm"
                        >
                            Close
                        </button>
                    </div>
                </div>

                <!-- Document Zoom / Text Controls -->
                <div
                    v-if="!previewLoading && !previewError && previewMeta?.mode === 'pages'"
                    class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-surface px-3 py-1.5 text-xs text-ink-muted sm:px-4"
                >
                    <div class="flex items-center gap-1.5">
                        <button
                            type="button"
                            @click="adjustPreviewZoom(-20)"
                            :disabled="previewZoom <= 60"
                            class="rounded border border-line bg-canvas px-2 py-0.5 font-semibold text-ink hover:bg-surface-muted disabled:opacity-40"
                        >
                            &minus;
                        </button>
                        <span class="min-w-[3.2rem] text-center font-mono text-ink">{{ previewZoom }}%</span>
                        <button
                            type="button"
                            @click="adjustPreviewZoom(20)"
                            :disabled="previewZoom >= 200"
                            class="rounded border border-line bg-canvas px-2 py-0.5 font-semibold text-ink hover:bg-surface-muted disabled:opacity-40"
                        >
                            +
                        </button>
                        <button
                            type="button"
                            @click="resetPreviewZoom"
                            class="ml-1 rounded border border-line bg-canvas px-2 py-0.5 text-ink hover:bg-surface-muted"
                        >
                            Fit width
                        </button>
                    </div>
                    <span v-if="previewMeta.truncated" class="text-amber-600 dark:text-amber-400">
                        Showing first {{ previewMeta.preview_pages }} of {{ previewMeta.total_pages }} pages — download for full file.
                    </span>
                    <span v-else class="font-mono">
                        {{ previewMeta.preview_pages }} / {{ previewMeta.total_pages }} {{ previewMeta.total_pages === 1 ? 'page' : 'pages' }}
                    </span>
                </div>
                <div
                    v-else-if="!previewLoading && !previewError && previewMeta?.mode === 'text'"
                    class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-surface px-3 py-1.5 text-xs text-ink-muted sm:px-4"
                >
                    <button
                        type="button"
                        @click="previewWrapText = !previewWrapText"
                        class="rounded border border-line bg-canvas px-2 py-0.5 font-medium text-ink hover:bg-surface-muted"
                    >
                        {{ previewWrapText ? 'Disable wrap' : 'Wrap lines' }}
                    </button>
                    <span v-if="previewMeta.truncated" class="text-amber-600 dark:text-amber-400">
                        Showing first 64 KB — download for full file.
                    </span>
                </div>

                <!-- Image View -->
                <div
                    v-if="previewAttachment.preview_kind === 'image'"
                    class="flex min-h-[240px] flex-1 items-center justify-center overflow-auto bg-canvas p-3 sm:p-4"
                >
                    <img
                        :src="previewAttachment.preview_url"
                        :alt="previewAttachment.original_name"
                        class="max-h-[78dvh] max-w-full rounded-md object-contain"
                    />
                </div>

                <!-- Video / Audio View -->
                <div
                    v-else-if="previewAttachment.preview_kind === 'video'"
                    class="flex min-h-[240px] flex-1 items-center justify-center overflow-auto bg-black p-2 sm:p-4"
                >
                    <video
                        :src="previewAttachment.preview_url"
                        :poster="previewAttachment.thumbnail_url || undefined"
                        controls
                        class="max-h-[78dvh] max-w-full"
                    />
                </div>
                <div
                    v-else-if="previewAttachment.preview_kind === 'audio'"
                    class="flex flex-1 items-center justify-center bg-canvas p-6"
                >
                    <audio :src="previewAttachment.preview_url" controls class="w-full max-w-md" />
                </div>

                <!-- Loading / Error -->
                <div
                    v-else-if="previewLoading"
                    class="flex min-h-[300px] flex-1 flex-col items-center justify-center gap-2 bg-canvas p-6 text-sm text-ink-muted"
                >
                    <span class="h-6 w-6 animate-spin rounded-full border-2 border-line border-t-link" />
                    <span>Rendering preview…</span>
                </div>
                <div
                    v-else-if="previewError"
                    class="flex min-h-[260px] flex-1 flex-col items-center justify-center gap-3 bg-canvas p-6 text-center text-sm text-ink-muted"
                >
                    <p>{{ previewError }}</p>
                    <a
                        :href="previewAttachment.download_url"
                        download
                        class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover"
                    >
                        Download file
                    </a>
                </div>

                <!-- Rendered PDF / Office Pages -->
                <div
                    v-else-if="previewMeta?.mode === 'pages'"
                    class="min-h-[320px] flex-1 overflow-auto bg-[#262a30] p-2 sm:p-4"
                >
                    <div
                        class="mx-auto space-y-3 transition-[width]"
                        :style="{
                            width: previewZoom === 100 ? '100%' : `${previewZoom}%`,
                            maxWidth: previewZoom === 100 ? '900px' : 'none',
                        }"
                    >
                        <div
                            v-for="pg in previewMeta.pages"
                            :key="pg.page"
                            class="relative overflow-hidden rounded bg-white shadow-lg"
                        >
                            <img
                                :src="pg.url"
                                :alt="`Page ${pg.page}`"
                                loading="lazy"
                                decoding="async"
                                class="block h-auto w-full"
                            />
                            <span class="pointer-events-none absolute right-2 bottom-2 rounded bg-black/60 px-1.5 py-0.5 font-mono text-[10px] text-white">
                                {{ pg.page }} / {{ previewMeta.total_pages }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Text / Code Preview -->
                <div
                    v-else-if="previewMeta?.mode === 'text'"
                    class="min-h-[260px] flex-1 overflow-auto bg-canvas p-3 sm:p-4"
                >
                    <pre
                        class="rounded-md border border-line bg-surface p-3 font-mono text-xs leading-relaxed text-ink sm:p-4 sm:text-sm"
                        :class="previewWrapText ? 'whitespace-pre-wrap break-words' : 'whitespace-pre overflow-x-auto'"
                    >{{ previewMeta.content }}</pre>
                </div>

                <!-- Fallback PDF iframe if pdftoppm unavailable -->
                <div
                    v-else-if="previewMeta?.mode === 'iframe' && previewMeta.raw_pdf_url"
                    class="flex-1 bg-canvas"
                >
                    <iframe
                        :src="`${previewMeta.raw_pdf_url}#view=FitH`"
                        class="block h-[78dvh] w-full border-0 bg-white"
                    />
                </div>

                <!-- Unsupported -->
                <div
                    v-else
                    class="flex min-h-[240px] flex-1 flex-col items-center justify-center gap-3 bg-canvas p-6 text-center text-sm text-ink-muted"
                >
                    <p>{{ previewMeta?.reason || 'Preview is unavailable for this file type.' }}</p>
                    <a
                        :href="previewAttachment.download_url"
                        download
                        class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover"
                    >
                        Download file
                    </a>
                </div>
            </div>
        </div>

        <!-- New Direct Message / New Group Modal -->
        <div
            v-if="showNewModal"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="showNewModal = false"
        >
            <div class="flex max-h-[90dvh] w-full max-w-md flex-col overflow-hidden rounded-md border border-line bg-surface shadow-xl">
                <div class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5">
                    <h3 class="text-base font-semibold text-ink">New conversation</h3>
                    <button type="button" @click="showNewModal = false" class="text-sm text-ink-subtle hover:text-ink">&#10005;</button>
                </div>

                <div class="flex border-b border-line bg-surface">
                    <button
                        type="button"
                        @click="newModalTab = 'direct'"
                        class="flex-1 border-b-2 px-4 py-2 text-sm font-semibold transition"
                        :class="newModalTab === 'direct' ? 'border-link text-link' : 'border-transparent text-ink-muted hover:text-ink'"
                    >
                        Direct message
                    </button>
                    <button
                        type="button"
                        @click="newModalTab = 'group'"
                        class="flex-1 border-b-2 px-4 py-2 text-sm font-semibold transition"
                        :class="newModalTab === 'group' ? 'border-link text-link' : 'border-transparent text-ink-muted hover:text-ink'"
                    >
                        Group chat
                    </button>
                </div>

                <div class="flex-1 space-y-3 overflow-y-auto p-4">
                    <div v-if="newModalTab === 'group'">
                        <label class="block text-sm font-semibold text-ink">Group name</label>
                        <input
                            v-model="groupName"
                            type="text"
                            maxlength="80"
                            placeholder="e.g. Weekend Plans"
                            class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                        />
                    </div>

                    <input
                        v-model="userSearch"
                        type="text"
                        placeholder="Search people…"
                        class="block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none placeholder:text-ink-subtle/70 focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                    />

                    <p v-if="!filteredDirectoryUsers.length" class="py-6 text-center text-sm text-ink-subtle">
                        No users found.
                    </p>

                    <ul v-else-if="newModalTab === 'direct'" class="divide-y divide-line overflow-hidden rounded-md border border-line">
                        <li v-for="person in filteredDirectoryUsers" :key="person.id">
                            <button
                                type="button"
                                :disabled="creatingConversation"
                                @click="startDirectChat(person.id)"
                                class="flex w-full items-center justify-between gap-2.5 px-3 py-2.5 text-left transition hover:bg-surface-muted/60 disabled:opacity-60"
                            >
                                <div class="flex min-w-0 items-center gap-2.5">
                                    <div class="relative shrink-0">
                                        <UserAvatar :name="person.name" :seed="String(person.id)" :src="person.avatar_url ?? ''" size="sm" />
                                        <span
                                            v-if="onlineUserIds.has(Number(person.id))"
                                            class="absolute -bottom-0.5 -right-0.5 h-2.5 w-2.5 rounded-full bg-emerald-500 ring-2 ring-surface"
                                        />
                                    </div>
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-semibold text-ink">{{ person.name }}</p>
                                        <p class="truncate font-mono text-xs text-ink-subtle">@{{ person.username }}</p>
                                    </div>
                                </div>
                                <span class="shrink-0 text-xs text-ink-subtle">{{ person.role_label }}</span>
                            </button>
                        </li>
                    </ul>

                    <ul v-else class="divide-y divide-line overflow-hidden rounded-md border border-line">
                        <li v-for="person in filteredDirectoryUsers" :key="person.id">
                            <label class="flex cursor-pointer items-center justify-between gap-2.5 px-3 py-2.5 transition hover:bg-surface-muted/60">
                                <div class="flex min-w-0 items-center gap-2.5">
                                    <input
                                        type="checkbox"
                                        :checked="selectedMemberIds.includes(Number(person.id))"
                                        @change="toggleMemberSelection(person.id)"
                                        class="rounded border-line text-accent focus:ring-accent"
                                    />
                                    <UserAvatar :name="person.name" :seed="String(person.id)" :src="person.avatar_url ?? ''" size="xs" />
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-semibold text-ink">{{ person.name }}</p>
                                        <p class="truncate font-mono text-xs text-ink-subtle">@{{ person.username }}</p>
                                    </div>
                                </div>
                                <span class="shrink-0 text-xs text-ink-subtle">{{ person.role_label }}</span>
                            </label>
                        </li>
                    </ul>
                </div>

                <div v-if="newModalTab === 'group'" class="flex items-center justify-between gap-2 border-t border-line bg-canvas-inset px-4 py-2.5">
                    <span class="text-xs text-ink-subtle">{{ selectedMemberIds.length }} selected</span>
                    <button
                        type="button"
                        :disabled="creatingConversation || !groupName.trim() || !selectedMemberIds.length"
                        @click="createGroupChat"
                        class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-50"
                    >
                        {{ creatingConversation ? 'Creating…' : 'Create group' }}
                    </button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
