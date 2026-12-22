<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import ActionMenu from '@/Components/ActionMenu.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useConfirm } from '@/composables/useConfirm';
import { useTheme } from '@/composables/useTheme';

const { confirm } = useConfirm();

const props = defineProps({
    isSuperAdmin: Boolean,
    isAdmin: Boolean,
    sessionsSupported: Boolean,
    sessions: Array,
    profile: Object,
    hubSettings: Object,
    storageSettings: Object,
    uploadSettings: Object,
    systemInfo: Object,
});

const activeTab = ref('profile');
const { themeMode, setTheme } = useTheme();

const profileForm = useForm({
    name: props.profile?.name ?? '',
});

const passwordForm = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const hubForm = useForm({
    app_name: props.hubSettings?.app_name ?? '',
    app_tagline: props.hubSettings?.app_tagline ?? '',
    hub_notice: props.hubSettings?.hub_notice ?? '',
    chat_topic: props.hubSettings?.chat_topic ?? '',
});

const storageForm = useForm({
    storage_root: props.storageSettings?.current_root ?? '',
    move_existing: false,
});

const uploadSettingsForm = useForm({
    max_upload_size_mb: props.uploadSettings?.max_upload_size_mb ?? 100,
    chat_max_upload_size_mb: props.uploadSettings?.chat_max_upload_size_mb ?? 50,
});

const resettingStorage = ref(false);
const movingStorageFiles = ref(false);

watch(
    () => props.storageSettings?.current_root,
    (newRoot) => {
        if (typeof newRoot === 'string') {
            storageForm.storage_root = newRoot;
        }
    }
);

watch(
    () => props.uploadSettings?.max_upload_size_mb,
    (val) => {
        if (typeof val === 'number') {
            uploadSettingsForm.max_upload_size_mb = val;
        }
    }
);

watch(
    () => props.uploadSettings?.chat_max_upload_size_mb,
    (val) => {
        if (typeof val === 'number') {
            uploadSettingsForm.chat_max_upload_size_mb = val;
        }
    }
);

const uploadPresets = [
    { label: '10 MB', mb: 10 },
    { label: '50 MB', mb: 50 },
    { label: '100 MB', mb: 100 },
    { label: '250 MB', mb: 250 },
    { label: '500 MB', mb: 500 },
    { label: '1 GB', mb: 1024 },
    { label: '5 GB', mb: 5120 },
    { label: '10 GB', mb: 10240 },
];

const chatUploadPresets = [
    { label: '10 MB', mb: 10 },
    { label: '25 MB', mb: 25 },
    { label: '50 MB', mb: 50 },
    { label: '100 MB', mb: 100 },
    { label: '250 MB', mb: 250 },
    { label: '500 MB', mb: 500 },
    { label: '1 GB', mb: 1024 },
];

const storageTargetPreview = computed(() => {
    const trimmed = String(storageForm.storage_root ?? '').trim().replace(/\/+$/, '');
    return trimmed || (props.storageSettings?.default_root ?? '');
});

const saveProfile = () => {
    profileForm.patch('/settings/profile', { preserveScroll: true });
};

const savePassword = () => {
    passwordForm.put('/settings/password', {
        preserveScroll: true,
        onSuccess: () => passwordForm.reset(),
        onError: () => passwordForm.reset('password', 'password_confirmation'),
    });
};

const saveHub = () => {
    hubForm.put('/settings/hub', { preserveScroll: true });
};

const saveUploadSettings = () => {
    uploadSettingsForm.put('/settings/uploads', { preserveScroll: true });
};

const saveStorage = async () => {
    if (
        storageForm.move_existing &&
        storageTargetPreview.value !== props.storageSettings?.current_root
    ) {
        const ok = await confirm({
            title: 'Change directory & move files?',
            message: `Save storage directory as "${storageTargetPreview.value}" and move existing files into it?`,
            confirmText: 'Save & move files',
            variant: 'warning',
        });
        if (!ok) return;
    } else if (
        storageTargetPreview.value &&
        storageTargetPreview.value !== props.storageSettings?.current_root
    ) {
        const ok = await confirm({
            title: 'Change storage directory?',
            message: `Save storage directory as "${storageTargetPreview.value}"? Existing files stay readable from their previous location.`,
            confirmText: 'Save directory',
            variant: 'warning',
        });
        if (!ok) return;
    }

    storageForm.put('/settings/storage', {
        preserveScroll: true,
        onSuccess: () => {
            storageForm.move_existing = false;
            if (typeof props.storageSettings?.current_root === 'string') {
                storageForm.storage_root = props.storageSettings.current_root;
            }
        },
    });
};

const resetStorageToDefault = async () => {
    if (!props.storageSettings?.default_root) return;
    const ok = await confirm({
        title: 'Reset storage directory?',
        message: `Reset storage directory to default (${props.storageSettings.default_root})? Existing files stay readable from their current location.`,
        confirmText: 'Reset to default',
        variant: 'warning',
    });
    if (!ok) return;

    resettingStorage.value = true;
    router.put(
        '/settings/storage',
        { storage_root: '', move_existing: false },
        {
            preserveScroll: true,
            onSuccess: () => {
                storageForm.move_existing = false;
                if (typeof props.storageSettings?.default_root === 'string') {
                    storageForm.storage_root = props.storageSettings.default_root;
                }
            },
            onFinish: () => {
                resettingStorage.value = false;
            },
        }
    );
};

const moveExistingFiles = async () => {
    const count = props.storageSettings?.files_outside_current ?? 0;
    const dest = props.storageSettings?.current_root ?? '';
    if (!count || !dest) return;

    const ok = await confirm({
        title: 'Move existing files?',
        message: `Move ${count} file(s) from their previous directory into "${dest}"?`,
        confirmText: 'Move files',
        variant: 'warning',
    });
    if (!ok) return;

    movingStorageFiles.value = true;
    router.post(
        '/settings/storage/move',
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                movingStorageFiles.value = false;
            },
        }
    );
};

const revokeSession = async (session) => {
    const ok = await confirm({
        title: 'Sign out session?',
        message: `Sign out session on ${session.device} (${session.ip_address})?`,
        confirmText: 'Sign out session',
        variant: 'warning',
    });
    if (!ok) return;
    router.delete(`/settings/sessions/${session.id}`, { preserveScroll: true });
};

const revokeOtherSessions = async () => {
    const ok = await confirm({
        title: 'Sign out all other devices?',
        message: 'Sign out all other devices? Your current session stays signed in.',
        confirmText: 'Sign out others',
        variant: 'warning',
    });
    if (!ok) return;
    router.post('/settings/sessions/revoke-others', {}, { preserveScroll: true });
};

const sessionActions = (session) => [
    {
        label: 'Revoke session',
        danger: true,
        disabled: session.is_current,
        onClick: () => revokeSession(session),
    },
];

const tabs = [
    { id: 'profile', label: 'Public profile' },
    { id: 'appearance', label: 'Appearance' },
    { id: 'security', label: 'Password & sessions' },
    ...(props.isSuperAdmin ? [{ id: 'hub', label: 'Hub administration' }] : []),
];
</script>

<template>
    <AppLayout title="Settings">
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-[220px_1fr]">
            <!-- Sidebar Tabs (wrapped pills on mobile) -->
            <aside>
                <nav class="flex flex-wrap gap-1 lg:flex-col" aria-label="Settings sections">
                    <button
                        v-for="tab in tabs"
                        :key="tab.id"
                        type="button"
                        @click="activeTab = tab.id"
                        class="relative shrink-0 rounded-md px-3 py-1.5 text-left text-sm transition"
                        :class="
                            activeTab === tab.id
                                ? 'bg-surface-muted font-semibold text-ink lg:before:absolute lg:before:inset-y-1.5 lg:before:-left-1 lg:before:w-1 lg:before:rounded-full lg:before:bg-link'
                                : 'text-ink-muted hover:bg-surface-muted/60 hover:text-ink'
                        "
                    >
                        {{ tab.label }}
                    </button>
                </nav>
            </aside>

            <!-- Active Section -->
            <div class="min-w-0 space-y-4">
                <!-- Profile Tab -->
                <section v-if="activeTab === 'profile'" class="overflow-hidden rounded-md border border-line bg-surface">
                    <div class="border-b border-line bg-canvas-inset px-4 py-2.5">
                        <h2 class="text-base font-semibold text-ink">Public profile</h2>
                    </div>

                    <form @submit.prevent="saveProfile" class="space-y-4 p-4">
                        <div class="max-w-md">
                            <label class="block text-sm font-semibold text-ink">Display name</label>
                            <input
                                v-model="profileForm.name"
                                type="text"
                                required
                                maxlength="120"
                                class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                            />
                            <p v-if="profileForm.errors.name" class="mt-1 text-xs text-danger">{{ profileForm.errors.name }}</p>
                            <p class="mt-1 text-xs text-ink-subtle">Shown in Forum threads, Global Chat, and Drive history.</p>
                        </div>

                        <div class="grid max-w-md grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="block text-sm font-semibold text-ink">Username</label>
                                <p class="mt-1 rounded-md border border-line bg-canvas-inset px-3 py-1.5 font-mono text-sm text-ink-muted">
                                    @{{ profile.username }}
                                </p>
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-ink">Role</label>
                                <p class="mt-1 rounded-md border border-line bg-canvas-inset px-3 py-1.5 text-sm font-medium text-ink-muted">
                                    {{ profile.role_label }}
                                </p>
                            </div>
                        </div>

                        <div class="max-w-xl">
                            <p class="text-sm font-semibold text-ink">Granted permissions</p>
                            <div class="mt-1.5 flex flex-wrap gap-1.5">
                                <span
                                    v-for="perm in profile.permissions"
                                    :key="perm"
                                    class="rounded-full border border-line bg-canvas-inset px-2.5 py-0.5 font-mono text-xs text-ink-muted"
                                >
                                    {{ perm }}
                                </span>
                                <span v-if="!profile.permissions?.length" class="text-sm text-ink-subtle">None</span>
                            </div>
                        </div>

                        <div class="border-t border-line pt-3">
                            <button
                                type="submit"
                                :disabled="profileForm.processing"
                                class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
                            >
                                {{ profileForm.processing ? 'Saving…' : 'Update profile' }}
                            </button>
                        </div>
                    </form>
                </section>

                <!-- Appearance Tab -->
                <section v-if="activeTab === 'appearance'" class="overflow-hidden rounded-md border border-line bg-surface">
                    <div class="border-b border-line bg-canvas-inset px-4 py-2.5">
                        <h2 class="text-base font-semibold text-ink">Theme preferences</h2>
                    </div>

                    <div class="p-4">
                        <p class="mb-3 text-sm text-ink-muted">Choose how this hub renders on this device.</p>

                        <div class="grid max-w-xl grid-cols-1 gap-3 sm:grid-cols-3">
                            <button
                                v-for="option in [
                                    { id: 'light', title: 'Light default', desc: 'GitHub Light', preview: 'bg-white border-[#D0D7DE]', bar: 'bg-[#F6F8FA]' },
                                    { id: 'dark', title: 'Dark default', desc: 'GitHub Dark', preview: 'bg-[#0D1117] border-[#30363D]', bar: 'bg-[#161B22]' },
                                    { id: 'system', title: 'Sync with system', desc: 'Auto OS match', preview: 'bg-gradient-to-br from-white to-[#0D1117] border-line', bar: 'bg-surface-muted' },
                                ]"
                                :key="option.id"
                                type="button"
                                @click="setTheme(option.id)"
                                class="overflow-hidden rounded-md border text-left transition"
                                :class="
                                    themeMode === option.id
                                        ? 'border-link ring-2 ring-link/30'
                                        : 'border-line hover:border-ink-subtle'
                                "
                            >
                                <div class="h-14 border-b" :class="option.preview">
                                    <div class="h-3.5 border-b border-line/50" :class="option.bar" />
                                </div>
                                <div class="bg-surface px-3 py-2">
                                    <p class="text-sm font-semibold text-ink">{{ option.title }}</p>
                                    <p class="text-xs text-ink-subtle">{{ option.desc }}</p>
                                </div>
                            </button>
                        </div>
                    </div>
                </section>

                <!-- Security & Sessions Tab -->
                <template v-if="activeTab === 'security'">
                    <section class="overflow-hidden rounded-md border border-line bg-surface">
                        <div class="border-b border-line bg-canvas-inset px-4 py-2.5">
                            <h2 class="text-base font-semibold text-ink">Change password</h2>
                        </div>

                        <form @submit.prevent="savePassword" class="max-w-md space-y-3 p-4">
                            <div>
                                <label class="block text-sm font-semibold text-ink">Current password</label>
                                <input
                                    v-model="passwordForm.current_password"
                                    type="password"
                                    required
                                    autocomplete="current-password"
                                    class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                                />
                                <p v-if="passwordForm.errors.current_password" class="mt-1 text-xs text-danger">{{ passwordForm.errors.current_password }}</p>
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-ink">New password (min 8 chars)</label>
                                <input
                                    v-model="passwordForm.password"
                                    type="password"
                                    required
                                    autocomplete="new-password"
                                    class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                                />
                                <p v-if="passwordForm.errors.password" class="mt-1 text-xs text-danger">{{ passwordForm.errors.password }}</p>
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-ink">Confirm new password</label>
                                <input
                                    v-model="passwordForm.password_confirmation"
                                    type="password"
                                    required
                                    autocomplete="new-password"
                                    class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                                />
                            </div>
                            <button
                                type="submit"
                                :disabled="passwordForm.processing"
                                class="rounded-md border border-line bg-btn-bg px-3.5 py-1.5 text-sm font-semibold text-ink hover:bg-btn-hover disabled:opacity-60"
                            >
                                {{ passwordForm.processing ? 'Updating…' : 'Update password' }}
                            </button>
                        </form>
                    </section>

                    <section class="overflow-hidden rounded-md border border-line bg-surface">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas-inset px-4 py-2.5">
                            <h2 class="text-base font-semibold text-ink">Active sessions</h2>
                            <button
                                v-if="sessionsSupported && sessions.length > 1"
                                type="button"
                                @click="revokeOtherSessions"
                                class="rounded-md border border-danger-line bg-danger-soft px-3 py-1 text-sm font-semibold text-danger"
                            >
                                Sign out other devices
                            </button>
                        </div>

                        <div v-if="!sessionsSupported" class="p-4 text-sm text-ink-subtle">
                            Session tracking requires <code>SESSION_DRIVER=database</code>.
                        </div>

                        <template v-else>
                            <!-- Mobile Stacked Cards -->
                            <ul class="divide-y divide-line md:hidden">
                                <li v-for="session in sessions" :key="session.id" class="px-3.5 py-3">
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="flex min-w-0 flex-wrap items-center gap-2">
                                            <span class="text-sm font-semibold text-ink">{{ session.device }}</span>
                                            <span
                                                v-if="session.is_current"
                                                class="rounded-full border border-accent-line bg-accent-soft px-2 py-0.5 text-xs font-semibold leading-none text-accent-ink"
                                            >
                                                Current
                                            </span>
                                        </div>
                                        <ActionMenu :items="sessionActions(session)" label="Session actions" class="-mr-1 shrink-0" />
                                    </div>
                                    <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-ink-subtle">
                                        <span class="font-mono text-ink-muted">{{ session.ip_address }}</span>
                                        <span class="whitespace-nowrap" :title="session.last_active_full">Active {{ session.last_active_human }}</span>
                                    </div>
                                </li>
                            </ul>

                            <!-- Desktop Wrapped Table -->
                            <div class="hidden overflow-x-auto md:block">
                                <table class="min-w-[560px] w-full divide-y divide-line text-left text-sm">
                                    <thead class="bg-canvas-inset/60 text-xs font-semibold uppercase tracking-wide text-ink-subtle">
                                        <tr>
                                            <th class="px-4 py-2.5">Device</th>
                                            <th class="px-4 py-2.5">IP Address</th>
                                            <th class="px-4 py-2.5">Last active</th>
                                            <th class="w-16 px-3 py-2.5 text-right">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-line">
                                        <tr v-for="session in sessions" :key="session.id" class="hover:bg-surface-muted/40">
                                            <td class="px-4 py-2.5">
                                                <div class="flex items-center gap-2">
                                                    <span class="font-semibold text-ink">{{ session.device }}</span>
                                                    <span
                                                        v-if="session.is_current"
                                                        class="rounded-full border border-accent-line bg-accent-soft px-2 py-0.5 text-xs font-semibold leading-none text-accent-ink"
                                                    >
                                                        Current
                                                    </span>
                                                </div>
                                            </td>
                                            <td class="whitespace-nowrap px-4 py-2.5 font-mono text-ink-muted">{{ session.ip_address }}</td>
                                            <td class="whitespace-nowrap px-4 py-2.5 text-ink-subtle" :title="session.last_active_full">{{ session.last_active_human }}</td>
                                            <td class="px-3 py-2.5 text-right">
                                                <ActionMenu :items="sessionActions(session)" label="Session actions" />
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </template>
                    </section>
                </template>

                <!-- Hub Admin Tab (Super Admin only) -->
                <template v-if="activeTab === 'hub' && isSuperAdmin">
                    <section class="overflow-hidden rounded-md border border-line bg-surface">
                        <div class="border-b border-line bg-canvas-inset px-4 py-2.5">
                            <h2 class="text-base font-semibold text-ink">Hub configuration</h2>
                        </div>

                        <form @submit.prevent="saveHub" class="max-w-xl space-y-3.5 p-4">
                            <div>
                                <label class="block text-sm font-semibold text-ink">Hub name</label>
                                <input v-model="hubForm.app_name" type="text" required maxlength="60" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                                <p v-if="hubForm.errors.app_name" class="mt-1 text-xs text-danger">{{ hubForm.errors.app_name }}</p>
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-ink">Subtitle / Tagline</label>
                                <input v-model="hubForm.app_tagline" type="text" maxlength="100" placeholder="Private Tailnet Hub" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-ink">Global notice banner <span class="font-normal text-ink-subtle">(optional)</span></label>
                                <input v-model="hubForm.hub_notice" type="text" maxlength="240" placeholder="e.g. Scheduled reboot Sunday at 11 PM" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                            </div>
                            <div>
                                <label class="block text-sm font-semibold text-ink">Global Chat room topic <span class="font-normal text-ink-subtle">(optional)</span></label>
                                <input v-model="hubForm.chat_topic" type="text" maxlength="180" placeholder="Shown above the live chat stream" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                            </div>

                            <div class="flex flex-wrap items-center gap-2 border-t border-line pt-3">
                                <button
                                    type="submit"
                                    :disabled="hubForm.processing"
                                    class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
                                >
                                    {{ hubForm.processing ? 'Saving…' : 'Save hub settings' }}
                                </button>
                                <Link href="/admin/ip-control" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover">
                                    IP Control ({{ hubSettings.ip_mode }})
                                </Link>
                                <Link href="/admin/users" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover">
                                    Manage Users
                                </Link>
                            </div>
                        </form>
                    </section>

                    <!-- Storage Directory Card -->
                    <section v-if="storageSettings" class="overflow-hidden rounded-md border border-line bg-surface">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas-inset px-4 py-2.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="text-base font-semibold text-ink">Storage directory</h2>
                                <span
                                    class="rounded-full border px-2 py-0.5 text-xs font-semibold leading-none"
                                    :class="
                                        storageSettings.is_custom
                                            ? 'border-link/40 bg-link/10 text-link'
                                            : 'border-line bg-surface text-ink-muted'
                                    "
                                >
                                    {{ storageSettings.is_custom ? 'Custom' : 'Default' }}
                                </span>
                            </div>
                            <span
                                class="rounded-full border px-2 py-0.5 text-xs font-semibold leading-none"
                                :class="
                                    storageSettings.is_writable
                                        ? 'border-accent-line bg-accent-soft text-accent-ink'
                                        : 'border-danger-line bg-danger-soft text-danger'
                                "
                            >
                                {{ storageSettings.is_writable ? 'Writable' : 'Not writable' }}
                            </span>
                        </div>

                        <div class="space-y-4 p-4">
                            <!-- Current Status Summary -->
                            <div class="grid max-w-2xl grid-cols-1 gap-3 rounded-md border border-line bg-canvas-inset/60 p-3 text-xs sm:grid-cols-2">
                                <div class="min-w-0 sm:col-span-2">
                                    <p class="font-semibold uppercase tracking-wide text-ink-subtle">Active subfolders</p>
                                    <p class="mt-1 break-all font-mono text-ink-muted">Drive: {{ storageSettings.drive_dir }}</p>
                                    <p class="mt-0.5 break-all font-mono text-ink-muted">Chat: {{ storageSettings.chat_dir }}</p>
                                </div>
                                <div>
                                    <p class="font-semibold uppercase tracking-wide text-ink-subtle">Disk space</p>
                                    <p class="mt-1 font-mono text-ink">
                                        <template v-if="storageSettings.free_space_human && storageSettings.total_space_human">
                                            {{ storageSettings.free_space_human }} free / {{ storageSettings.total_space_human }}
                                        </template>
                                        <template v-else-if="storageSettings.free_space_human">
                                            {{ storageSettings.free_space_human }} free
                                        </template>
                                        <template v-else>Unavailable</template>
                                    </p>
                                </div>
                                <div>
                                    <p class="font-semibold uppercase tracking-wide text-ink-subtle">Tracked files</p>
                                    <p class="mt-1 text-ink">
                                        {{ storageSettings.drive_files_count }} Drive &middot; {{ storageSettings.chat_attachments_count }} Chat
                                    </p>
                                </div>
                            </div>

                            <!-- Existing files notice -->
                            <div
                                v-if="storageSettings.files_outside_current > 0"
                                class="flex max-w-2xl flex-wrap items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/60 dark:text-amber-300"
                            >
                                <span>
                                    <strong>{{ storageSettings.files_outside_current }}</strong> existing file(s) are still stored in a previous directory (they remain readable).
                                </span>
                                <button
                                    type="button"
                                    :disabled="movingStorageFiles || storageForm.processing"
                                    @click="moveExistingFiles"
                                    class="shrink-0 rounded-md border border-amber-300 bg-white px-2.5 py-1 font-semibold text-amber-900 hover:bg-amber-100 disabled:opacity-60 dark:border-amber-700 dark:bg-amber-900/50 dark:text-amber-100 dark:hover:bg-amber-900"
                                >
                                    {{ movingStorageFiles ? 'Moving…' : `Move ${storageSettings.files_outside_current} file(s) here` }}
                                </button>
                            </div>

                            <form @submit.prevent="saveStorage" class="max-w-2xl space-y-3.5">
                                <div>
                                    <label class="block text-sm font-semibold text-ink">Base storage directory</label>
                                    <input
                                        v-model="storageForm.storage_root"
                                        type="text"
                                        maxlength="450"
                                        :placeholder="storageSettings.default_root"
                                        class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 font-mono text-base text-ink outline-none placeholder:text-ink-subtle/70 focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                                    />
                                    <p v-if="storageForm.errors.storage_root" class="mt-1 text-xs text-danger">
                                        {{ storageForm.errors.storage_root }}
                                    </p>
                                    <p class="mt-1 text-xs text-ink-subtle">
                                        Absolute Linux path outside <code>public/</code> and system directories (e.g. <code>/mnt/storage/gog-files</code>). Subfolders <code>/drive</code> and <code>/chat</code> are created and write-tested automatically.
                                    </p>
                                    <p class="mt-1 break-all font-mono text-xs text-ink-subtle">
                                        Default: {{ storageSettings.default_root }}
                                    </p>
                                </div>

                                <label class="flex cursor-pointer items-start gap-2 text-sm text-ink">
                                    <input
                                        v-model="storageForm.move_existing"
                                        type="checkbox"
                                        class="mt-0.5 rounded border-line text-accent focus:ring-accent"
                                    />
                                    <span>
                                        Move existing Drive files and Chat attachments to this directory
                                        <span class="block text-xs text-ink-subtle">
                                            If unchecked, older files stay readable from their original folder and only new uploads use the new path.
                                        </span>
                                    </span>
                                </label>

                                <div class="flex flex-wrap items-center gap-2 border-t border-line pt-3">
                                    <button
                                        type="submit"
                                        :disabled="storageForm.processing || resettingStorage || movingStorageFiles"
                                        class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
                                    >
                                        {{ storageForm.processing ? 'Saving…' : 'Save directory' }}
                                    </button>
                                    <button
                                        v-if="storageSettings.is_custom"
                                        type="button"
                                        :disabled="storageForm.processing || resettingStorage || movingStorageFiles"
                                        @click="resetStorageToDefault"
                                        class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover disabled:opacity-60"
                                    >
                                        {{ resettingStorage ? 'Resetting…' : 'Reset to default' }}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </section>

                    <!-- Max Upload Size Card -->
                    <section v-if="uploadSettings" class="overflow-hidden rounded-md border border-line bg-surface">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-canvas-inset px-4 py-2.5">
                            <h2 class="text-base font-semibold text-ink">File uploads</h2>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span
                                    class="rounded-full border px-2 py-0.5 text-xs font-semibold leading-none"
                                    :class="
                                        uploadSettings.is_capped_by_php
                                            ? 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/60 dark:text-amber-300'
                                            : 'border-accent-line bg-accent-soft text-accent-ink'
                                    "
                                >
                                    Drive: {{ uploadSettings.effective_label }}
                                </span>
                                <span
                                    class="rounded-full border px-2 py-0.5 text-xs font-semibold leading-none"
                                    :class="
                                        uploadSettings.chat_is_capped_by_php
                                            ? 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/60 dark:text-amber-300'
                                            : 'border-accent-line bg-accent-soft text-accent-ink'
                                    "
                                >
                                    Chat: {{ uploadSettings.chat_effective_label }}
                                </span>
                            </div>
                        </div>

                        <div class="space-y-4 p-4">
                            <div class="grid max-w-2xl grid-cols-2 gap-3 rounded-md border border-line bg-canvas-inset/60 p-3 text-xs sm:grid-cols-3">
                                <div>
                                    <p class="font-semibold uppercase tracking-wide text-ink-subtle">PHP upload_max</p>
                                    <p class="mt-1 font-mono text-ink">{{ uploadSettings.php_upload_max }}</p>
                                </div>
                                <div>
                                    <p class="font-semibold uppercase tracking-wide text-ink-subtle">PHP post_max</p>
                                    <p class="mt-1 font-mono text-ink">{{ uploadSettings.php_post_max }}</p>
                                </div>
                                <div>
                                    <p class="font-semibold uppercase tracking-wide text-ink-subtle">PHP memory</p>
                                    <p class="mt-1 font-mono text-ink">{{ uploadSettings.php_memory_limit }}</p>
                                </div>
                                <div class="col-span-2 sm:col-span-3">
                                    <p class="font-semibold uppercase tracking-wide text-ink-subtle">Active php.ini</p>
                                    <p class="mt-0.5 break-all font-mono text-ink-muted">{{ uploadSettings.php_ini_path }}</p>
                                </div>
                            </div>

                            <div
                                v-if="uploadSettings.is_capped_by_php || uploadSettings.chat_is_capped_by_php"
                                class="max-w-2xl rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/60 dark:text-amber-300"
                            >
                                <span v-if="uploadSettings.is_capped_by_php">
                                    Drive limit ({{ uploadSettings.max_upload_size_mb }} MB) is capped at <strong>{{ uploadSettings.effective_label }}</strong>.
                                </span>
                                <span v-if="uploadSettings.chat_is_capped_by_php">
                                    Chat limit ({{ uploadSettings.chat_max_upload_size_mb }} MB) is capped at <strong>{{ uploadSettings.chat_effective_label }}</strong>.
                                </span>
                                Raise <code class="font-mono">upload_max_filesize</code> and <code class="font-mono">post_max_size</code> in <code class="font-mono">php.ini</code> (and Nginx <code class="font-mono">client_max_body_size</code> on Mint) to unlock higher limits.
                            </div>

                            <form @submit.prevent="saveUploadSettings" class="max-w-xl space-y-3.5">
                                <div>
                                    <label class="block text-sm font-semibold text-ink">Max Drive upload size (MB per file)</label>
                                    <input
                                        v-model.number="uploadSettingsForm.max_upload_size_mb"
                                        type="number"
                                        required
                                        :min="uploadSettings.min_mb"
                                        :max="uploadSettings.max_mb"
                                        class="mt-1 block w-full max-w-[200px] rounded-md border border-line bg-canvas px-3 py-1.5 font-mono text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                                    />
                                    <p v-if="uploadSettingsForm.errors.max_upload_size_mb" class="mt-1 text-xs text-danger">
                                        {{ uploadSettingsForm.errors.max_upload_size_mb }}
                                    </p>
                                    <div class="mt-2 flex flex-wrap gap-1.5">
                                        <button
                                            v-for="preset in uploadPresets"
                                            :key="preset.mb"
                                            type="button"
                                            @click="uploadSettingsForm.max_upload_size_mb = preset.mb"
                                            class="rounded-full border px-2.5 py-0.5 text-xs font-medium transition"
                                            :class="
                                                Number(uploadSettingsForm.max_upload_size_mb) === preset.mb
                                                    ? 'border-accent-line bg-accent-soft text-accent-ink'
                                                    : 'border-line bg-canvas text-ink-muted hover:bg-surface-muted hover:text-ink'
                                            "
                                        >
                                            {{ preset.label }}
                                        </button>
                                    </div>
                                    <p class="mt-1.5 text-xs text-ink-subtle">
                                        Accepts {{ uploadSettings.min_mb }} MB to {{ uploadSettings.max_mb }} MB (50 GB). Enforced on Drive uploads and the drag-and-drop queue.
                                    </p>
                                </div>

                                <div class="border-t border-line pt-3.5">
                                    <label class="block text-sm font-semibold text-ink">Max Chat upload size (MB per file)</label>
                                    <input
                                        v-model.number="uploadSettingsForm.chat_max_upload_size_mb"
                                        type="number"
                                        required
                                        :min="uploadSettings.min_mb"
                                        :max="uploadSettings.max_mb"
                                        class="mt-1 block w-full max-w-[200px] rounded-md border border-line bg-canvas px-3 py-1.5 font-mono text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                                    />
                                    <p v-if="uploadSettingsForm.errors.chat_max_upload_size_mb" class="mt-1 text-xs text-danger">
                                        {{ uploadSettingsForm.errors.chat_max_upload_size_mb }}
                                    </p>
                                    <div class="mt-2 flex flex-wrap gap-1.5">
                                        <button
                                            v-for="preset in chatUploadPresets"
                                            :key="preset.mb"
                                            type="button"
                                            @click="uploadSettingsForm.chat_max_upload_size_mb = preset.mb"
                                            class="rounded-full border px-2.5 py-0.5 text-xs font-medium transition"
                                            :class="
                                                Number(uploadSettingsForm.chat_max_upload_size_mb) === preset.mb
                                                    ? 'border-accent-line bg-accent-soft text-accent-ink'
                                                    : 'border-line bg-canvas text-ink-muted hover:bg-surface-muted hover:text-ink'
                                            "
                                        >
                                            {{ preset.label }}
                                        </button>
                                    </div>
                                    <p class="mt-1.5 text-xs text-ink-subtle">
                                        Separate ceiling for Chat attachments (up to 5 files per message; combined payload is still bounded by PHP <code class="font-mono">post_max_size</code>).
                                    </p>
                                </div>

                                <div class="border-t border-line pt-3">
                                    <button
                                        type="submit"
                                        :disabled="uploadSettingsForm.processing"
                                        class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
                                    >
                                        {{ uploadSettingsForm.processing ? 'Saving…' : 'Save upload limits' }}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </section>

                    <section class="overflow-hidden rounded-md border border-line bg-surface">
                        <div class="border-b border-line bg-canvas-inset px-4 py-2.5">
                            <h2 class="text-base font-semibold text-ink">System diagnostics</h2>
                        </div>

                        <!-- Mobile Stacked List -->
                        <dl class="divide-y divide-line text-sm md:hidden">
                            <div class="flex items-center justify-between gap-3 px-4 py-2.5">
                                <dt class="text-ink-muted">Environment</dt>
                                <dd class="truncate font-mono text-ink">{{ systemInfo.environment }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-3 px-4 py-2.5">
                                <dt class="text-ink-muted">PHP / Laravel</dt>
                                <dd class="truncate font-mono text-ink">{{ systemInfo.php_version }} / {{ systemInfo.laravel_version }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-3 px-4 py-2.5">
                                <dt class="text-ink-muted">Broadcast Driver</dt>
                                <dd class="truncate font-mono text-ink">{{ systemInfo.broadcast_driver }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-3 px-4 py-2.5">
                                <dt class="text-ink-muted">Session Driver</dt>
                                <dd class="truncate font-mono text-ink">{{ systemInfo.session_driver }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-3 px-4 py-2.5">
                                <dt class="text-ink-muted">Detected IP</dt>
                                <dd class="truncate font-mono text-ink">{{ systemInfo.client_ip }}</dd>
                            </div>
                            <div v-if="systemInfo.thumbnail_engines" class="px-4 py-2.5">
                                <dt class="text-ink-muted">Thumbnail engines</dt>
                                <dd class="mt-1.5 flex flex-wrap gap-1.5">
                                    <span
                                        v-for="(enabled, name) in systemInfo.thumbnail_engines"
                                        :key="name"
                                        class="rounded-full border px-2 py-0.5 font-mono text-[11px] font-medium uppercase"
                                        :class="
                                            enabled
                                                ? 'border-accent-line bg-accent-soft text-accent-ink'
                                                : 'border-line bg-canvas-inset text-ink-subtle line-through opacity-70'
                                        "
                                    >
                                        {{ name }}
                                    </span>
                                </dd>
                            </div>
                        </dl>

                        <!-- Desktop Wrapped Table -->
                        <div class="hidden overflow-x-auto md:block">
                            <table class="min-w-[420px] w-full divide-y divide-line text-left text-sm">
                                <tbody class="divide-y divide-line">
                                    <tr><th class="w-44 bg-canvas-inset/50 px-4 py-2.5 font-medium text-ink-muted">Environment</th><td class="px-4 py-2.5 font-mono text-ink">{{ systemInfo.environment }}</td></tr>
                                    <tr><th class="bg-canvas-inset/50 px-4 py-2.5 font-medium text-ink-muted">PHP / Laravel</th><td class="px-4 py-2.5 font-mono text-ink">{{ systemInfo.php_version }} / {{ systemInfo.laravel_version }}</td></tr>
                                    <tr><th class="bg-canvas-inset/50 px-4 py-2.5 font-medium text-ink-muted">Broadcast Driver</th><td class="px-4 py-2.5 font-mono text-ink">{{ systemInfo.broadcast_driver }}</td></tr>
                                    <tr><th class="bg-canvas-inset/50 px-4 py-2.5 font-medium text-ink-muted">Session Driver</th><td class="px-4 py-2.5 font-mono text-ink">{{ systemInfo.session_driver }}</td></tr>
                                    <tr><th class="bg-canvas-inset/50 px-4 py-2.5 font-medium text-ink-muted">Detected IP</th><td class="px-4 py-2.5 font-mono text-ink">{{ systemInfo.client_ip }}</td></tr>
                                    <tr v-if="systemInfo.thumbnail_engines">
                                        <th class="bg-canvas-inset/50 px-4 py-2.5 font-medium text-ink-muted">Thumbnail engines</th>
                                        <td class="px-4 py-2.5">
                                            <div class="flex flex-wrap gap-1.5">
                                                <span
                                                    v-for="(enabled, name) in systemInfo.thumbnail_engines"
                                                    :key="name"
                                                    class="rounded-full border px-2 py-0.5 font-mono text-[11px] font-medium uppercase"
                                                    :class="
                                                        enabled
                                                            ? 'border-accent-line bg-accent-soft text-accent-ink'
                                                            : 'border-line bg-canvas-inset text-ink-subtle line-through opacity-70'
                                                    "
                                                >
                                                    {{ name }}
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </template>
            </div>
        </div>
    </AppLayout>
</template>
