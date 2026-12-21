<script setup>
import { computed } from 'vue';

const props = defineProps({
    name: {
        type: String,
        default: 'G',
    },
    seed: {
        type: String,
        default: '',
    },
    size: {
        type: String,
        default: 'md', // xs | sm | md | lg
    },
});

const palettes = [
    'bg-emerald-100 text-emerald-900 dark:bg-emerald-900/50 dark:text-emerald-200',
    'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-200',
    'bg-teal-100 text-teal-900 dark:bg-teal-900/50 dark:text-teal-200',
    'bg-orange-100 text-orange-900 dark:bg-orange-900/50 dark:text-orange-200',
    'bg-sky-100 text-sky-900 dark:bg-sky-900/50 dark:text-sky-200',
    'bg-rose-100 text-rose-900 dark:bg-rose-900/50 dark:text-rose-200',
    'bg-stone-200 text-stone-800 dark:bg-stone-700/70 dark:text-stone-200',
];

const colorClass = computed(() => {
    const key = String(props.seed || props.name || 'g').toLowerCase();
    let hash = 0;
    for (let i = 0; i < key.length; i++) {
        hash = (hash * 31 + key.charCodeAt(i)) >>> 0;
    }
    return palettes[hash % palettes.length];
});

const initials = computed(() => {
    const parts = String(props.name || 'G').trim().split(/\s+/).filter(Boolean);
    if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
    }
    return (parts[0]?.[0] ?? 'G').toUpperCase();
});

const sizeClass = computed(() => {
    if (props.size === 'xs') return 'h-6 w-6 text-xs';
    if (props.size === 'sm') return 'h-8 w-8 text-xs';
    if (props.size === 'lg') return 'h-11 w-11 text-sm';
    return 'h-9 w-9 text-xs';
});
</script>

<template>
    <span
        class="inline-flex shrink-0 select-none items-center justify-center rounded-full font-bold tracking-tight"
        :class="[sizeClass, colorClass]"
        aria-hidden="true"
    >
        {{ initials }}
    </span>
</template>
