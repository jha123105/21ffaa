<script setup>
import { ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useConfirm } from '@/composables/useConfirm';

const { confirm } = useConfirm();

const props = defineProps({
    mode: String,
    currentIp: String,
    currentIpAllowed: Boolean,
    appTimezone: String,
    filters: Object,
    stats: Object,
    rules: Array,
    logs: Array,
});

const search = ref(props.filters?.search ?? '');
const statusFilter = ref(props.filters?.status ?? 'all');
const editingRule = ref(null);
const addCardRef = ref(null);

const createForm = useForm({
    ip_address: '',
    label: '',
    status: 'allowed',
    reason: '',
    tailscale_device_id: '',
    expires_at: '',
});

const editForm = useForm({
    label: '',
    status: 'allowed',
    reason: '',
    tailscale_device_id: '',
    expires_at: '',
});

const applyFilters = () => {
    router.get(
        '/admin/ip-control',
        {
            search: search.value || undefined,
            status: statusFilter.value !== 'all' ? statusFilter.value : undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true }
    );
};

const setStatusTab = (tab) => {
    statusFilter.value = tab;
    applyFilters();
};

const clearFilters = () => {
    search.value = '';
    statusFilter.value = 'all';
    applyFilters();
};

const submitCreate = () => {
    createForm.post('/admin/ip-control', {
        preserveScroll: true,
        onSuccess: () => createForm.reset(),
    });
};

const switchMode = (targetMode) => {
    if (targetMode === props.mode) return;
    router.put('/admin/ip-control/mode', { mode: targetMode }, { preserveScroll: true });
};

const allowCurrentIp = () => {
    router.post('/admin/ip-control/allow-current', {}, { preserveScroll: true });
};

const toggleRuleStatus = (rule) => {
    const nextStatus = rule.status === 'allowed' ? 'blocked' : 'allowed';
    router.patch(
        `/admin/ip-control/${rule.id}`,
        {
            label: rule.label,
            status: nextStatus,
            reason: rule.reason ?? '',
            tailscale_device_id: rule.tailscale_device_id ?? '',
            expires_at: rule.expires_at_input ?? '',
        },
        { preserveScroll: true }
    );
};

const deleteRule = async (rule) => {
    const ok = await confirm({
        title: 'Delete IP rule?',
        message: `Delete IP rule "${rule.ip_address}" (${rule.label})? This may affect access for that device.`,
        confirmText: 'Delete rule',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete(`/admin/ip-control/${rule.id}`, { preserveScroll: true });
};

const openEdit = (rule) => {
    editingRule.value = rule;
    editForm.clearErrors();
    editForm.label = rule.label;
    editForm.status = rule.status;
    editForm.reason = rule.reason ?? '';
    editForm.tailscale_device_id = rule.tailscale_device_id ?? '';
    editForm.expires_at = rule.expires_at_input ?? '';
};

const closeEdit = () => {
    editingRule.value = null;
    editForm.reset();
};

const submitEdit = () => {
    if (!editingRule.value) return;
    editForm.patch(`/admin/ip-control/${editingRule.value.id}`, {
        preserveScroll: true,
        onSuccess: () => closeEdit(),
    });
};

const prefillFromLog = (log, targetStatus) => {
    createForm.clearErrors();
    createForm.ip_address = log.ip_address;
    createForm.status = targetStatus;
    createForm.label = log.user_name ? `${log.user_name} device` : `Flagged ${log.ip_address}`;
    createForm.reason = targetStatus === 'blocked' ? `Blocked from access log (${log.action})` : 'Approved from access log';
    addCardRef.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
};

const clearLogs = async () => {
    const ok = await confirm({
        title: 'Clear access logs?',
        message: 'Clear all denied IP access log entries? This cannot be undone.',
        confirmText: 'Clear logs',
        variant: 'danger',
    });
    if (!ok) return;
    router.delete('/admin/ip-control/logs', { preserveScroll: true });
};
</script>

<template>
    <AppLayout title="IP Controller">
        <!-- Mode & Current Device Banner -->
        <section class="rounded-md border border-line bg-surface p-6 shadow-xs">
            <div class="flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-bold uppercase tracking-wider"
                            :class="
                                mode === 'allowlist'
                                    ? 'border-accent-line bg-accent-soft text-accent-ink'
                                    : 'border-amber-200 dark:border-amber-800/60 bg-amber-50 dark:bg-amber-950/50 text-amber-800 dark:text-amber-300'
                            "
                        >
                            {{ mode === 'allowlist' ? 'Allowlist (Zero-Trust)' : 'Blocklist Mode' }}
                        </span>
                        <span
                            class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 font-mono text-xs"
                            :class="
                                currentIpAllowed
                                    ? 'border-accent-line bg-surface text-accent-ink'
                                    : 'border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/50 text-rose-700 dark:text-rose-300'
                            "
                        >
                            Your IP: {{ currentIp }}
                            <strong class="font-sans">
                                ({{ currentIpAllowed ? 'Allowed' : 'Not listed' }})
                            </strong>
                        </span>
                    </div>
                    <p class="mt-2 max-w-2xl text-sm text-ink-muted">
                        <template v-if="mode === 'allowlist'">
                            Only devices matching an active <strong>Allowed</strong> rule can reach Cavern of Gianne. All other Tailscale IPs get <code class="rounded bg-surface-muted px-1 py-0.5 text-xs">403</code>.
                        </template>
                        <template v-else>
                            Any device on your tailnet can reach the login page except IPs marked <strong>Blocked</strong>. Switch to Allowlist for strict Zero-Trust control.
                        </template>
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button
                        v-if="!currentIpAllowed"
                        type="button"
                        @click="allowCurrentIp"
                        class="rounded-md border border-accent-line bg-accent-soft px-3.5 py-2 text-sm font-semibold text-accent-ink transition hover:bg-accent-soft"
                    >
                        + Allow My Current IP
                    </button>

                    <div class="inline-flex rounded-md border border-line bg-surface-muted p-1">
                        <button
                            type="button"
                            @click="switchMode('blocklist')"
                            class="rounded-md px-3 py-1.5 text-sm font-semibold transition"
                            :class="
                                mode === 'blocklist'
                                    ? 'bg-surface text-ink shadow-xs'
                                    : 'text-ink-muted hover:text-ink'
                            "
                        >
                            Blocklist
                        </button>
                        <button
                            type="button"
                            @click="switchMode('allowlist')"
                            class="rounded-md px-3 py-1.5 text-sm font-semibold transition"
                            :class="
                                mode === 'allowlist'
                                    ? 'bg-accent text-on-accent shadow-xs'
                                    : 'text-ink-muted hover:text-ink'
                            "
                        >
                            Allowlist
                        </button>
                    </div>
                </div>
            </div>
        </section>

        <!-- Stats Row -->
        <section class="mt-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
            <div class="rounded-md border border-line bg-surface p-4 shadow-xs">
                <p class="text-xs font-medium text-ink-subtle">Allowed Rules</p>
                <p class="mt-1.5 text-2xl font-bold text-accent-ink">{{ stats.allowed }}</p>
            </div>
            <div class="rounded-md border border-line bg-surface p-4 shadow-xs">
                <p class="text-xs font-medium text-ink-subtle">Blocked Rules</p>
                <p class="mt-1.5 text-2xl font-bold text-rose-600 dark:text-rose-300">{{ stats.blocked }}</p>
            </div>
            <div class="rounded-md border border-line bg-surface p-4 shadow-xs">
                <p class="text-xs font-medium text-ink-subtle">Expired Rules</p>
                <p class="mt-1.5 text-2xl font-bold text-ink-muted">{{ stats.expired }}</p>
            </div>
            <div class="rounded-md border border-line bg-surface p-4 shadow-xs">
                <p class="text-xs font-medium text-ink-subtle">Denied Requests</p>
                <p class="mt-1.5 text-2xl font-bold text-ink">{{ stats.logs }}</p>
            </div>
        </section>

        <!-- Add IP Rule Form -->
        <section ref="addCardRef" class="mt-6 rounded-md border border-line bg-surface p-6 shadow-xs">
            <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-ink">Add Tailscale IP Rule</h2>
                    <p class="text-xs text-ink-subtle">
                        Accepts IPv4 (<code class="font-mono">100.64.0.0/10</code>), IPv6 (<code class="font-mono">fd7a:115c:a1e0::/48</code>), or single addresses.
                        Track both if your tailnet routes IPv6.
                    </p>
                </div>
                <span class="text-xs text-ink-subtle">Timezone: {{ appTimezone }}</span>
            </div>

            <form @submit.prevent="submitCreate" class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-12">
                <div class="md:col-span-4">
                    <label class="block text-sm font-medium text-ink-muted">IP Address / CIDR</label>
                    <input
                        v-model="createForm.ip_address"
                        type="text"
                        required
                        placeholder="100.x.x.x or CIDR"
                        class="mt-1 block w-full rounded-md border border-line px-3 py-2 font-mono text-base sm:text-sm outline-none focus:border-accent focus:ring-2 focus:ring-accent/20"
                    />
                    <p v-if="createForm.errors.ip_address" class="mt-1 text-xs text-rose-600 dark:text-rose-300">
                        {{ createForm.errors.ip_address }}
                    </p>
                </div>

                <div class="md:col-span-4">
                    <label class="block text-sm font-medium text-ink-muted">Device Label</label>
                    <input
                        v-model="createForm.label"
                        type="text"
                        required
                        placeholder="e.g. Gianne's Laptop"
                        class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-base sm:text-sm outline-none focus:border-accent focus:ring-2 focus:ring-accent/20"
                    />
                    <p v-if="createForm.errors.label" class="mt-1 text-xs text-rose-600 dark:text-rose-300">
                        {{ createForm.errors.label }}
                    </p>
                </div>

                <div class="md:col-span-2">
                    <label class="block text-sm font-medium text-ink-muted">Action</label>
                    <select
                        v-model="createForm.status"
                        class="mt-1 block w-full rounded-md border border-line bg-surface px-3 py-2 text-base sm:text-sm outline-none focus:border-accent focus:ring-2 focus:ring-accent/20"
                    >
                        <option value="allowed">Allowed</option>
                        <option value="blocked">Blocked</option>
                    </select>
                </div>

                <div class="md:col-span-2 flex items-end">
                    <button
                        type="submit"
                        :disabled="createForm.processing"
                        class="w-full rounded-md bg-accent px-4 py-2 text-sm font-semibold text-on-accent transition hover:bg-accent-hover disabled:opacity-60"
                    >
                        {{ createForm.processing ? 'Saving...' : 'Save Rule' }}
                    </button>
                </div>

                <div class="md:col-span-5">
                    <label class="block text-sm font-medium text-ink-muted">Reason / Notes (optional)</label>
                    <input
                        v-model="createForm.reason"
                        type="text"
                        placeholder="e.g. Approved family phone"
                        class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-base sm:text-sm outline-none focus:border-accent focus:ring-2 focus:ring-accent/20"
                    />
                </div>

                <div class="md:col-span-4">
                    <label class="block text-sm font-medium text-ink-muted">Expires At (optional)</label>
                    <input
                        v-model="createForm.expires_at"
                        type="datetime-local"
                        class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-base sm:text-sm outline-none focus:border-accent focus:ring-2 focus:ring-accent/20"
                    />
                    <p v-if="createForm.errors.expires_at" class="mt-1 text-xs text-rose-600 dark:text-rose-300">
                        {{ createForm.errors.expires_at }}
                    </p>
                </div>

                <div class="md:col-span-3">
                    <label class="block text-sm font-medium text-ink-muted">Tailscale Device ID (optional)</label>
                    <input
                        v-model="createForm.tailscale_device_id"
                        type="text"
                        placeholder="For API sync later"
                        class="mt-1 block w-full rounded-md border border-line px-3 py-2 font-mono text-base sm:text-sm outline-none focus:border-accent focus:ring-2 focus:ring-accent/20"
                    />
                </div>
            </form>
        </section>

        <!-- Rules Table -->
        <section class="mt-6 rounded-md border border-line bg-surface shadow-xs">
            <div class="flex flex-col gap-3 border-b border-line p-5 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex items-center gap-1 rounded-md bg-surface-muted p-1">
                    <button
                        v-for="tab in [
                            { id: 'all', label: 'All' },
                            { id: 'allowed', label: 'Allowed' },
                            { id: 'blocked', label: 'Blocked' },
                        ]"
                        :key="tab.id"
                        type="button"
                        @click="setStatusTab(tab.id)"
                        class="rounded-md px-3 py-1 text-sm font-semibold transition"
                        :class="
                            statusFilter === tab.id
                                ? 'bg-surface text-ink shadow-xs'
                                : 'text-ink-muted hover:text-ink'
                        "
                    >
                        {{ tab.label }}
                    </button>
                </div>

                <form @submit.prevent="applyFilters" class="flex items-center gap-2">
                    <input
                        v-model="search"
                        type="text"
                        placeholder="Search IP, label, reason..."
                        class="w-full rounded-md border border-line px-3 py-1.5 text-base sm:text-sm outline-none focus:border-accent sm:w-64"
                    />
                    <button
                        type="submit"
                        class="rounded-md border border-line bg-surface px-3 py-1.5 text-sm font-semibold text-ink-muted hover:bg-surface-muted/70"
                    >
                        Filter
                    </button>
                    <button
                        v-if="search || statusFilter !== 'all'"
                        type="button"
                        @click="clearFilters"
                        class="rounded-md px-2 py-1.5 text-sm font-medium text-ink-subtle hover:text-ink"
                    >
                        Reset
                    </button>
                </form>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-line text-left text-sm">
                    <thead class="bg-surface-muted/60 text-xs font-semibold uppercase tracking-wider text-ink-subtle">
                        <tr>
                            <th class="px-5 py-3">IP / CIDR</th>
                            <th class="px-5 py-3">Label &amp; Notes</th>
                            <th class="px-5 py-3">Status</th>
                            <th class="px-5 py-3">Expires</th>
                            <th class="px-5 py-3">Added By</th>
                            <th class="px-5 py-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-if="!rules.length">
                            <td colspan="6" class="px-5 py-8 text-center text-sm text-ink-subtle">
                                No IP rules found matching your filter.
                            </td>
                        </tr>
                        <tr
                            v-for="rule in rules"
                            :key="rule.id"
                            class="hover:bg-surface-muted/50"
                        >
                            <td class="whitespace-nowrap px-5 py-3.5 font-mono text-xs font-medium text-ink">
                                {{ rule.ip_address }}
                                <span
                                    v-if="rule.matches_current_ip"
                                    class="ml-1.5 rounded bg-accent-soft px-1.5 py-0.5 font-sans text-xs font-semibold text-accent-ink"
                                >
                                    You
                                </span>
                            </td>
                            <td class="px-5 py-3.5">
                                <p class="font-medium text-ink">{{ rule.label }}</p>
                                <p v-if="rule.reason" class="text-xs text-ink-subtle">{{ rule.reason }}</p>
                                <p v-if="rule.tailscale_device_id" class="font-mono text-xs text-ink-subtle">
                                    Device: {{ rule.tailscale_device_id }}
                                </p>
                            </td>
                            <td class="whitespace-nowrap px-5 py-3.5">
                                <span
                                    class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold capitalize"
                                    :class="
                                        rule.is_expired
                                            ? 'bg-surface-muted text-ink-subtle line-through'
                                            : rule.status === 'allowed'
                                              ? 'bg-accent-soft text-accent-ink'
                                              : 'bg-rose-100 dark:bg-rose-950/50 text-rose-700 dark:text-rose-300'
                                    "
                                >
                                    {{ rule.is_expired ? `${rule.status} (expired)` : rule.status }}
                                </span>
                            </td>
                            <td class="whitespace-nowrap px-5 py-3.5 text-xs text-ink-muted">
                                {{ rule.expires_at ?? 'Never' }}
                            </td>
                            <td class="whitespace-nowrap px-5 py-3.5 text-xs text-ink-muted">
                                {{ rule.created_by }}
                            </td>
                            <td class="whitespace-nowrap px-5 py-3.5 text-right">
                                <div class="inline-flex items-center gap-2">
                                    <button
                                        type="button"
                                        @click="toggleRuleStatus(rule)"
                                        :disabled="rule.status === 'allowed' && rule.matches_current_ip"
                                        :title="rule.status === 'allowed' && rule.matches_current_ip ? 'Cannot block your current IP' : ''"
                                        class="rounded-md border px-2.5 py-1 text-sm font-semibold transition disabled:cursor-not-allowed disabled:opacity-40"
                                        :class="
                                            rule.status === 'allowed'
                                                ? 'border-rose-200 dark:border-rose-800/60 text-rose-700 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40'
                                                : 'border-accent-line text-accent-ink hover:bg-accent-soft'
                                        "
                                    >
                                        {{ rule.status === 'allowed' ? 'Block' : 'Allow' }}
                                    </button>
                                    <button
                                        type="button"
                                        @click="openEdit(rule)"
                                        class="rounded-md border border-line px-2.5 py-1 text-sm font-semibold text-ink-muted hover:bg-surface-muted"
                                    >
                                        Edit
                                    </button>
                                    <button
                                        type="button"
                                        @click="deleteRule(rule)"
                                        class="rounded-md border border-line px-2.5 py-1 text-sm font-semibold text-rose-600 dark:text-rose-300 hover:border-rose-200 hover:bg-rose-50 dark:hover:bg-rose-950/40"
                                    >
                                        Delete
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Denied Access Logs -->
        <section class="mt-6 rounded-md border border-line bg-surface shadow-xs">
            <div class="flex items-center justify-between border-b border-line px-5 py-4">
                <div>
                    <h2 class="text-base font-semibold text-ink">Recent Denied Access Logs</h2>
                    <p class="text-xs text-ink-subtle">Latest 50 requests blocked by the Tailscale IP gate.</p>
                </div>
                <button
                    v-if="logs.length"
                    type="button"
                    @click="clearLogs"
                    class="rounded-md border border-line px-3 py-1.5 text-sm font-semibold text-ink-muted hover:border-rose-200 hover:bg-rose-50 dark:hover:bg-rose-950/40 hover:text-rose-700"
                >
                    Clear Logs
                </button>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-line text-left text-sm">
                    <thead class="bg-surface-muted/60 text-xs font-semibold uppercase tracking-wider text-ink-subtle">
                        <tr>
                            <th class="px-5 py-3">Time</th>
                            <th class="px-5 py-3">IP Address</th>
                            <th class="px-5 py-3">Reason</th>
                            <th class="px-5 py-3">Request</th>
                            <th class="px-5 py-3">User</th>
                            <th class="px-5 py-3 text-right">Quick Fill</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-if="!logs.length">
                            <td colspan="6" class="px-5 py-8 text-center text-sm text-ink-subtle">
                                No denied requests logged yet.
                            </td>
                        </tr>
                        <tr v-for="log in logs" :key="log.id" class="hover:bg-surface-muted/50">
                            <td class="whitespace-nowrap px-5 py-3 text-xs text-ink-subtle">
                                {{ log.created_at }}
                            </td>
                            <td class="whitespace-nowrap px-5 py-3 font-mono text-xs font-medium text-ink">
                                {{ log.ip_address }}
                            </td>
                            <td class="whitespace-nowrap px-5 py-3">
                                <span
                                    class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold"
                                    :class="
                                        log.action === 'blocked'
                                            ? 'bg-rose-100 dark:bg-rose-950/50 text-rose-700 dark:text-rose-300'
                                            : 'bg-amber-100 dark:bg-amber-950/50 text-amber-800 dark:text-amber-300'
                                    "
                                >
                                    {{ log.action }}
                                </span>
                            </td>
                            <td class="px-5 py-3 font-mono text-xs text-ink-muted">
                                {{ log.method }} {{ log.path }}
                            </td>
                            <td class="whitespace-nowrap px-5 py-3 text-xs text-ink-muted">
                                {{ log.user_name ?? 'Guest' }}
                            </td>
                            <td class="whitespace-nowrap px-5 py-3 text-right">
                                <div class="inline-flex gap-1.5">
                                    <button
                                        type="button"
                                        @click="prefillFromLog(log, 'allowed')"
                                        class="rounded border border-accent-line px-2 py-0.5 text-sm font-semibold text-accent-ink hover:bg-accent-soft"
                                    >
                                        Allow
                                    </button>
                                    <button
                                        type="button"
                                        @click="prefillFromLog(log, 'blocked')"
                                        class="rounded border border-rose-200 dark:border-rose-800/60 px-2 py-0.5 text-sm font-semibold text-rose-700 dark:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-950/40"
                                    >
                                        Block
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- Rescue Command Reminder -->
        <div class="mt-6 rounded-md border border-line bg-surface-muted px-4 py-3 text-xs text-ink-muted">
            <strong>Locked out by mistake?</strong> Run on the server terminal:
            <code class="ml-1 rounded bg-surface px-2 py-0.5 font-mono text-ink">
                php artisan ip:allow {{ currentIp }} --mode=allowlist
            </code>
        </div>

        <!-- Edit Modal -->
        <div
            v-if="editingRule"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 backdrop-blur-xs"
            @click.self="closeEdit"
        >
            <div class="w-full max-w-md rounded-md bg-surface p-6 shadow-xl">
                <div class="flex items-start justify-between">
                    <div>
                        <h3 class="text-base font-bold text-ink">Edit IP Rule</h3>
                        <p class="font-mono text-xs text-ink-subtle">{{ editingRule.ip_address }}</p>
                    </div>
                    <button type="button" @click="closeEdit" class="text-ink-subtle hover:text-ink">
                        &#10005;
                    </button>
                </div>

                <form @submit.prevent="submitEdit" class="mt-4 space-y-3.5">
                    <div>
                        <label class="block text-sm font-medium text-ink-muted">Label</label>
                        <input
                            v-model="editForm.label"
                            type="text"
                            required
                            class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-base sm:text-sm outline-none focus:border-accent"
                        />
                        <p v-if="editForm.errors.label" class="mt-1 text-xs text-rose-600 dark:text-rose-300">{{ editForm.errors.label }}</p>
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-ink-muted">Status</label>
                        <select
                            v-model="editForm.status"
                            class="mt-1 block w-full rounded-md border border-line bg-surface px-3 py-2 text-base sm:text-sm outline-none focus:border-accent"
                        >
                            <option value="allowed">Allowed</option>
                            <option value="blocked">Blocked</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-ink-muted">Reason</label>
                        <input
                            v-model="editForm.reason"
                            type="text"
                            class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-base sm:text-sm outline-none focus:border-accent"
                        />
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-ink-muted">Expires At (leave blank for never)</label>
                        <input
                            v-model="editForm.expires_at"
                            type="datetime-local"
                            class="mt-1 block w-full rounded-md border border-line px-3 py-2 text-base sm:text-sm outline-none focus:border-accent"
                        />
                    </div>

                    <div>
                        <label class="block text-sm font-medium text-ink-muted">Tailscale Device ID</label>
                        <input
                            v-model="editForm.tailscale_device_id"
                            type="text"
                            class="mt-1 block w-full rounded-md border border-line px-3 py-2 font-mono text-base sm:text-sm outline-none focus:border-accent"
                        />
                    </div>

                    <div class="flex justify-end gap-2 pt-2">
                        <button
                            type="button"
                            @click="closeEdit"
                            class="rounded-md border border-line px-4 py-2 text-sm font-semibold text-ink-muted hover:bg-surface-muted/70"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            :disabled="editForm.processing"
                            class="rounded-md bg-accent px-4 py-2 text-sm font-semibold text-on-accent hover:bg-accent-hover disabled:opacity-60"
                        >
                            Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
