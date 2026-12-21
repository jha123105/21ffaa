<script setup>
import { Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';

defineProps({
    title: String,
    badge: String,
    description: String,
});
</script>

<template>
    <AppLayout :title="title">
        <div class="rounded-2xl border border-dashed border-line bg-surface p-10 text-center shadow-xs">
            <span class="inline-flex rounded-full bg-accent-soft px-3 py-1 text-xs font-semibold text-accent-ink">
                {{ badge }}
            </span>
            <h2 class="mt-4 text-xl font-bold text-ink">
                {{ title }}
            </h2>
            <p class="mx-auto mt-2 max-w-lg text-sm text-ink-muted">
                {{ description }}
            </p>
            <Link
                href="/dashboard"
                class="mt-6 inline-flex items-center rounded-lg border border-line bg-surface px-4 py-2 text-sm font-medium text-ink-muted hover:bg-surface-muted/70"
            >
                Back to Dashboard
            </Link>
        </div>
    </AppLayout>
</template>
