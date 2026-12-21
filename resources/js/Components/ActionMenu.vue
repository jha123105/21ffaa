<script setup>
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { Link } from '@inertiajs/vue3';

const props = defineProps({
    items: {
        type: Array,
        default: () => [],
    },
    label: {
        type: String,
        default: 'Actions',
    },
    buttonClass: {
        type: String,
        default: '',
    },
    align: {
        type: String,
        default: 'right',
    },
});

const open = ref(false);
const triggerEl = ref(null);
const menuEl = ref(null);
const coords = ref({ top: 0, left: 0 });

const visibleItems = computed(() =>
    props.items.filter((item) => item && item.show !== false)
);

const updatePosition = async () => {
    await nextTick();
    if (!triggerEl.value || !menuEl.value) return;

    const triggerRect = triggerEl.value.getBoundingClientRect();
    const menuWidth = menuEl.value.offsetWidth || 176;
    const menuHeight = menuEl.value.offsetHeight || 160;

    let left = props.align === 'left' ? triggerRect.left : triggerRect.right - menuWidth;
    if (left < 8) left = 8;
    if (left + menuWidth > window.innerWidth - 8) {
        left = Math.max(8, window.innerWidth - menuWidth - 8);
    }

    const spaceBelow = window.innerHeight - triggerRect.bottom;
    let top =
        spaceBelow < menuHeight + 12 && triggerRect.top > menuHeight + 12
            ? triggerRect.top - menuHeight - 4
            : triggerRect.bottom + 4;

    if (top < 8) top = 8;

    coords.value = { top, left };
};

const close = () => {
    if (!open.value) return;
    open.value = false;
    window.removeEventListener('click', onOutsideClick, true);
    window.removeEventListener('keydown', onKeydown);
    window.removeEventListener('scroll', close, true);
    window.removeEventListener('resize', close);
};

const onOutsideClick = (event) => {
    if (triggerEl.value?.contains(event.target)) return;
    if (menuEl.value?.contains(event.target)) return;
    close();
};

const onKeydown = (event) => {
    if (event.key === 'Escape') close();
};

const toggle = async () => {
    if (open.value) {
        close();
        return;
    }

    open.value = true;
    await updatePosition();

    window.addEventListener('click', onOutsideClick, true);
    window.addEventListener('keydown', onKeydown);
    window.addEventListener('scroll', close, true);
    window.addEventListener('resize', close);
};

const runItem = (item) => {
    if (item.disabled) return;
    close();
    if (typeof item.onClick === 'function') {
        item.onClick();
    }
};

onBeforeUnmount(() => {
    close();
});
</script>

<template>
    <div class="inline-flex">
        <button
            ref="triggerEl"
            type="button"
            @click.stop="toggle"
            :aria-label="label"
            :aria-expanded="open"
            class="inline-flex h-8 w-8 items-center justify-center rounded-md border border-transparent text-ink-muted transition hover:border-line hover:bg-surface-muted hover:text-ink"
            :class="[open ? 'border-line bg-surface-muted text-ink' : '', buttonClass]"
        >
            <svg class="h-4 w-4" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                <path d="M8 9a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3ZM1.5 9a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Zm13 0a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z" />
            </svg>
        </button>

        <Teleport to="body">
            <div
                v-if="open"
                ref="menuEl"
                role="menu"
                class="fixed z-[100] min-w-48 max-w-72 rounded-md border border-line bg-surface py-1 shadow-xl"
                :style="{ top: `${coords.top}px`, left: `${coords.left}px` }"
                @click.stop
            >
                <template v-for="(item, idx) in visibleItems" :key="idx">
                    <div v-if="item.divider" class="my-1 border-t border-line" />

                    <a
                        v-else-if="item.href && (item.download || item.external)"
                        :href="item.href"
                        :download="item.download ? '' : null"
                        :target="item.external ? '_blank' : null"
                        :rel="item.external ? 'noopener noreferrer' : null"
                        role="menuitem"
                        @click="close"
                        class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm font-medium transition hover:bg-surface-muted"
                        :class="item.danger ? 'text-danger hover:bg-danger-soft' : 'text-ink'"
                    >
                        <span>{{ item.label }}</span>
                    </a>

                    <Link
                        v-else-if="item.href"
                        :href="item.href"
                        role="menuitem"
                        @click="close"
                        class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm font-medium transition hover:bg-surface-muted"
                        :class="item.danger ? 'text-danger hover:bg-danger-soft' : 'text-ink'"
                    >
                        <span>{{ item.label }}</span>
                    </Link>

                    <button
                        v-else
                        type="button"
                        role="menuitem"
                        :disabled="item.disabled"
                        @click="runItem(item)"
                        class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm font-medium transition disabled:opacity-45"
                        :class="
                            item.danger
                                ? 'text-danger hover:bg-danger-soft'
                                : 'text-ink hover:bg-surface-muted'
                        "
                    >
                        <span>{{ item.label }}</span>
                    </button>
                </template>
            </div>
        </Teleport>
    </div>
</template>
