<script setup>
defineProps({
    appName: String,
    clientIp: String,
});
</script>

<template>
    <main class="flex min-h-screen items-center justify-center p-6">
        <div class="w-full max-w-md rounded-2xl border border-line bg-surface p-8 shadow-sm">
            <p class="text-xs font-semibold uppercase tracking-widest text-accent-ink">
                Private Tailnet Hub
            </p>
            <h1 class="mt-2 text-2xl font-bold tracking-tight text-ink">
                {{ appName }}
            </h1>
            <p class="mt-2 text-sm text-ink-muted">
                Laravel + Inertia + Vue 3 + Tailwind CSS are up and running.
            </p>
            <div class="mt-5 rounded-lg bg-surface-muted px-4 py-3 font-mono text-xs text-ink-muted">
                Detected IP: {{ clientIp }}
            </div>
        </div>
    </main>
</template>
