import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import { VitePWA } from 'vite-plugin-pwa';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/css/operation.css', 'resources/css/filament/bpo/theme.css', 'resources/js/app.js', 'resources/js/operation.js', 'resources/js/bank-reconciliation-workbench.js'],
            refresh: true,
        }),
        tailwindcss(),
        VitePWA({
            injectRegister: false,
            manifest: false,
            includeAssets: ['favicon.ico', 'pwa-192.svg', 'pwa-512.svg', 'pwa-maskable.svg'],
            workbox: {
                // Laravel renders navigation on the server; there is no SPA index.html.
                navigateFallback: null,
                // /sw.js is served from the application root, not /build/.
                inlineWorkboxRuntime: true,
                modifyURLPrefix: { '': '/build/' },
                globPatterns: ['**/*.{js,css,ico,png,svg,webp,woff2}'],
                runtimeCaching: [
                    {
                        urlPattern: ({ request }) => ['style', 'script', 'worker', 'font'].includes(request.destination),
                        handler: 'StaleWhileRevalidate',
                        options: {
                            cacheName: 'static-assets',
                        },
                    },
                    {
                        urlPattern: ({ request }) => request.destination === 'image',
                        handler: 'StaleWhileRevalidate',
                        options: {
                            cacheName: 'image-assets',
                        },
                    },
                ],
            },
        }),
    ],
});
