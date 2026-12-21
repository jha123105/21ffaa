import { ref } from 'vue';

const themeMode = ref('system');
const isDark = ref(
    typeof document !== 'undefined' && document.documentElement.classList.contains('dark')
);

let listenerBound = false;

function resolveDark(mode) {
    if (mode === 'dark') return true;
    if (mode === 'light') return false;
    return (
        typeof window !== 'undefined' &&
        window.matchMedia &&
        window.matchMedia('(prefers-color-scheme: dark)').matches
    );
}

function applyDarkClass(dark) {
    isDark.value = dark;
    if (typeof document === 'undefined') return;

    document.documentElement.classList.toggle('dark', dark);
    const meta = document.querySelector('meta[name="theme-color"]');
    if (meta) {
        meta.setAttribute('content', dark ? '#010409' : '#F6F8FA');
    }
}

export function useTheme() {
    const syncTheme = () => {
        if (typeof window === 'undefined') return;
        try {
            const saved = localStorage.getItem('gog-theme');
            if (saved === 'light' || saved === 'dark' || saved === 'system') {
                themeMode.value = saved;
            }
        } catch {
            // ignore storage errors
        }

        applyDarkClass(resolveDark(themeMode.value));

        if (!listenerBound && window.matchMedia) {
            listenerBound = true;
            window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
                if (themeMode.value === 'system') {
                    applyDarkClass(resolveDark('system'));
                }
            });
        }
    };

    const setTheme = (mode) => {
        const valid = mode === 'light' || mode === 'dark' || mode === 'system' ? mode : 'system';
        themeMode.value = valid;
        try {
            localStorage.setItem('gog-theme', valid);
        } catch {
            // ignore storage errors
        }
        applyDarkClass(resolveDark(valid));
    };

    const toggleTheme = () => {
        setTheme(isDark.value ? 'light' : 'dark');
    };

    return {
        themeMode,
        isDark,
        syncTheme,
        setTheme,
        toggleTheme,
    };
}
