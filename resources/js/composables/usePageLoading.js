import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';

const showSkeleton = ref(false);
const targetPath = ref('');
const barVisible = ref(false);
const barProgress = ref(0);
const barDone = ref(false);

let initialized = false;
let skeletonDelayTimer = null;
let skeletonHideTimer = null;
let skeletonShownAt = 0;

let barDelayTimer = null;
let barTrickleTimer = null;
let barHideTimer = null;

let activeBarCount = 0;
let activeNavCount = 0;

const BAR_DELAY_MS = 70;
const SKELETON_DELAY_MS = 110;
const MIN_SKELETON_MS = 180;

function extractPathname(rawUrl) {
    if (!rawUrl) return '';
    try {
        if (typeof rawUrl === 'string') {
            return new URL(rawUrl, window.location.origin).pathname;
        }
        if (typeof rawUrl.pathname === 'string') {
            return rawUrl.pathname;
        }
        return new URL(String(rawUrl), window.location.origin).pathname;
    } catch {
        return '';
    }
}

export function resolveRouteMeta(pathname) {
    const clean = (pathname || '/').replace(/\/+$/, '') || '/';
    if (clean === '/' || clean === '/dashboard') {
        return { kind: 'dashboard', label: 'Home' };
    }
    if (clean === '/drive' || clean.startsWith('/drive/')) {
        return { kind: 'drive', label: 'Drive' };
    }
    if (clean === '/forum' || clean.startsWith('/forum/')) {
        return { kind: 'forum', label: 'Forum' };
    }
    if (clean === '/chat' || clean.startsWith('/chat/')) {
        return { kind: 'chat', label: 'Chat' };
    }
    if (clean === '/settings' || clean.startsWith('/settings/')) {
        return { kind: 'settings', label: 'Settings' };
    }
    if (clean === '/admin/users' || clean.startsWith('/admin/users/')) {
        return { kind: 'users', label: 'Users' };
    }
    if (clean === '/admin/ip-control' || clean.startsWith('/admin/ip-control/')) {
        return { kind: 'ip-control', label: 'IP Control' };
    }
    return { kind: 'generic', label: 'Loading' };
}

function isIgnoredVisit(visit) {
    return Boolean(visit?.prefetch || visit?.async);
}

function isFullNavVisit(visit) {
    if (!visit || isIgnoredVisit(visit)) return false;
    const method = String(visit.method ?? 'get').toLowerCase();
    if (method !== 'get') return false;
    if (visit.preserveState === true) return false;
    if (Array.isArray(visit.only) && visit.only.length > 0) return false;
    if (Array.isArray(visit.except) && visit.except.length > 0) return false;
    return Boolean(extractPathname(visit.url));
}

function startBar() {
    window.clearTimeout(barHideTimer);
    barDone.value = false;

    if (barVisible.value) return;

    window.clearTimeout(barDelayTimer);
    barDelayTimer = window.setTimeout(() => {
        barVisible.value = true;
        barProgress.value = 14;
        window.clearInterval(barTrickleTimer);
        barTrickleTimer = window.setInterval(() => {
            if (barProgress.value < 55) {
                barProgress.value += Math.random() * 10 + 4;
            } else if (barProgress.value < 82) {
                barProgress.value += Math.random() * 4 + 1;
            } else if (barProgress.value < 92) {
                barProgress.value += 0.5;
            }
            barProgress.value = Math.min(92, barProgress.value);
        }, 180);
    }, BAR_DELAY_MS);
}

function finishBar() {
    window.clearTimeout(barDelayTimer);
    window.clearInterval(barTrickleTimer);
    barTrickleTimer = null;

    if (!barVisible.value) {
        barProgress.value = 0;
        barDone.value = false;
        return;
    }

    barProgress.value = 100;
    barDone.value = true;
    window.clearTimeout(barHideTimer);
    barHideTimer = window.setTimeout(() => {
        barVisible.value = false;
        barProgress.value = 0;
        barDone.value = false;
    }, 220);
}

function startSkeleton(pathname) {
    window.clearTimeout(skeletonHideTimer);
    targetPath.value = pathname;

    if (showSkeleton.value) return;

    window.clearTimeout(skeletonDelayTimer);
    skeletonDelayTimer = window.setTimeout(() => {
        showSkeleton.value = true;
        skeletonShownAt = Date.now();
        if (typeof window !== 'undefined' && window.scrollY > 120) {
            window.scrollTo({ top: 0, behavior: 'auto' });
        }
    }, SKELETON_DELAY_MS);
}

function finishSkeleton() {
    window.clearTimeout(skeletonDelayTimer);
    skeletonDelayTimer = null;

    if (!showSkeleton.value) {
        targetPath.value = '';
        return;
    }

    const elapsed = Date.now() - skeletonShownAt;
    const remaining = Math.max(0, MIN_SKELETON_MS - elapsed);

    window.clearTimeout(skeletonHideTimer);
    skeletonHideTimer = window.setTimeout(() => {
        showSkeleton.value = false;
        targetPath.value = '';
    }, remaining);
}

function resetAll() {
    activeBarCount = 0;
    activeNavCount = 0;
    window.clearTimeout(skeletonDelayTimer);
    window.clearTimeout(skeletonHideTimer);
    window.clearTimeout(barDelayTimer);
    window.clearInterval(barTrickleTimer);
    window.clearTimeout(barHideTimer);
    showSkeleton.value = false;
    targetPath.value = '';
    barVisible.value = false;
    barProgress.value = 0;
    barDone.value = false;
}

export function initPageLoading() {
    if (initialized || typeof window === 'undefined') return;
    initialized = true;

    router.on('start', (event) => {
        const visit = event?.detail?.visit;
        if (isIgnoredVisit(visit)) return;

        activeBarCount += 1;
        startBar();

        if (isFullNavVisit(visit)) {
            activeNavCount += 1;
            startSkeleton(extractPathname(visit.url));
        }
    });

    router.on('finish', (event) => {
        const visit = event?.detail?.visit;
        if (isIgnoredVisit(visit)) return;

        activeBarCount = Math.max(0, activeBarCount - 1);
        const fullNav = isFullNavVisit(visit);
        if (fullNav) {
            activeNavCount = Math.max(0, activeNavCount - 1);
        }

        if (visit?.interrupted) return;

        if (activeBarCount === 0) {
            finishBar();
        }
        if (fullNav && activeNavCount === 0) {
            finishSkeleton();
        }
    });

    router.on('invalid', resetAll);
    router.on('exception', resetAll);
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) resetAll();
    });
}

export function usePageLoading() {
    const targetMeta = computed(() => resolveRouteMeta(targetPath.value));

    return {
        showSkeleton,
        targetPath,
        targetMeta,
        barVisible,
        barProgress,
        barDone,
    };
}
