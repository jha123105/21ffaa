<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useConfirm } from '../composables/useConfirm';

const { state, accept, cancel } = useConfirm();

const cancelBtn = ref(null);
const confirmBtn = ref(null);
const textInput = ref(null);
let previousFocus = null;

const canConfirm = computed(
    () => !state.requireText || state.confirmInput === state.requireText,
);

const confirmButtonClass = computed(() => {
    if (state.variant === 'danger') {
        return 'border-red-600/40 bg-red-600 text-white hover:bg-red-500';
    }
    if (state.variant === 'warning') {
        return 'border-amber-600/40 bg-amber-600 text-white hover:bg-amber-500';
    }
    return 'border-emerald-600/40 bg-emerald-600 text-white hover:bg-emerald-500';
});

function onKeydown(e) {
    if (!state.open) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        cancel();
    }
}

watch(
    () => state.open,
    async (isOpen) => {
        if (isOpen) {
            previousFocus = document.activeElement;
            document.body.style.overflow = 'hidden';
            window.addEventListener('keydown', onKeydown);
            await nextTick();
            if (state.requireText && textInput.value) {
                textInput.value.focus();
            } else if (state.variant === 'danger' && cancelBtn.value) {
                cancelBtn.value.focus();
            } else {
                confirmBtn.value?.focus();
            }
        } else {
            document.body.style.overflow = '';
            window.removeEventListener('keydown', onKeydown);
            previousFocus?.focus?.();
            previousFocus = null;
        }
    },
);

onBeforeUnmount(() => {
    document.body.style.overflow = '';
    window.removeEventListener('keydown', onKeydown);
});
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-150 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition duration-100 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="state.open"
                class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 p-4 backdrop-blur-sm"
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="confirm-modal-title"
                aria-describedby="confirm-modal-message"
                @click.self="cancel"
            >
                <div class="w-full max-w-md rounded-lg border border-line bg-canvas p-5 shadow-2xl">
                    <h2 id="confirm-modal-title" class="text-base font-semibold text-ink">
                        {{ state.title }}
                    </h2>
                    <p id="confirm-modal-message" class="mt-2 whitespace-pre-line text-sm leading-relaxed text-ink-subtle">
                        {{ state.message }}
                    </p>

                    <div v-if="state.requireText" class="mt-4">
                        <label class="mb-1.5 block text-xs font-medium text-ink-subtle">
                            Type <span class="font-mono font-semibold text-ink">{{ state.requireText }}</span> to confirm
                        </label>
                        <input
                            ref="textInput"
                            v-model="state.confirmInput"
                            type="text"
                            autocomplete="off"
                            class="w-full rounded-md border border-line bg-surface-muted/60 px-3 py-2 text-sm text-ink focus:border-emerald-500 focus:outline-none"
                            @keydown.enter.prevent="accept"
                        />
                    </div>

                    <div class="mt-5 flex justify-end gap-2">
                        <button
                            ref="cancelBtn"
                            type="button"
                            class="rounded-md border border-line bg-btn-bg px-3.5 py-1.5 text-sm font-medium text-ink hover:bg-btn-hover"
                            @click="cancel"
                        >
                            {{ state.cancelText }}
                        </button>
                        <button
                            ref="confirmBtn"
                            type="button"
                            :disabled="!canConfirm"
                            class="rounded-md border px-3.5 py-1.5 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-40"
                            :class="confirmButtonClass"
                            @click="accept"
                        >
                            {{ state.confirmText }}
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
