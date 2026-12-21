<script setup>
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import ActionMenu from '@/Components/ActionMenu.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useTheme } from '@/composables/useTheme';

const props = defineProps({
    isSuperAdmin: Boolean,
    isAdmin: Boolean,
    sessionsSupported: Boolean,
    sessions: Array,
    profile: Object,
    hubSettings: Object,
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

const revokeSession = (session) => {
    if (!confirm(`Sign out session on ${session.device} (${session.ip_address})?`)) return;
    router.delete(`/settings/sessions/${session.id}`, { preserveScroll: true });
};

const revokeOtherSessions = () => {
    if (!confirm('Sign out all other devices? Your current session stays signed in.')) return;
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
                                </tbody>
                            </table>
                        </div>
                    </section>
                </template>
            </div>
        </div>
    </AppLayout>
</template>
