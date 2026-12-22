<script setup>
import { ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import ActionMenu from '@/Components/ActionMenu.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { useConfirm } from '@/composables/useConfirm';

const { confirm } = useConfirm();

const props = defineProps({
    isSuperAdmin: Boolean,
    sessionsSupported: Boolean,
    assignableRoles: Array,
    filters: Object,
    stats: Object,
    users: Array,
});

const search = ref(props.filters?.search ?? '');
const roleFilter = ref(props.filters?.role ?? 'all');

const showCreateModal = ref(false);
const editingUser = ref(null);

const createForm = useForm({
    name: '',
    username: '',
    role: 'user',
    password: '',
    password_confirmation: '',
});

const editForm = useForm({
    name: '',
    username: '',
    role: 'user',
    password: '',
    password_confirmation: '',
});

const applyFilters = () => {
    router.get(
        '/admin/users',
        {
            search: search.value.trim() || undefined,
            role: roleFilter.value !== 'all' ? roleFilter.value : undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true }
    );
};

const setRoleTab = (role) => {
    roleFilter.value = role;
    applyFilters();
};

const clearFilters = () => {
    search.value = '';
    roleFilter.value = 'all';
    applyFilters();
};

const openCreate = () => {
    createForm.clearErrors();
    createForm.reset();
    createForm.role = 'user';
    showCreateModal.value = true;
};

const submitCreate = () => {
    createForm.post('/admin/users', {
        preserveScroll: true,
        onSuccess: () => {
            showCreateModal.value = false;
            createForm.reset();
        },
        onError: () => createForm.reset('password', 'password_confirmation'),
    });
};

const openEdit = (user) => {
    editingUser.value = user;
    editForm.clearErrors();
    editForm.name = user.name;
    editForm.username = user.username;
    editForm.role = user.role;
    editForm.password = '';
    editForm.password_confirmation = '';
};

const closeEdit = () => {
    editingUser.value = null;
    editForm.reset();
};

const submitEdit = () => {
    if (!editingUser.value) return;
    editForm.patch(`/admin/users/${editingUser.value.id}`, {
        preserveScroll: true,
        onSuccess: () => closeEdit(),
        onError: () => editForm.reset('password', 'password_confirmation'),
    });
};

const revokeSessions = async (user) => {
    const ok = await confirm({
        title: 'Revoke all sessions?',
        message: `Log out all active sessions for ${user.name}? They will need to sign in again.`,
        confirmText: 'Log out sessions',
        variant: 'warning',
    });
    if (!ok) return;
    router.post(`/admin/users/${user.id}/revoke-sessions`, {}, { preserveScroll: true });
};

const deleteUser = async (user) => {
    const ok = await confirm({
        title: 'Delete account?',
        message: `Delete account "${user.name}" (@${user.username}) permanently? This cannot be undone.`,
        confirmText: 'Delete account',
        variant: 'danger',
        requireText: user.username || '',
    });
    if (!ok) return;
    router.delete(`/admin/users/${user.id}`, { preserveScroll: true });
};

const rowActions = (account) => {
    if (!account.can_edit) {
        return [{ label: 'Protected account', disabled: true }];
    }

    return [
        { label: 'Edit account', onClick: () => openEdit(account) },
        {
            label: 'Kick active sessions',
            show: props.sessionsSupported && account.can_revoke_sessions && account.active_sessions_count > 0,
            onClick: () => revokeSessions(account),
        },
        { divider: true, show: account.can_delete },
        { label: 'Delete account', danger: true, show: account.can_delete, onClick: () => deleteUser(account) },
    ];
};

const roleBadgeClass = (role) => {
    if (role === 'super-admin') return 'bg-accent-soft text-accent-ink border-accent-line';
    if (role === 'admin') return 'bg-sky-50 text-sky-800 border-sky-200 dark:bg-sky-950/50 dark:text-sky-300 dark:border-sky-800/60';
    return 'bg-surface-muted text-ink-muted border-line';
};
</script>

<template>
    <AppLayout title="Users">
        <template #actions>
            <button
                type="button"
                @click="openCreate"
                class="rounded-md bg-accent px-3 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover"
            >
                New account
            </button>
        </template>

        <section class="overflow-hidden rounded-md border border-line bg-surface">
            <!-- Header Filter Strip -->
            <div class="flex flex-col gap-2.5 border-b border-line bg-canvas-inset p-3 md:flex-row md:items-center md:justify-between">
                <div class="flex flex-wrap items-center gap-1">
                    <button
                        v-for="tab in [
                            { id: 'all', label: `All (${stats.total})` },
                            { id: 'super-admin', label: `Super (${stats.superAdmins})` },
                            { id: 'admin', label: `Admin (${stats.admins})` },
                            { id: 'user', label: `Members (${stats.members})` },
                        ]"
                        :key="tab.id"
                        type="button"
                        @click="setRoleTab(tab.id)"
                        class="rounded-md px-2.5 py-1 text-sm font-medium transition"
                        :class="
                            roleFilter === tab.id
                                ? 'bg-surface font-semibold text-ink ring-1 ring-line'
                                : 'text-ink-muted hover:text-ink'
                        "
                    >
                        {{ tab.label }}
                    </button>
                </div>

                <form @submit.prevent="applyFilters" class="flex items-center gap-1.5">
                    <input
                        v-model="search"
                        type="text"
                        placeholder="Search users…"
                        class="w-full min-w-0 rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none placeholder:text-ink-subtle/70 focus:border-link sm:w-56 sm:text-sm"
                    />
                    <button type="submit" class="shrink-0 rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover">
                        Filter
                    </button>
                    <button v-if="search || roleFilter !== 'all'" type="button" @click="clearFilters" class="shrink-0 text-sm text-link hover:underline">
                        Reset
                    </button>
                </form>
            </div>

            <!-- Empty State -->
            <div v-if="!users.length" class="px-4 py-8 text-center text-sm text-ink-subtle">
                No matching accounts.
            </div>

            <template v-else>
                <!-- Mobile Stacked Cards (zero horizontal overflow) -->
                <ul class="divide-y divide-line md:hidden">
                    <li v-for="account in users" :key="account.id" class="px-3.5 py-3 hover:bg-surface-muted/40">
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex min-w-0 items-center gap-2.5">
                                <UserAvatar :name="account.name" :seed="account.username" :src="account.avatar_url ?? ''" size="sm" class="shrink-0" />
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold text-ink">
                                        {{ account.name }}
                                        <span v-if="account.is_self" class="ml-1 rounded-full border border-accent-line bg-accent-soft px-1.5 py-0.5 text-xs font-semibold leading-none text-accent-ink">You</span>
                                    </p>
                                    <p class="truncate font-mono text-xs text-ink-subtle">@{{ account.username }}</p>
                                </div>
                            </div>
                            <ActionMenu :items="rowActions(account)" :label="`Actions for ${account.username}`" class="-mr-1 shrink-0" />
                        </div>

                        <div class="mt-2.5 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs text-ink-muted">
                            <span class="inline-flex rounded-full border px-2 py-0.5 font-semibold" :class="roleBadgeClass(account.role)">
                                {{ account.role_label }}
                            </span>
                            <span>
                                Drive:
                                <strong v-if="account.is_admin_role" class="font-medium text-accent-ink">Full</strong>
                                <Link v-else-if="account.folder_permissions_count > 0" href="/drive" class="font-medium text-link hover:underline">
                                    {{ account.folder_permissions_count }} rule(s)
                                </Link>
                                <span v-else class="text-ink-subtle">Default</span>
                            </span>
                            <span v-if="sessionsSupported" class="inline-flex items-center gap-1.5">
                                <span class="h-1.5 w-1.5 rounded-full" :class="account.active_sessions_count > 0 ? 'bg-emerald-500' : 'bg-ink-subtle/40'" />
                                {{ account.active_sessions_count }} session(s)
                            </span>
                            <span class="whitespace-nowrap text-ink-subtle">Joined {{ account.created_at }}</span>
                        </div>
                    </li>
                </ul>

                <!-- Desktop Wrapped Table -->
                <div class="hidden overflow-x-auto md:block">
                    <table class="min-w-[660px] w-full divide-y divide-line text-left text-sm">
                        <thead class="bg-canvas-inset/60 text-xs font-semibold uppercase tracking-wide text-ink-subtle">
                            <tr>
                                <th class="px-4 py-2.5">Account</th>
                                <th class="px-4 py-2.5">Role</th>
                                <th class="px-4 py-2.5">Drive Access</th>
                                <th v-if="sessionsSupported" class="px-4 py-2.5">Sessions</th>
                                <th class="px-4 py-2.5">Joined</th>
                                <th class="w-16 px-3 py-2.5 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="account in users" :key="account.id" class="hover:bg-surface-muted/40">
                                <td class="px-4 py-2.5">
                                    <div class="flex items-center gap-2.5">
                                        <UserAvatar :name="account.name" :seed="account.username" :src="account.avatar_url ?? ''" size="xs" />
                                        <div class="min-w-0">
                                            <p class="truncate font-semibold text-ink">
                                                {{ account.name }}
                                                <span v-if="account.is_self" class="ml-1 rounded-full border border-accent-line bg-accent-soft px-1.5 py-0 text-xs font-semibold text-accent-ink">You</span>
                                            </p>
                                            <p class="truncate font-mono text-xs text-ink-subtle">@{{ account.username }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2.5">
                                    <span class="inline-flex rounded-full border px-2 py-0.5 text-xs font-semibold" :class="roleBadgeClass(account.role)">
                                        {{ account.role_label }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2.5 text-ink-muted">
                                    <span v-if="account.is_admin_role" class="font-medium text-accent-ink">Full access</span>
                                    <Link v-else-if="account.folder_permissions_count > 0" href="/drive" class="text-link hover:underline">
                                        {{ account.folder_permissions_count }} rule(s)
                                    </Link>
                                    <span v-else class="text-ink-subtle">Default</span>
                                </td>
                                <td v-if="sessionsSupported" class="whitespace-nowrap px-4 py-2.5 text-ink-muted">
                                    <span class="inline-flex items-center gap-1.5">
                                        <span class="h-1.5 w-1.5 rounded-full" :class="account.active_sessions_count > 0 ? 'bg-emerald-500' : 'bg-ink-subtle/40'" />
                                        {{ account.active_sessions_count }}
                                    </span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2.5 text-ink-subtle">{{ account.created_at }}</td>
                                <td class="px-3 py-2.5 text-right">
                                    <ActionMenu :items="rowActions(account)" :label="`Actions for ${account.username}`" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>
        </section>

        <!-- Create Modal -->
        <div
            v-if="showCreateModal"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="showCreateModal = false"
        >
            <div class="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-md border border-line bg-surface shadow-xl">
                <div class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5">
                    <h3 class="text-base font-semibold text-ink">Create account</h3>
                    <button type="button" @click="showCreateModal = false" class="text-sm text-ink-subtle hover:text-ink">&#10005;</button>
                </div>

                <form @submit.prevent="submitCreate" class="space-y-3 p-4">
                    <div>
                        <label class="block text-sm font-semibold text-ink">Display name</label>
                        <input v-model="createForm.name" type="text" required placeholder="e.g. Gianne" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                        <p v-if="createForm.errors.name" class="mt-1 text-xs text-danger">{{ createForm.errors.name }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink">Username</label>
                        <input v-model="createForm.username" type="text" required autocapitalize="none" spellcheck="false" placeholder="e.g. gianne" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 font-mono text-base text-ink outline-none focus:border-link sm:text-sm" />
                        <p v-if="createForm.errors.username" class="mt-1 text-xs text-danger">{{ createForm.errors.username }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink">Role</label>
                        <select v-model="createForm.role" :disabled="assignableRoles.length <= 1" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link disabled:opacity-60 sm:text-sm">
                            <option v-for="option in assignableRoles" :key="option.value" :value="option.value" class="bg-surface text-ink">{{ option.label }}</option>
                        </select>
                        <p v-if="createForm.errors.role" class="mt-1 text-xs text-danger">{{ createForm.errors.role }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink">Password (min 8 chars)</label>
                        <input v-model="createForm.password" type="password" required autocomplete="new-password" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                        <p v-if="createForm.errors.password" class="mt-1 text-xs text-danger">{{ createForm.errors.password }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink">Confirm password</label>
                        <input v-model="createForm.password_confirmation" type="password" required autocomplete="new-password" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                    </div>
                    <div class="flex justify-end gap-2 border-t border-line pt-3">
                        <button type="button" @click="showCreateModal = false" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink">Cancel</button>
                        <button type="submit" :disabled="createForm.processing" class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60">
                            {{ createForm.processing ? 'Creating…' : 'Create' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Edit Modal -->
        <div
            v-if="editingUser"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-3 backdrop-blur-xs"
            @click.self="closeEdit"
        >
            <div class="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-md border border-line bg-surface shadow-xl">
                <div class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5">
                    <h3 class="text-base font-semibold text-ink">Edit @{{ editingUser.username }}</h3>
                    <button type="button" @click="closeEdit" class="text-sm text-ink-subtle hover:text-ink">&#10005;</button>
                </div>

                <form @submit.prevent="submitEdit" class="space-y-3 p-4">
                    <div>
                        <label class="block text-sm font-semibold text-ink">Display name</label>
                        <input v-model="editForm.name" type="text" required class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                        <p v-if="editForm.errors.name" class="mt-1 text-xs text-danger">{{ editForm.errors.name }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink">Username</label>
                        <input v-model="editForm.username" type="text" required autocapitalize="none" spellcheck="false" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 font-mono text-base text-ink outline-none focus:border-link sm:text-sm" />
                        <p v-if="editForm.errors.username" class="mt-1 text-xs text-danger">{{ editForm.errors.username }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink">Role</label>
                        <select v-model="editForm.role" :disabled="editingUser.is_self || assignableRoles.length <= 1" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link disabled:opacity-60 sm:text-sm">
                            <option v-for="option in assignableRoles" :key="option.value" :value="option.value" class="bg-surface text-ink">{{ option.label }}</option>
                        </select>
                        <p v-if="editForm.errors.role" class="mt-1 text-xs text-danger">{{ editForm.errors.role }}</p>
                    </div>
                    <div class="border-t border-line pt-2.5">
                        <label class="block text-sm font-semibold text-ink">New password <span class="font-normal text-ink-subtle">(optional)</span></label>
                        <input v-model="editForm.password" type="password" autocomplete="new-password" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                        <p v-if="editForm.errors.password" class="mt-1 text-xs text-danger">{{ editForm.errors.password }}</p>
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-ink">Confirm new password</label>
                        <input v-model="editForm.password_confirmation" type="password" autocomplete="new-password" class="mt-1 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link sm:text-sm" />
                    </div>
                    <div class="flex justify-end gap-2 border-t border-line pt-3">
                        <button type="button" @click="closeEdit" class="rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink">Cancel</button>
                        <button type="submit" :disabled="editForm.processing" class="rounded-md bg-accent px-3.5 py-1.5 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60">Save</button>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
