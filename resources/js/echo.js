import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let echoInstance = null;

function readCsrfHeaders(includeJsonContentType = true) {
    const headers = {
        Accept: 'application/json',
    };

    if (includeJsonContentType) {
        headers['Content-Type'] = 'application/json';
    }

    const metaToken = document.querySelector('meta[name="csrf-token"]')?.content;
    if (metaToken) {
        headers['X-CSRF-TOKEN'] = metaToken;
    }

    const xsrfPair = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='));

    if (xsrfPair) {
        const value = xsrfPair.split('=').slice(1).join('=');
        headers['X-XSRF-TOKEN'] = decodeURIComponent(value);
    }

    return headers;
}

export function getEcho() {
    const key = import.meta.env.VITE_REVERB_APP_KEY;
    if (!key) {
        return null;
    }

    if (echoInstance) {
        return echoInstance;
    }

    window.Pusher = Pusher;

    const envHost = import.meta.env.VITE_REVERB_HOST;
    const wsHost = !envHost || envHost === 'auto' ? window.location.hostname : envHost;
    const envScheme = import.meta.env.VITE_REVERB_SCHEME ?? 'http';
    const scheme =
        envScheme === 'auto'
            ? (window.location.protocol === 'https:' ? 'https' : 'http')
            : envScheme;
    const envPort = import.meta.env.VITE_REVERB_PORT;
    const port =
        envPort === 'auto'
            ? (window.location.port ? Number(window.location.port) : (scheme === 'https' ? 443 : 80))
            : Number(envPort ?? 8080);

    echoInstance = new Echo({
        broadcaster: 'reverb',
        key,
        wsHost,
        wsPort: port,
        wssPort: port,
        forceTLS: scheme === 'https',
        enabledTransports: ['ws', 'wss'],
        authorizer: (channel) => ({
            authorize: (socketId, callback) => {
                fetch('/broadcasting/auth', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: readCsrfHeaders(true),
                    body: JSON.stringify({
                        socket_id: socketId,
                        channel_name: channel.name,
                    }),
                })
                    .then(async (res) => {
                        if (!res.ok) {
                            const text = await res.text();
                            throw new Error(text || `Broadcast auth failed (${res.status})`);
                        }

                        return res.json();
                    })
                    .then((data) => callback(null, data))
                    .catch((error) => {
                        console.warn('Broadcast auth failed:', error);
                        callback(error, null);
                    });
            },
        }),
    });

    window.Echo = echoInstance;

    return echoInstance;
}

export { readCsrfHeaders };
