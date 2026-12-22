import { createApp, Fragment, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import GlobalLoadingBar from './Components/GlobalLoadingBar.vue';
import { initPageLoading } from './composables/usePageLoading';

initPageLoading();

createInertiaApp({
    progress: false,
    title: (title) => (title ? `${title} — Cavern of Gianne` : 'Cavern of Gianne'),
    resolve: (name) => {
        const pages = import.meta.glob('./Pages/**/*.vue', { eager: true });
        return pages[`./Pages/${name}.vue`];
    },
    setup({ el, App, props, plugin }) {
        createApp({
            render: () => h(Fragment, [h(GlobalLoadingBar), h(App, props)]),
        })
            .use(plugin)
            .mount(el);
    },
});

if ('serviceWorker' in navigator && import.meta.env.PROD) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch((err) => {
            console.warn('Service worker registration failed:', err);
        });
    });
}
