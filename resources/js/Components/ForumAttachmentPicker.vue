<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
    modelValue: {
        type: Array,
        default: () => [],
    },
    maxAttachments: {
        type: Number,
        default: 10,
    },
    maxUploadBytes: {
        type: Number,
        default: 0,
    },
    maxUploadLabel: {
        type: String,
        default: '50 MB',
    },
    maxRequestBytes: {
        type: Number,
        default: null,
    },
    maxRequestLabel: {
        type: String,
        default: null,
    },
    existingCount: {
        type: Number,
        default: 0,
    },
    error: {
        type: String,
        default: '',
    },
    buttonLabel: {
        type: String,
        default: 'Attach files',
    },
});

const emit = defineEmits(['update:modelValue']);

const inputRef = ref(null);
const localError = ref('');
const previewUrls = ref(new Map());

const remainingSlots = computed(() => Math.max(0, props.maxAttachments - props.existingCount - props.modelValue.length));

const formatBytes = (bytes) => {
    if (bytes < 1024) return `${bytes} B`;
    const units = ['KB', 'MB', 'GB', 'TB'];
    let value = bytes / 1024;
    for (const unit of units) {
        if (value < 1024 || unit === 'TB') {
            return `${value >= 100 ? value.toFixed(0) : value.toFixed(1)} ${unit}`;
        }
        value /= 1024;
    }
    return `${bytes} B`;
};

const isImageFile = (file) => file?.type?.startsWith('image/');

const syncPreviews = (files) => {
    const active = new Set(files);
    for (const [file, url] of previewUrls.value.entries()) {
        if (!active.has(file)) {
            URL.revokeObjectURL(url);
            previewUrls.value.delete(file);
        }
    }
    for (const file of files) {
        if (isImageFile(file) && !previewUrls.value.has(file)) {
            previewUrls.value.set(file, URL.createObjectURL(file));
        }
    }
};

watch(() => props.modelValue, (files) => {
    syncPreviews(Array.isArray(files) ? files : []);
}, { immediate: true, deep: true });

onBeforeUnmount(() => {
    for (const url of previewUrls.value.values()) {
        URL.revokeObjectURL(url);
    }
    previewUrls.value.clear();
});

const openPicker = () => {
    localError.value = '';
    inputRef.value?.click();
};

const handleChange = (event) => {
    localError.value = '';
    const picked = Array.from(event.target.files || []);
    if (inputRef.value) inputRef.value.value = '';
    if (!picked.length) return;

    const next = [...props.modelValue];
    const errors = [];
    const maxAllowedTotal = Math.max(0, props.maxAttachments - props.existingCount);
    const requestOverhead = 64 * 1024;

    for (const file of picked) {
        if (next.length >= maxAllowedTotal) {
            errors.push(`Max ${props.maxAttachments} attachments total.`);
            break;
        }
        if (file.size <= 0) {
            errors.push(`"${file.name}" is empty (0 B).`);
            continue;
        }
        if (props.maxUploadBytes > 0 && file.size > props.maxUploadBytes) {
            errors.push(`"${file.name}" exceeds the ${props.maxUploadLabel} per-file limit.`);
            continue;
        }
        const currentBytes = next.reduce((sum, item) => sum + item.size, 0);
        if (props.maxRequestBytes && currentBytes + file.size + requestOverhead > props.maxRequestBytes) {
            errors.push(`Adding "${file.name}" exceeds the ${props.maxRequestLabel} total upload limit.`);
            continue;
        }
        next.push(file);
    }

    if (errors.length) {
        localError.value = errors[0];
    }
    emit('update:modelValue', next);
};

const removeFile = (index) => {
    localError.value = '';
    const next = props.modelValue.filter((_, i) => i !== index);
    emit('update:modelValue', next);
};
</script>

<template>
    <div class="space-y-2">
        <div class="flex flex-wrap items-center gap-2">
            <input
                ref="inputRef"
                type="file"
                multiple
                class="hidden"
                @change="handleChange"
            />
            <button
                type="button"
                @click="openPicker"
                :disabled="remainingSlots <= 0"
                class="inline-flex items-center gap-1.5 rounded-md border border-line bg-btn-bg px-2.5 py-1 text-xs font-medium text-ink transition hover:bg-btn-hover disabled:cursor-not-allowed disabled:opacity-50"
            >
                <svg class="h-3.5 w-3.5 text-ink-muted" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" />
                </svg>
                <span>{{ buttonLabel }}</span>
            </button>
            <span class="text-xs text-ink-subtle">
                Up to {{ maxUploadLabel }} each &middot; {{ remainingSlots }} slot{{ remainingSlots === 1 ? '' : 's' }} left
            </span>
        </div>

        <p v-if="localError || error" class="text-xs text-danger">
            {{ localError || error }}
        </p>

        <ul v-if="modelValue.length" class="flex flex-wrap gap-2">
            <li
                v-for="(file, idx) in modelValue"
                :key="`${file.name}-${file.size}-${file.lastModified}-${idx}`"
                class="flex max-w-full items-center gap-2 rounded-md border border-line bg-canvas-inset px-2 py-1 text-xs text-ink"
            >
                <img
                    v-if="previewUrls.has(file)"
                    :src="previewUrls.get(file)"
                    :alt="file.name"
                    class="h-6 w-6 shrink-0 rounded object-cover"
                />
                <span class="max-w-[180px] truncate font-medium">{{ file.name }}</span>
                <span class="shrink-0 text-ink-subtle">{{ formatBytes(file.size) }}</span>
                <button
                    type="button"
                    @click="removeFile(idx)"
                    class="ml-0.5 inline-flex h-4 w-4 shrink-0 items-center justify-center rounded text-ink-muted hover:bg-surface-muted hover:text-danger"
                    :aria-label="`Remove ${file.name}`"
                >
                    &times;
                </button>
            </li>
        </ul>
    </div>
</template>
