<script setup>
import { onMounted, ref } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import BrandLogo from '@/Components/BrandLogo.vue';
import { useTheme } from '@/composables/useTheme';

const props = defineProps({
    appName: String,
    clientIp: String,
    isLocal: Boolean,
});

const page = usePage();
const { isDark, syncTheme, toggleTheme } = useTheme();
const showPassword = ref(false);

const form = useForm({
    username: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post('/login', {
        onFinish: () => form.reset('password'),
    });
};

const fillUsername = (username) => {
    form.username = username;
    form.clearErrors('username');
};

onMounted(() => {
    syncTheme();
});
</script>

<template>
    <Head title="Sign in" />

    <div class="relative flex min-h-screen flex-col items-center justify-center bg-canvas px-4 py-10">
        <button
            type="button"
            @click="toggleTheme"
            class="absolute right-4 top-4 inline-flex h-8 w-8 items-center justify-center rounded-md border border-line bg-btn-bg text-ink-muted hover:bg-btn-hover hover:text-ink"
            :aria-label="isDark ? 'Switch to light mode' : 'Switch to dark mode'"
        >
            <svg v-if="isDark" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2m0 14v2m9-9h-2M5 12H3m15.36-6.36-1.41 1.41M7.05 16.95l-1.41 1.41m12.72 0-1.41-1.41M7.05 7.05 5.64 5.64M16 12a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" />
            </svg>
            <svg v-else class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21 12.79A9 9 0 1 1 11.21 3a7 7 0 0 0 9.79 9.79Z" />
            </svg>
        </button>

        <!-- GitHub-style centered dragon mark + heading -->
        <div class="mb-5 flex flex-col items-center text-center">
            <div class="mb-3 flex h-12 w-12 items-center justify-center rounded-full border border-line bg-surface text-ink">
                <BrandLogo size-class="h-7 w-7" />
            </div>
            <h1 class="text-2xl font-light tracking-tight text-ink">
                Sign in to <span class="font-semibold">{{ page.props.appName ?? props.appName }}</span>
            </h1>
            <p v-if="page.props.hub?.tagline" class="mt-1 text-xs text-ink-subtle">
                {{ page.props.hub.tagline }}
            </p>
        </div>

        <!-- Classic GitHub Sign-in Card -->
        <div class="w-full max-w-[340px] rounded-md border border-line bg-surface p-5">
            <form @submit.prevent="submit" class="space-y-4">
                <div>
                    <label for="username" class="block text-sm font-normal text-ink">
                        Username
                    </label>
                    <input
                        id="username"
                        v-model="form.username"
                        type="text"
                        autocomplete="username"
                        autocapitalize="none"
                        spellcheck="false"
                        enterkeyhint="next"
                        required
                        autofocus
                        class="mt-1.5 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                    />
                    <p v-if="form.errors.username" class="mt-1 text-xs text-danger">
                        {{ form.errors.username }}
                    </p>
                </div>

                <div>
                    <div class="flex items-center justify-between">
                        <label for="password" class="block text-sm font-normal text-ink">
                            Password
                        </label>
                        <button
                            type="button"
                            @click="showPassword = !showPassword"
                            class="text-sm font-medium text-link hover:underline"
                        >
                            {{ showPassword ? 'Hide' : 'Show' }}
                        </button>
                    </div>
                    <input
                        id="password"
                        v-model="form.password"
                        :type="showPassword ? 'text' : 'password'"
                        autocomplete="current-password"
                        enterkeyhint="go"
                        required
                        class="mt-1.5 block w-full rounded-md border border-line bg-canvas px-3 py-1.5 text-base text-ink outline-none focus:border-link focus:ring-2 focus:ring-link/25 sm:text-sm"
                    />
                    <p v-if="form.errors.password" class="mt-1 text-xs text-danger">
                        {{ form.errors.password }}
                    </p>
                </div>

                <label class="flex items-center gap-2 text-sm text-ink-muted">
                    <input
                        v-model="form.remember"
                        type="checkbox"
                        class="h-3.5 w-3.5 rounded border-line text-accent focus:ring-accent"
                    />
                    Keep me signed in
                </label>

                <button
                    type="submit"
                    :disabled="form.processing"
                    class="w-full rounded-md border border-transparent bg-accent px-4 py-1.5 text-sm font-semibold text-on-accent transition hover:bg-accent-hover disabled:opacity-60"
                >
                    {{ form.processing ? 'Signing in…' : 'Sign in' }}
                </button>
            </form>
        </div>

        <!-- Secondary Box -->
        <div v-if="props.isLocal" class="mt-4 w-full max-w-[340px] rounded-md border border-line bg-canvas p-3 text-center">
            <p class="mb-2 text-xs font-medium text-ink-subtle">Local dev quick fill</p>
            <div class="flex flex-wrap justify-center gap-1.5">
                <button
                    type="button"
                    @click="fillUsername('yushie31ph')"
                    class="rounded-md border border-line bg-btn-bg px-2.5 py-1 text-sm font-medium text-ink hover:bg-btn-hover"
                >
                    yushie31ph
                </button>
                <button
                    type="button"
                    @click="fillUsername('yushie31ph1')"
                    class="rounded-md border border-line bg-btn-bg px-2.5 py-1 text-sm font-medium text-ink hover:bg-btn-hover"
                >
                    yushie31ph1
                </button>
                <button
                    type="button"
                    @click="fillUsername('gianne')"
                    class="rounded-md border border-line bg-btn-bg px-2.5 py-1 text-sm font-medium text-ink hover:bg-btn-hover"
                >
                    gianne
                </button>
            </div>
        </div>

        <p class="mt-5 font-mono text-xs text-ink-subtle">
            Client IP: {{ props.clientIp }}
        </p>
    </div>
</template>
