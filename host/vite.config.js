import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';
import { fileURLToPath, URL } from 'node:url';

const iam = fileURLToPath(new URL('../packages/estateos-iam/resources/js', import.meta.url));

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        vue({ template: { transformAssetUrls: { base: null, includeAbsolute: false } } }),
        tailwindcss(),
    ],
    resolve: {
        alias: { '@iam': iam },
        // Package sources live outside this folder: resolve shared deps from the host's node_modules.
        dedupe: ['@vue/test-utils', 'vue', '@inertiajs/vue3', 'lucide-vue-next', 'vue3-apexcharts', 'apexcharts', 'axios'],
    },
    server: {
        fs: { allow: ['.', iam] },
        watch: { ignored: ['**/storage/framework/views/**'] },
    },
    test: {
        environment: 'jsdom',
        include: ['../packages/estateos-iam/resources/js/**/*.test.js', 'resources/js/**/*.test.js'],
        server: { deps: { inline: [/packages\/estateos-iam/] } },
    },
});
