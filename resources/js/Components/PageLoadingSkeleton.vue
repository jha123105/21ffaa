<script setup>
defineProps({
    kind: {
        type: String,
        default: 'generic',
    },
    label: {
        type: String,
        default: 'Loading',
    },
    inFullBleed: {
        type: Boolean,
        default: false,
    },
});
</script>

<template>
    <div
        role="status"
        aria-live="polite"
        aria-busy="true"
        class="w-full"
        :class="kind === 'chat' && inFullBleed ? 'h-full' : ''"
    >
        <span class="sr-only">
            {{ label === 'Loading' ? 'Loading page…' : `Loading ${label}…` }}
        </span>

        <!-- Chat Layout Skeleton -->
        <div
            v-if="kind === 'chat'"
            class="grid w-full grid-cols-1 overflow-hidden bg-canvas md:grid-cols-[300px_minmax(0,1fr)]"
            :class="inFullBleed ? 'h-full' : 'h-[calc(100dvh-9rem)] min-h-[420px] rounded-md border border-line'"
        >
            <aside class="hidden flex-col border-r border-line bg-surface p-3 md:flex">
                <div class="gog-skeleton h-8 w-full rounded-md" />
                <div class="mt-3 space-y-2.5">
                    <div v-for="n in 6" :key="n" class="flex items-center gap-2.5 rounded-md p-1.5">
                        <div class="gog-skeleton h-8 w-8 shrink-0 rounded-full" />
                        <div class="min-w-0 flex-1 space-y-1.5">
                            <div class="gog-skeleton h-3 w-28 rounded" />
                            <div class="gog-skeleton h-2.5 w-40 max-w-full rounded" />
                        </div>
                    </div>
                </div>
            </aside>

            <div class="flex min-h-0 min-w-0 flex-col">
                <div class="flex items-center justify-between border-b border-line bg-canvas-inset px-4 py-2.5">
                    <div class="flex items-center gap-2.5">
                        <div class="gog-skeleton h-8 w-8 rounded-full" />
                        <div class="space-y-1.5">
                            <div class="gog-skeleton h-3.5 w-28 rounded" />
                            <div class="gog-skeleton h-2.5 w-16 rounded" />
                        </div>
                    </div>
                    <span class="inline-flex items-center gap-1.5 rounded-full border border-line bg-surface px-2.5 py-1 text-xs font-medium text-ink-muted">
                        <span class="h-3 w-3 animate-spin rounded-full border-2 border-line border-t-accent" />
                        Loading Chat…
                    </span>
                </div>

                <div class="flex-1 space-y-4 overflow-hidden p-4">
                    <div class="flex items-start gap-2.5">
                        <div class="gog-skeleton h-7 w-7 shrink-0 rounded-full" />
                        <div class="gog-skeleton h-14 w-56 max-w-[75%] rounded-2xl" />
                    </div>
                    <div class="flex justify-end">
                        <div class="gog-skeleton h-12 w-48 max-w-[70%] rounded-2xl" />
                    </div>
                    <div class="flex items-start gap-2.5">
                        <div class="gog-skeleton h-7 w-7 shrink-0 rounded-full" />
                        <div class="gog-skeleton h-20 w-72 max-w-[80%] rounded-2xl" />
                    </div>
                    <div class="flex justify-end">
                        <div class="gog-skeleton h-10 w-36 max-w-[65%] rounded-2xl" />
                    </div>
                </div>

                <div class="flex items-center gap-2 border-t border-line bg-canvas-inset px-4 py-2.5">
                    <div class="gog-skeleton h-9 w-9 shrink-0 rounded-md" />
                    <div class="gog-skeleton h-9 flex-1 rounded-md" />
                    <div class="gog-skeleton h-9 w-16 shrink-0 rounded-md" />
                </div>
            </div>
        </div>

        <!-- Non-Chat Pages -->
        <div v-else class="space-y-4">
            <!-- Status indicator bar -->
            <div class="flex items-center justify-between gap-3">
                <span class="inline-flex items-center gap-2 rounded-full border border-line bg-surface px-3 py-1 text-xs font-medium text-ink-muted">
                    <span class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-line border-t-accent" />
                    {{ label === 'Loading' ? 'Loading…' : `Loading ${label}…` }}
                </span>
                <div class="gog-skeleton h-8 w-24 rounded-md" />
            </div>

            <!-- Home / Dashboard -->
            <template v-if="kind === 'dashboard'">
                <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div v-for="n in 4" :key="n" class="rounded-md border border-line bg-surface p-4 space-y-2.5">
                        <div class="gog-skeleton h-3 w-20 rounded" />
                        <div class="gog-skeleton h-7 w-16 rounded" />
                        <div class="gog-skeleton h-2.5 w-28 max-w-full rounded" />
                    </div>
                </div>
                <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                    <div class="space-y-3 rounded-md border border-line bg-surface p-4 lg:col-span-2">
                        <div class="gog-skeleton h-4 w-36 rounded" />
                        <div v-for="n in 5" :key="n" class="flex items-center gap-3 border-t border-line pt-3">
                            <div class="gog-skeleton h-8 w-8 shrink-0 rounded-md" />
                            <div class="min-w-0 flex-1 space-y-1.5">
                                <div class="gog-skeleton h-3.5 w-3/5 rounded" />
                                <div class="gog-skeleton h-2.5 w-2/5 rounded" />
                            </div>
                        </div>
                    </div>
                    <div class="space-y-3 rounded-md border border-line bg-surface p-4">
                        <div class="gog-skeleton h-4 w-28 rounded" />
                        <div v-for="n in 4" :key="n" class="gog-skeleton h-10 w-full rounded-md" />
                    </div>
                </div>
            </template>

            <!-- Drive -->
            <template v-else-if="kind === 'drive'">
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-line bg-surface p-3">
                    <div class="gog-skeleton h-8 w-56 max-w-full rounded-md" />
                    <div class="flex gap-2">
                        <div class="gog-skeleton h-8 w-20 rounded-md" />
                        <div class="gog-skeleton h-8 w-24 rounded-md" />
                    </div>
                </div>
                <div class="overflow-hidden rounded-md border border-line bg-surface">
                    <div class="border-b border-line bg-canvas-inset px-4 py-2.5">
                        <div class="gog-skeleton h-3 w-40 rounded" />
                    </div>
                    <div v-for="n in 7" :key="n" class="flex items-center gap-3 border-t border-line px-4 py-3 first:border-t-0">
                        <div class="gog-skeleton h-8 w-8 shrink-0 rounded" />
                        <div class="min-w-0 flex-1 space-y-1.5">
                            <div class="gog-skeleton h-3.5 w-52 max-w-[80%] rounded" />
                            <div class="gog-skeleton h-2.5 w-28 rounded" />
                        </div>
                        <div class="gog-skeleton hidden h-3 w-16 rounded sm:block" />
                        <div class="gog-skeleton h-7 w-7 shrink-0 rounded-md" />
                    </div>
                </div>
            </template>

            <!-- Forum -->
            <template v-else-if="kind === 'forum'">
                <div class="flex flex-wrap gap-2">
                    <div v-for="n in 4" :key="n" class="gog-skeleton h-8 w-20 rounded-full" />
                </div>
                <div class="overflow-hidden rounded-md border border-line bg-surface">
                    <div v-for="n in 6" :key="n" class="flex items-start gap-3 border-t border-line p-4 first:border-t-0">
                        <div class="gog-skeleton h-9 w-9 shrink-0 rounded-full" />
                        <div class="min-w-0 flex-1 space-y-2">
                            <div class="gog-skeleton h-4 w-3/4 rounded" />
                            <div class="gog-skeleton h-3 w-1/2 rounded" />
                            <div class="flex gap-2">
                                <div class="gog-skeleton h-5 w-16 rounded-full" />
                                <div class="gog-skeleton h-5 w-14 rounded-full" />
                            </div>
                        </div>
                    </div>
                </div>
            </template>

            <!-- Settings -->
            <template v-else-if="kind === 'settings'">
                <div v-for="n in 3" :key="n" class="space-y-4 rounded-md border border-line bg-surface p-4 sm:p-5">
                    <div class="space-y-1.5 border-b border-line pb-3">
                        <div class="gog-skeleton h-4 w-44 rounded" />
                        <div class="gog-skeleton h-3 w-72 max-w-full rounded" />
                    </div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="space-y-1.5">
                            <div class="gog-skeleton h-3 w-24 rounded" />
                            <div class="gog-skeleton h-9 w-full rounded-md" />
                        </div>
                        <div class="space-y-1.5">
                            <div class="gog-skeleton h-3 w-28 rounded" />
                            <div class="gog-skeleton h-9 w-full rounded-md" />
                        </div>
                    </div>
                    <div class="gog-skeleton h-8 w-28 rounded-md" />
                </div>
            </template>

            <!-- Users / IP Control -->
            <template v-else-if="kind === 'users' || kind === 'ip-control'">
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <div v-for="n in 3" :key="n" class="space-y-2 rounded-md border border-line bg-surface p-3.5">
                        <div class="gog-skeleton h-3 w-20 rounded" />
                        <div class="gog-skeleton h-6 w-12 rounded" />
                    </div>
                </div>
                <div class="overflow-hidden rounded-md border border-line bg-surface">
                    <div v-for="n in 6" :key="n" class="flex items-center justify-between gap-3 border-t border-line px-4 py-3 first:border-t-0">
                        <div class="flex min-w-0 items-center gap-3">
                            <div class="gog-skeleton h-8 w-8 shrink-0 rounded-full" />
                            <div class="min-w-0 space-y-1.5">
                                <div class="gog-skeleton h-3.5 w-36 rounded" />
                                <div class="gog-skeleton h-2.5 w-24 rounded" />
                            </div>
                        </div>
                        <div class="gog-skeleton h-6 w-20 rounded-full" />
                    </div>
                </div>
            </template>

            <!-- Generic Fallback -->
            <template v-else>
                <div class="space-y-3 rounded-md border border-line bg-surface p-5">
                    <div class="gog-skeleton h-5 w-48 rounded" />
                    <div class="gog-skeleton h-3.5 w-full rounded" />
                    <div class="gog-skeleton h-3.5 w-11/12 rounded" />
                    <div class="gog-skeleton h-3.5 w-3/4 rounded" />
                </div>
                <div class="space-y-3 rounded-md border border-line bg-surface p-5">
                    <div class="gog-skeleton h-4 w-36 rounded" />
                    <div v-for="n in 4" :key="n" class="gog-skeleton h-10 w-full rounded-md" />
                </div>
            </template>
        </div>
    </div>
</template>
