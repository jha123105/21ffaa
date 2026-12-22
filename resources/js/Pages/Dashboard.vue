<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import ActionMenu from '@/Components/ActionMenu.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import UserAvatar from '@/Components/UserAvatar.vue';

const props = defineProps({
    stats: {
        type: Object,
        default: () => ({}),
    },
    recentThreads: {
        type: Array,
        default: () => [],
    },
    recentFiles: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const user = computed(() => page.props.auth?.user ?? null);
const roles = computed(() => user.value?.roles ?? []);
const isSuperAdmin = computed(() => roles.value.includes('super-admin'));
const isAdmin = computed(() => isSuperAdmin.value || roles.value.includes('admin'));

const greeting = computed(() => {
    const hour = new Date().getHours();
    if (hour < 12) return 'Good morning';
    if (hour < 18) return 'Good afternoon';
    return 'Good evening';
});

const roleBadgeClass = computed(() => {
    if (isSuperAdmin.value) {
        return 'border-accent-line bg-accent-soft text-accent-ink';
    }
    if (isAdmin.value) {
        return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300';
    }
    return 'border-line bg-canvas-inset text-ink-muted';
});

const quickLinks = [
    { name: 'Drive', href: '/drive', icon: 'folder' },
    { name: 'Forum', href: '/forum', icon: 'forum' },
    { name: 'Chat', href: '/chat', icon: 'chat' },
];

const categoryDot = (color) => {
    const map = {
        emerald: 'bg-emerald-500',
        amber: 'bg-amber-500',
        sky: 'bg-sky-500',
        rose: 'bg-rose-500',
        indigo: 'bg-indigo-500',
        slate: 'bg-stone-400',
    };
    return map[color] ?? 'bg-emerald-500';
};

const folderHref = (file) => (file.folder_id ? `/drive?folder=${file.folder_id}` : '/drive');

const fileActions = (file) => [
    { label: 'Open folder', href: folderHref(file) },
    { label: 'Download', href: file.download_url, download: true },
];
</script>

<template>
    <AppLayout title="Overview">
        <template #actions>
            <Link
                href="/forum"
                class="rounded-md bg-accent px-3 py-1.5 text-sm font-semibold text-on-accent transition hover:bg-accent-hover"
            >
                New thread
            </Link>
        </template>

        <!-- Compact Welcome + Quick Launch Header -->
        <section class="mb-3 rounded-md border border-line bg-surface p-3.5 sm:flex sm:items-center sm:justify-between sm:gap-4">
            <div class="flex min-w-0 items-center gap-3">
                <UserAvatar :name="user?.name ?? 'G'" :seed="user?.username ?? ''" size="md" class="shrink-0" :src="user?.avatar_url ?? ''" />
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="truncate text-base font-semibold leading-snug text-ink sm:text-lg">
                            {{ greeting }}, {{ user?.name ?? 'friend' }}
                        </h2>
                        <span
                            class="shrink-0 rounded-full border px-2 py-0.5 text-xs font-medium"
                            :class="roleBadgeClass"
                        >
                            {{ user?.roleLabel ?? 'Member' }}
                        </span>
                    </div>
                    <p class="truncate font-mono text-xs text-ink-subtle">
                        @{{ user?.username ?? 'guest' }}
                        <template v-if="page.props.hub?.tagline">
                            <span class="font-sans"> &middot; {{ page.props.hub.tagline }}</span>
                        </template>
                    </p>
                </div>
            </div>

            <div class="mt-3 grid grid-cols-3 gap-2 sm:mt-0 sm:flex sm:shrink-0 sm:items-center">
                <Link
                    v-for="item in quickLinks"
                    :key="item.href"
                    :href="item.href"
                    class="inline-flex items-center justify-center gap-1.5 rounded-md border border-line bg-btn-bg px-3 py-2 text-sm font-medium text-ink transition hover:bg-btn-hover sm:py-1.5"
                >
                    <svg v-if="item.icon === 'folder'" class="h-4 w-4 shrink-0 text-ink-muted" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z" />
                    </svg>
                    <svg v-else-if="item.icon === 'forum'" class="h-4 w-4 shrink-0 text-ink-muted" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M7 8h10M7 12h6m-2 8-4-4H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-4l-4 4Z" />
                    </svg>
                    <svg v-else class="h-4 w-4 shrink-0 text-ink-muted" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.86 9.86 0 0 1-4-.8L3 20l1.2-3.6A7.58 7.58 0 0 1 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8Z" />
                    </svg>
                    <span>{{ item.name }}</span>
                </Link>
            </div>
        </section>

        <!-- Main Feed Grid -->
        <div class="grid grid-cols-1 items-start gap-3 lg:grid-cols-2">
            <!-- Latest Forum Threads -->
            <section class="overflow-hidden rounded-md border border-line bg-surface">
                <div class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5">
                    <h3 class="text-sm font-semibold text-ink">Latest Forum Threads</h3>
                    <Link href="/forum" class="text-sm font-medium text-link hover:underline">
                        View all
                    </Link>
                </div>

                <div v-if="!recentThreads.length" class="flex flex-col items-center justify-center px-4 py-6 text-center">
                    <p class="text-sm font-medium text-ink">No discussions yet</p>
                    <p class="mt-0.5 text-xs text-ink-subtle">Start a thread in the Forum to kick things off.</p>
                </div>

                <ul v-else class="divide-y divide-line">
                    <li v-for="thread in recentThreads" :key="thread.id">
                        <Link
                            :href="`/forum/threads/${thread.id}`"
                            class="group block px-4 py-3 transition hover:bg-surface-muted/50"
                        >
                            <p class="text-base font-semibold leading-snug text-ink group-hover:text-link">
                                {{ thread.title }}
                            </p>

                            <div class="mt-1.5 flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
                                <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-subtle">
                                    <span class="inline-flex items-center gap-1.5 font-medium text-ink-muted">
                                        <span class="h-2 w-2 shrink-0 rounded-full" :class="categoryDot(thread.category_color)" />
                                        {{ thread.category_name }}
                                    </span>
                                    <span
                                        v-if="thread.is_pinned"
                                        class="rounded-full border border-accent-line bg-accent-soft px-2 py-0.5 text-xs font-medium leading-none text-accent-ink"
                                    >
                                        Pinned
                                    </span>
                                    <span>&middot;</span>
                                    <span class="text-ink-muted">{{ thread.author_name }}</span>
                                    <span>&middot;</span>
                                    <span class="whitespace-nowrap">{{ thread.last_activity_human }}</span>
                                </div>

                                <span class="shrink-0 whitespace-nowrap rounded-full border border-line bg-canvas-inset px-2 py-0.5 text-xs font-medium text-ink-muted">
                                    {{ thread.posts_count }} {{ thread.posts_count === 1 ? 'reply' : 'replies' }}
                                </span>
                            </div>
                        </Link>
                    </li>
                </ul>
            </section>

            <!-- Recent Drive Files -->
            <section class="overflow-hidden rounded-md border border-line bg-surface">
                <div class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5">
                    <h3 class="text-sm font-semibold text-ink">Recent Drive Files</h3>
                    <Link href="/drive" class="text-sm font-medium text-link hover:underline">
                        Open Drive
                    </Link>
                </div>

                <div v-if="!recentFiles.length" class="flex flex-col items-center justify-center px-4 py-6 text-center">
                    <svg class="mb-2 h-7 w-7 text-ink-subtle/70" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z" />
                    </svg>
                    <p class="text-sm font-medium text-ink">No files uploaded yet</p>
                    <p class="mt-0.5 text-xs text-ink-subtle">Files you share in Drive will show up here.</p>
                    <Link
                        href="/drive"
                        class="mt-3 rounded-md border border-line bg-btn-bg px-3 py-1.5 text-sm font-medium text-ink transition hover:bg-btn-hover"
                    >
                        Go to Drive
                    </Link>
                </div>

                <ul v-else class="divide-y divide-line">
                    <li
                        v-for="file in recentFiles"
                        :key="file.id"
                        class="flex items-center gap-3 px-4 py-3 transition hover:bg-surface-muted/50"
                    >
                        <span class="min-w-[2.75rem] shrink-0 rounded border border-line bg-canvas-inset px-1.5 py-1 text-center font-mono text-xs font-semibold uppercase text-ink-muted">
                            {{ file.extension.slice(0, 4) }}
                        </span>

                        <Link :href="folderHref(file)" class="min-w-0 flex-1">
                            <p class="truncate text-sm font-semibold text-ink hover:text-link hover:underline">
                                {{ file.original_name }}
                            </p>
                            <p class="mt-0.5 truncate text-xs text-ink-subtle">
                                {{ file.folder_name }} &middot; {{ file.size_human }} &middot;
                                <span class="whitespace-nowrap">{{ file.created_at_human }}</span>
                            </p>
                        </Link>

                        <ActionMenu :items="fileActions(file)" :label="`Actions for ${file.original_name}`" />
                    </li>
                </ul>
            </section>
        </div>

        <!-- Admin Summary Bar (hidden for regular members) -->
        <section
            v-if="isAdmin"
            class="mt-3 overflow-hidden rounded-md border border-line bg-surface"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 bg-canvas-inset px-4 py-2.5 text-sm text-ink-muted">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                    <Link href="/admin/users" class="hover:text-link hover:underline">
                        <strong class="font-semibold text-ink">{{ props.stats.usersCount ?? 0 }}</strong> users
                    </Link>
                    <template v-if="isSuperAdmin">
                        <Link href="/admin/ip-control" class="hover:text-link hover:underline">
                            IP mode: <strong class="font-semibold uppercase text-accent-ink">{{ props.stats.ipMode ?? 'blocklist' }}</strong>
                        </Link>
                        <Link href="/admin/ip-control" class="hover:text-link hover:underline">
                            <strong class="font-semibold text-ink">{{ props.stats.allowedIpsCount ?? 0 }}</strong> allowed /
                            <strong class="font-semibold text-ink">{{ props.stats.blockedIpsCount ?? 0 }}</strong> blocked
                        </Link>
                        <Link
                            v-if="(props.stats.deniedLogsCount ?? 0) > 0"
                            href="/admin/ip-control"
                            class="rounded-full border border-danger-line bg-danger-soft px-2 py-0.5 text-xs font-semibold text-danger"
                        >
                            {{ props.stats.deniedLogsCount }} denied
                        </Link>
                    </template>
                </div>

                <div class="flex items-center gap-3 font-medium">
                    <Link href="/admin/users" class="text-link hover:underline">Users</Link>
                    <Link v-if="isSuperAdmin" href="/admin/ip-control" class="text-link hover:underline">IP Control</Link>
                </div>
            </div>
        </section>
    </AppLayout>
</template>
