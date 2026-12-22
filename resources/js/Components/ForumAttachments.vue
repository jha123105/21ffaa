<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    attachments: {
        type: Array,
        default: () => [],
    },
    canRemove: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['remove']);

const images = computed(() => props.attachments.filter((item) => item.preview_kind === 'image' && item.preview_url));
const others = computed(() => props.attachments.filter((item) => !(item.preview_kind === 'image' && item.preview_url)));

const activePreview = ref(null);
const textContent = ref('');
const textLoading = ref(false);
const textTruncated = ref(false);
const textError = ref('');

const activeImageIndex = computed(() => {
    if (!activePreview.value || activePreview.value.preview_kind !== 'image') return -1;
    return images.value.findIndex((item) => item.id === activePreview.value.id);
});

const openPreview = async (item) => {
    activePreview.value = item;
    textContent.value = '';
    textTruncated.value = false;
    textError.value = '';

    if (item.preview_kind === 'text' && item.preview_url) {
        textLoading.value = true;
        try {
            const res = await fetch(item.preview_url, { credentials: 'same-origin' });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const raw = await res.text();
            const maxChars = 200000;
            if (raw.length > maxChars) {
                textContent.value = raw.slice(0, maxChars);
                textTruncated.value = true;
            } else {
                textContent.value = raw;
            }
        } catch {
            textError.value = 'Could not load text preview. Use Download instead.';
        } finally {
            textLoading.value = false;
        }
    }
};

const closePreview = () => {
    activePreview.value = null;
    textContent.value = '';
    textTruncated.value = false;
    textError.value = '';
};

const stepImage = (delta) => {
    const idx = activeImageIndex.value;
    if (idx === -1 || images.value.length < 2) return;
    const nextIdx = (idx + delta + images.value.length) % images.value.length;
    activePreview.value = images.value[nextIdx];
};

const onKeydown = (event) => {
    if (!activePreview.value) return;
    if (event.key === 'Escape') closePreview();
    if (event.key === 'ArrowRight') stepImage(1);
    if (event.key === 'ArrowLeft') stepImage(-1);
};

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <div v-if="attachments.length" class="space-y-3 border-t border-line px-4 py-3">
        <!-- Image Grid -->
        <div v-if="images.length" class="grid grid-cols-2 gap-2 sm:grid-cols-3 md:grid-cols-4">
            <div
                v-for="img in images"
                :key="img.id"
                class="group relative overflow-hidden rounded-md border border-line bg-canvas-inset"
            >
                <button
                    type="button"
                    @click="openPreview(img)"
                    class="block aspect-video w-full overflow-hidden focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                    :title="`Preview ${img.original_name}`"
                >
                    <img
                        :src="img.preview_url"
                        :alt="img.original_name"
                        loading="lazy"
                        class="h-full w-full object-cover transition duration-150 group-hover:scale-[1.02]"
                    />
                </button>
                <div class="flex items-center justify-between gap-1.5 border-t border-line bg-surface px-2 py-1 text-xs">
                    <span class="min-w-0 truncate text-ink-muted" :title="img.original_name">{{ img.original_name }}</span>
                    <div class="flex shrink-0 items-center gap-1">
                        <a
                            :href="img.download_url"
                            class="text-link hover:underline"
                            :title="`Download ${img.original_name} (${img.size_label})`"
                        >
                            Save
                        </a>
                        <button
                            v-if="canRemove"
                            type="button"
                            @click="emit('remove', img)"
                            class="text-ink-subtle hover:text-danger"
                            :aria-label="`Remove ${img.original_name}`"
                            title="Remove attachment"
                        >
                            &times;
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Non-Image Files -->
        <ul v-if="others.length" class="space-y-2">
            <li
                v-for="item in others"
                :key="item.id"
                class="rounded-md border border-line bg-canvas-inset px-3 py-2"
            >
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="flex min-w-0 items-center gap-2">
                        <span class="shrink-0 rounded border border-line bg-surface px-1.5 py-0.5 font-mono text-[10px] uppercase text-ink-muted">
                            {{ item.extension || 'file' }}
                        </span>
                        <span class="min-w-0 truncate font-medium text-ink" :title="item.original_name">
                            {{ item.original_name }}
                        </span>
                        <span class="shrink-0 text-ink-subtle">{{ item.size_label }}</span>
                    </div>
                    <div class="flex shrink-0 items-center gap-2">
                        <button
                            v-if="item.preview_url && item.preview_kind !== 'audio'"
                            type="button"
                            @click="openPreview(item)"
                            class="rounded-md border border-line bg-btn-bg px-2 py-0.5 font-medium text-ink hover:bg-btn-hover"
                        >
                            Preview
                        </button>
                        <a
                            :href="item.download_url"
                            class="rounded-md border border-line bg-btn-bg px-2 py-0.5 font-medium text-link hover:bg-btn-hover"
                        >
                            Download
                        </a>
                        <button
                            v-if="canRemove"
                            type="button"
                            @click="emit('remove', item)"
                            class="rounded-md border border-line bg-btn-bg px-2 py-0.5 font-medium text-danger hover:bg-btn-hover"
                        >
                            Remove
                        </button>
                    </div>
                </div>
                <audio
                    v-if="item.preview_kind === 'audio' && item.preview_url"
                    :src="item.preview_url"
                    controls
                    preload="metadata"
                    class="mt-2 h-8 w-full"
                />
            </li>
        </ul>

        <!-- Preview Modal -->
        <Teleport to="body">
            <div
                v-if="activePreview"
                class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-3 sm:p-6"
                @click.self="closePreview"
            >
                <div class="flex max-h-[92vh] w-full max-w-5xl flex-col overflow-hidden rounded-lg border border-line bg-surface shadow-2xl">
                    <div class="flex items-center justify-between gap-2 border-b border-line bg-canvas-inset px-3 py-2 text-xs">
                        <div class="min-w-0 truncate">
                            <span class="font-semibold text-ink">{{ activePreview.original_name }}</span>
                            <span class="ml-2 text-ink-subtle">{{ activePreview.size_label }}</span>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <a
                                :href="activePreview.download_url"
                                class="rounded-md border border-line bg-btn-bg px-2.5 py-1 font-medium text-link hover:bg-btn-hover"
                            >
                                Download
                            </a>
                            <button
                                type="button"
                                @click="closePreview"
                                class="rounded-md border border-line bg-btn-bg px-2.5 py-1 font-medium text-ink hover:bg-btn-hover"
                            >
                                Close
                            </button>
                        </div>
                    </div>

                    <div class="relative flex flex-1 items-center justify-center overflow-auto bg-canvas p-3">
                        <template v-if="activePreview.preview_kind === 'image'">
                            <button
                                v-if="images.length > 1"
                                type="button"
                                @click="stepImage(-1)"
                                class="absolute left-3 top-1/2 -translate-y-1/2 rounded-full border border-line bg-surface/90 px-2.5 py-1.5 text-sm font-bold text-ink hover:bg-btn-hover"
                                aria-label="Previous image"
                            >
                                &lsaquo;
                            </button>
                            <img
                                :src="activePreview.preview_url"
                                :alt="activePreview.original_name"
                                class="max-h-[78vh] max-w-full rounded object-contain"
                            />
                            <button
                                v-if="images.length > 1"
                                type="button"
                                @click="stepImage(1)"
                                class="absolute right-3 top-1/2 -translate-y-1/2 rounded-full border border-line bg-surface/90 px-2.5 py-1.5 text-sm font-bold text-ink hover:bg-btn-hover"
                                aria-label="Next image"
                            >
                                &rsaquo;
                            </button>
                        </template>

                        <video
                            v-else-if="activePreview.preview_kind === 'video'"
                            :src="activePreview.preview_url"
                            controls
                            autoplay
                            class="max-h-[78vh] w-full rounded bg-black"
                        />

                        <iframe
                            v-else-if="activePreview.preview_kind === 'pdf'"
                            :src="activePreview.preview_url"
                            :title="activePreview.original_name"
                            class="h-[78vh] w-full rounded border border-line bg-white"
                        />

                        <div v-else-if="activePreview.preview_kind === 'text'" class="w-full max-h-[78vh] overflow-auto">
                            <p v-if="textLoading" class="p-4 text-sm text-ink-muted">Loading preview...</p>
                            <p v-else-if="textError" class="p-4 text-sm text-danger">{{ textError }}</p>
                            <template v-else>
                                <p v-if="textTruncated" class="mb-2 text-xs text-ink-subtle">
                                    Showing first 200 KB. Download to view the full file.
                                </p>
                                <pre class="whitespace-pre-wrap break-words rounded border border-line bg-canvas-inset p-3 font-mono text-xs text-ink">{{ textContent }}</pre>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>
    </div>
</template>
