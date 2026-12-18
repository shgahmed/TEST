import AppLayout from './Layouts/AppLayout.vue';
import AuthLayout from './Layouts/AuthLayout.vue';
import VueApexCharts from 'vue3-apexcharts';

/** Resolve an Inertia page component and attach the right layout. */
export async function resolveIamPage(name, pages) {
    const key = Object.keys(pages).find((p) => p.endsWith(`/Pages/${name}.vue`));
    if (!key) throw new Error(`Unknown page: ${name}`);
    const page = await pages[key]();
    const component = page.default;
    if (component.layout === undefined) {
        component.layout = name.startsWith('Auth/') ? AuthLayout : AppLayout;
    }
    return component;
}

export function installIam(app) {
    app.use(VueApexCharts);
}
