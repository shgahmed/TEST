import './bootstrap';
import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { installIam, resolveIamPage } from '@iam/install.js';

createInertiaApp({
    title: (title) => (title ? `${title} · EstateOS IAM` : 'EstateOS IAM'),
    resolve: (name) => resolveIamPage(name, import.meta.glob('../../../packages/estateos-iam/resources/js/Pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        const app = createApp({ render: () => h(App, props) }).use(plugin);
        installIam(app);
        app.mount(el);
    },
    progress: { color: '#4F46E5' },
});
