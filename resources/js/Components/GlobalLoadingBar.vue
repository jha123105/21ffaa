<script setup>
import { usePageLoading } from '@/composables/usePageLoading';

const { barVisible, barProgress, barDone } = usePageLoading();
</script>

<template>
    <Teleport to="body">
        <div
            v-if="barVisible"
            aria-hidden="true"
            class="pointer-events-none fixed inset-x-0 top-0 z-[100] h-[3px] overflow-hidden"
            :class="barDone ? 'opacity-0 transition-opacity duration-200' : 'opacity-100'"
        >
            <div
                class="h-full transition-[width] duration-200 ease-out"
                :style="{
                    width: `${barProgress}%`,
                    backgroundColor: 'var(--gog-accent)',
                    boxShadow: '0 0 8px color-mix(in srgb, var(--gog-accent) 70%, transparent)',
                }"
            />
        </div>
    </Teleport>
</template>
