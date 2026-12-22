import { reactive } from 'vue';

const state = reactive({
    open: false,
    title: 'Confirm action',
    message: '',
    confirmText: 'Confirm',
    cancelText: 'Cancel',
    variant: 'default', // 'default' | 'warning' | 'danger'
    requireText: '',
    confirmInput: '',
});

let resolver = null;

export function useConfirm() {
    function confirm(options = {}) {
        if (resolver) {
            resolver(false);
            resolver = null;
        }

        state.title = options.title ?? 'Confirm action';
        state.message = options.message ?? 'Are you sure you want to continue?';
        state.confirmText = options.confirmText ?? 'Confirm';
        state.cancelText = options.cancelText ?? 'Cancel';
        state.variant = options.variant ?? 'default';
        state.requireText = options.requireText ?? '';
        state.confirmInput = '';
        state.open = true;

        return new Promise((resolve) => {
            resolver = resolve;
        });
    }

    function accept() {
        if (state.requireText && state.confirmInput !== state.requireText) {
            return;
        }
        finish(true);
    }

    function cancel() {
        finish(false);
    }

    function finish(value) {
        state.open = false;
        state.confirmInput = '';
        const resolve = resolver;
        resolver = null;
        if (resolve) resolve(value);
    }

    return {
        state,
        confirm,
        accept,
        cancel,
    };
}
