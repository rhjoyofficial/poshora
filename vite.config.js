import inertia from '@inertiajs/vite';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [laravel({ input: ['resources/js/app.tsx', 'resources/css/app.css', 'resources/js/shop.ts', 'resources/js/ads.ts', 'resources/css/shop.css', 'resources/js/print.ts', 'resources/css/print.css'], refresh: true }), inertia(), react(), tailwindcss()],
    resolve: { alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) } },
});
