<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import ActionMenu from '@/Components/ActionMenu.vue';
import BrandLogo from '@/Components/BrandLogo.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import PageLoadingSkeleton from '@/Components/PageLoadingSkeleton.vue';
import UserAvatar from '@/Components/UserAvatar.vue';
import { useConfirm } from '@/composables/useConfirm';
import { usePageLoading } from '@/composables/usePageLoading';
import { useTheme } from '@/composables/useTheme';

const props = defineProps({
    title: {
        type: String,
        default: 'Home',
    },
    fullBleed: {
        type: Boolean,
        default: false,
    },
});

const page = usePage();
const { isDark, syncTheme, toggleTheme } = useTheme();
const { confirm } = useConfirm();
const { showSkeleton, targetPath, targetMeta } = usePageLoading();
const accountSheetOpen = ref(false);
const noticeDismissed = ref(false);

const user = computed(() => page.props.auth?.user ?? null);
const appName = computed(() => page.props.appName ?? 'Cavern of Gianne');
const hubNotice = computed(() => page.props.hub?.notice ?? '');
const clientIp = computed(() => page.props.clientIp ?? 'Unknown');

const roles = computed(() => user.value?.roles ?? []);
const isSuperAdmin = computed(() => roles.value.includes('super-admin'));
const isAdmin = computed(() => isSuperAdmin.value || roles.value.includes('admin'));

const visibleSuccess = ref('');
const visibleError = ref('');
let toastTimer = null;

watch(
    () => page.props.flash,
    (flash) => {
        if (toastTimer) {
            window.clearTimeout(toastTimer);
            toastTimer = null;
        }
        visibleSuccess.value = flash?.success ?? '';
        visibleError.value = flash?.error ?? '';

        if (visibleSuccess.value) {
            toastTimer = window.setTimeout(() => {
                visibleSuccess.value = '';
            }, 4000);
        }
    },
    { immediate: true, deep: true }
);

const desktopTabs = computed(() => {
    const items = [
        { name: 'Overview', href: '/dashboard', icon: 'home' },
        { name: 'Drive', href: '/drive', icon: 'folder' },
        { name: 'Forum', href: '/forum', icon: 'forum' },
        { name: 'Chat', href: '/chat', icon: 'chat' },
    ];
    if (isAdmin.value) {
        items.push({ name: 'Users', href: '/admin/users', icon: 'users' });
    }
    if (isSuperAdmin.value) {
        items.push({ name: 'IP Control', href: '/admin/ip-control', icon: 'shield' });
    }
    items.push({ name: 'Settings', href: '/settings', icon: 'settings' });
    return items;
});

const mobileTabs = [
    { name: 'Home', href: '/dashboard', icon: 'home' },
    { name: 'Drive', href: '/drive', icon: 'folder' },
    { name: 'Forum', href: '/forum', icon: 'forum' },
    { name: 'Chat', href: '/chat', icon: 'chat' },
    { name: 'Settings', href: '/settings', icon: 'settings' },
];

const isActive = (href) => {
    const current = (targetPath.value || page.url).split('?')[0];
    if (href === '/dashboard') return current === '/dashboard' || current === '/';
    return current === href || current.startsWith(`${href}/`);
};

const displayTitle = computed(() =>
    showSkeleton.value && targetMeta.value.kind !== 'generic'
        ? targetMeta.value.label
        : props.title
);

const roleBadgeClass = computed(() => {
    if (isSuperAdmin.value) {
        return 'bg-accent-soft text-accent-ink border-accent-line';
    }
    if (isAdmin.value) {
        return 'bg-amber-50 text-amber-800 border-amber-200 dark:bg-amber-950/50 dark:text-amber-300 dark:border-amber-800/60';
    }
    return 'bg-surface-muted text-ink-muted border-line';
});

const logout = async () => {
    accountSheetOpen.value = false;
    const ok = await confirm({
        title: 'Sign out?',
        message: `You will need to sign in again to access ${appName.value}.`,
        confirmText: 'Sign out',
        variant: 'warning',
    });
    if (!ok) return;
    router.post('/logout');
};

const desktopAccountItems = computed(() => [
    { label: `@${user.value?.username ?? 'guest'} · ${user.value?.roleLabel ?? 'Member'}`, disabled: true },
    { divider: true },
    { label: 'Settings', href: '/settings' },
    { label: 'Users', href: '/admin/users', show: isAdmin.value },
    { label: 'IP Control', href: '/admin/ip-control', show: isSuperAdmin.value },
    { label: isDark.value ? 'Switch to Light mode' : 'Switch to Dark mode', onClick: toggleTheme },
    { divider: true },
    { label: `IP: ${clientIp.value}`, disabled: true },
    { divider: true },
    { label: 'Sign out', danger: true, onClick: logout },
]);

onMounted(() => {
    syncTheme();
});
</script>

<template>
    <Head :title="title" />

    <div class="min-h-screen bg-canvas text-ink">
        <!-- GitHub Global Top Bar -->
        <header class="sticky top-0 z-30 border-b border-line bg-header-bg">
            <div class="flex h-12 items-center justify-between gap-2 px-3 sm:px-5 lg:h-14 lg:px-6">
                <!-- Brand + Breadcrumb -->
                <div class="flex min-w-0 items-center gap-2">
                    <Link
                        href="/dashboard"
                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-ink transition hover:bg-surface-muted"
                        :aria-label="appName"
                    >
                        <BrandLogo size-class="h-6 w-6" />
                    </Link>

                    <div class="flex min-w-0 items-center gap-1.5 text-base">
                        <Link
                            href="/dashboard"
                            class="hidden truncate font-medium text-ink-muted hover:text-ink sm:inline"
                        >
                            {{ appName }}
                        </Link>
                        <span class="hidden text-ink-subtle sm:inline">/</span>
                        <h1 class="inline-flex min-w-0 items-center gap-2 truncate font-semibold text-ink">
                            <span class="truncate">{{ displayTitle }}</span>
                            <span
                                v-if="showSkeleton"
                                class="h-3.5 w-3.5 shrink-0 animate-spin rounded-full border-2 border-line border-t-accent"
                                aria-hidden="true"
                            />
                        </h1>
                    </div>
                </div>

                <!-- Right Controls -->
                <div class="flex shrink-0 items-center gap-1.5">
                    <div v-show="!showSkeleton" class="flex items-center gap-1.5">
                        <slot name="actions" />
                    </div>

                    <button
                        type="button"
                        @click="toggleTheme"
                        :title="isDark ? 'Switch to GitHub Light' : 'Switch to GitHub Dark'"
                        class="inline-flex h-8 w-8 items-center justify-center rounded-md border border-line bg-btn-bg text-ink-muted transition hover:bg-btn-hover hover:text-ink"
                        :aria-label="isDark ? 'Light mode' : 'Dark mode'"
                    >
                        <svg v-if="isDark" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2m0 14v2m9-9h-2M5 12H3m15.36-6.36-1.41 1.41M7.05 16.95l-1.41 1.41m12.72 0-1.41-1.41M7.05 7.05 5.64 5.64M16 12a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" />
                        </svg>
                        <svg v-else class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 12.79A9 9 0 1 1 11.21 3a7 7 0 0 0 9.79 9.79Z" />
                        </svg>
                    </button>

                    <!-- Desktop: Avatar + 3-dots account menu -->
                    <div class="hidden items-center gap-1 lg:flex">
                        <Link href="/settings" class="rounded-full" :title="user?.name">
                            <UserAvatar :name="user?.name ?? 'G'" :seed="user?.username ?? ''" :src="user?.avatar_url ?? ''" size="xs" />
                        </Link>
                        <ActionMenu :items="desktopAccountItems" label="Account menu" />
                    </div>

                    <!-- Mobile: Avatar opens sheet -->
                    <button
                        type="button"
                        @click="accountSheetOpen = true"
                        class="inline-flex h-8 w-8 shrink-0 items-center justify-center overflow-hidden rounded-full ring-1 ring-line transition hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent lg:hidden"
                        aria-label="Open account menu"
                    >
                        <UserAvatar :name="user?.name ?? 'G'" :seed="user?.username ?? ''" :src="user?.avatar_url ?? ''" size="sm" />
                    </button>
                </div>
            </div>

            <!-- GitHub Horizontal Underline Tabs (Desktop) -->
            <nav class="hidden overflow-x-auto px-4 lg:flex lg:items-center lg:gap-1 lg:px-6" aria-label="Primary">
                <Link
                    v-for="tab in desktopTabs"
                    :key="tab.href"
                    :href="tab.href"
                    class="relative inline-flex shrink-0 items-center gap-1.5 rounded-t-md px-3 py-2 text-sm transition hover:bg-surface-muted/70"
                    :class="isActive(tab.href) ? 'font-semibold text-ink' : 'font-normal text-ink-muted hover:text-ink'"
                >
                    <svg v-if="tab.icon === 'home'" class="h-4 w-4 opacity-75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1v-9.5Z" />
                    </svg>
                    <svg v-else-if="tab.icon === 'folder'" class="h-4 w-4 opacity-75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z" />
                    </svg>
                    <svg v-else-if="tab.icon === 'forum'" class="h-4 w-4 opacity-75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M7 8h10M7 12h6m-2 8-4-4H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-4l-4 4Z" />
                    </svg>
                    <svg v-else-if="tab.icon === 'chat'" class="h-4 w-4 opacity-75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.86 9.86 0 0 1-4-.8L3 20l1.2-3.6A7.58 7.58 0 0 1 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8Z" />
                    </svg>
                    <svg v-else-if="tab.icon === 'users'" class="h-4 w-4 opacity-75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M17 20v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2m18 0v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" />
                    </svg>
                    <svg v-else-if="tab.icon === 'shield'" class="h-4 w-4 opacity-75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 3 4 7v5c0 5 3.4 9.5 8 10 4.6-.5 8-5 8-10V7l-8-4Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="m9.5 12 1.8 1.8L15 10" />
                    </svg>
                    <svg v-else class="h-4 w-4 opacity-75" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 0 0 2.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 0 0 1.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 0 0-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 0 0-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 0 0-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 0 0-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 0 0 1.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                    </svg>
                    <span>{{ tab.name }}</span>
                    <span
                        v-if="isActive(tab.href)"
                        class="absolute inset-x-1 bottom-0 h-0.5 rounded-full bg-nav-indicator"
                    />
                </Link>
            </nav>
        </header>

        <!-- Optional Hub Notice Banner (configured in Settings -> Hub Admin) -->
        <div
            v-if="hubNotice && !noticeDismissed"
            class="flex items-center justify-between gap-2 border-b border-line bg-accent-soft px-3 py-1.5 text-sm font-medium text-accent-ink sm:px-5 lg:px-6"
        >
            <span class="truncate">{{ hubNotice }}</span>
            <button type="button" @click="noticeDismissed = true" class="shrink-0 opacity-75 hover:opacity-100" aria-label="Dismiss notice">&#10005;</button>
        </div>

        <!-- Floating Toasts (zero layout shift) -->
        <div
            v-if="visibleSuccess || visibleError"
            class="pointer-events-none fixed right-3 top-14 z-50 flex max-w-sm flex-col gap-2 sm:right-5 lg:top-24"
        >
            <div
                v-if="visibleSuccess"
                role="status"
                class="pointer-events-auto flex items-center justify-between gap-3 rounded-md border border-accent-line bg-surface px-3 py-2 text-sm font-medium text-accent-ink shadow-lg"
            >
                <span>{{ visibleSuccess }}</span>
                <button type="button" @click="visibleSuccess = ''" class="shrink-0 opacity-70 hover:opacity-100" aria-label="Dismiss">&#10005;</button>
            </div>
            <div
                v-if="visibleError"
                role="alert"
                class="pointer-events-auto flex items-center justify-between gap-3 rounded-md border border-danger-line bg-danger-soft px-3 py-2 text-sm font-medium text-danger shadow-lg"
            >
                <span>{{ visibleError }}</span>
                <button type="button" @click="visibleError = ''" class="shrink-0 opacity-70 hover:opacity-100" aria-label="Dismiss">&#10005;</button>
            </div>
        </div>

        <!-- Main Content (100% viewport width, compact padding) -->
        <main
            v-if="props.fullBleed"
            class="h-[calc(100dvh-3rem-3.5rem-env(safe-area-inset-bottom))] w-full overflow-hidden lg:h-[calc(100dvh-5.85rem)]"
        >
            <div v-show="!showSkeleton" class="h-full w-full">
                <slot />
            </div>
            <div
                v-if="showSkeleton"
                class="h-full w-full"
                :class="targetMeta.kind === 'chat' ? '' : 'overflow-y-auto px-3 pt-3 pb-4 sm:px-5 lg:px-6 lg:pt-4'"
            >
                <PageLoadingSkeleton
                    :kind="targetMeta.kind"
                    :label="targetMeta.label"
                    :in-full-bleed="true"
                />
            </div>
        </main>
        <main
            v-else
            class="w-full px-3 pb-[calc(4.5rem+env(safe-area-inset-bottom))] pt-3 sm:px-5 lg:px-6 lg:pb-8 lg:pt-4"
        >
            <div v-show="!showSkeleton">
                <slot />
            </div>
            <PageLoadingSkeleton
                v-if="showSkeleton"
                :kind="targetMeta.kind"
                :label="targetMeta.label"
                :in-full-bleed="false"
            />
        </main>

        <!-- Mobile Bottom Navigation Bar (5 clean tabs) -->
        <nav
            class="fixed inset-x-0 bottom-0 z-30 border-t border-line bg-header-bg/95 pb-[env(safe-area-inset-bottom)] backdrop-blur-md lg:hidden"
            aria-label="Mobile navigation"
        >
            <div class="grid h-14 grid-cols-5 items-center">
                <Link
                    v-for="item in mobileTabs"
                    :key="item.href"
                    :href="item.href"
                    class="relative flex h-full flex-col items-center justify-center gap-0.5 text-xs font-medium transition"
                    :class="isActive(item.href) ? 'font-semibold text-ink' : 'text-ink-subtle'"
                >
                    <span
                        v-if="isActive(item.href)"
                        class="absolute inset-x-3 top-0 h-0.5 rounded-full bg-nav-indicator"
                    />
                    <svg v-if="item.icon === 'home'" class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1v-9.5Z" />
                    </svg>
                    <svg v-else-if="item.icon === 'folder'" class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z" />
                    </svg>
                    <svg v-else-if="item.icon === 'forum'" class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M7 8h10M7 12h6m-2 8-4-4H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-4l-4 4Z" />
                    </svg>
                    <svg v-else-if="item.icon === 'chat'" class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.86 9.86 0 0 1-4-.8L3 20l1.2-3.6A7.58 7.58 0 0 1 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8Z" />
                    </svg>
                    <svg v-else class="h-[18px] w-[18px]" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 0 0 2.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 0 0 1.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 0 0-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 0 0-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 0 0-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 0 0-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 0 0 1.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                    </svg>
                    <span>{{ item.name }}</span>
                </Link>
            </div>
        </nav>

        <!-- Mobile Account & Admin Drawer -->
        <div
            v-if="accountSheetOpen"
            class="fixed inset-0 z-50 flex items-end bg-black/55 backdrop-blur-xs lg:hidden"
            @click.self="accountSheetOpen = false"
        >
            <div class="w-full rounded-t-xl border-t border-line bg-surface px-4 pb-[calc(1rem+env(safe-area-inset-bottom))] pt-2.5 shadow-2xl">
                <div class="mx-auto mb-3 h-1 w-10 rounded-full bg-line" />

                <div class="flex items-center gap-3 rounded-md border border-line bg-canvas p-3">
                    <UserAvatar :name="user?.name ?? 'G'" :seed="user?.username ?? ''" :src="user?.avatar_url ?? ''" size="md" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-semibold text-ink">{{ user?.name }}</p>
                        <p class="truncate font-mono text-xs text-ink-subtle">@{{ user?.username }}</p>
                    </div>
                    <span class="shrink-0 rounded-full border px-2 py-0.5 text-xs font-semibold" :class="roleBadgeClass">
                        {{ user?.roleLabel }}
                    </span>
                </div>

                <div class="mt-2.5 flex items-center justify-between rounded-md border border-line px-3 py-2 text-xs text-ink-muted">
                    <span>Tailnet IP</span>
                    <span class="font-mono text-ink">{{ clientIp }}</span>
                </div>

                <div class="mt-3 space-y-1">
                    <Link
                        href="/settings"
                        @click="accountSheetOpen = false"
                        class="flex items-center justify-between rounded-md border border-line bg-btn-bg px-3 py-2 text-sm font-medium text-ink"
                    >
                        <span>Settings</span>
                        <span class="text-ink-subtle">&rsaquo;</span>
                    </Link>
                    <Link
                        v-if="isAdmin"
                        href="/admin/users"
                        @click="accountSheetOpen = false"
                        class="flex items-center justify-between rounded-md border border-line bg-btn-bg px-3 py-2 text-sm font-medium text-ink"
                    >
                        <span>Users</span>
                        <span class="text-ink-subtle">&rsaquo;</span>
                    </Link>
                    <Link
                        v-if="isSuperAdmin"
                        href="/admin/ip-control"
                        @click="accountSheetOpen = false"
                        class="flex items-center justify-between rounded-md border border-line bg-btn-bg px-3 py-2 text-sm font-medium text-ink"
                    >
                        <span>IP Control</span>
                        <span class="text-ink-subtle">&rsaquo;</span>
                    </Link>
                </div>

                <div class="mt-3 grid grid-cols-2 gap-2">
                    <button
                        type="button"
                        @click="accountSheetOpen = false"
                        class="rounded-md border border-line bg-btn-bg px-4 py-2 text-sm font-medium text-ink"
                    >
                        Close
                    </button>
                    <button
                        type="button"
                        @click="logout"
                        class="rounded-md border border-danger-line bg-danger-soft px-4 py-2 text-sm font-semibold text-danger"
                    >
                        Sign out
                    </button>
                </div>
            </div>
        </div>

        <ConfirmModal />
    </div>
</template>
