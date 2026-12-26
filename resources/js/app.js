import '../css/app.css';
import './bootstrap';
import './utils/backGuard';

import { createInertiaApp, router, usePage } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

/*
 * Ogni richiesta dice per quale azienda e' stata disegnata la pagina.
 *
 * Chi segue piu' aziende puo' averne cambiata una da un'altra scheda: il
 * server confronta e ferma le scritture che finirebbero in quella sbagliata
 * (EnsureActiveCompany).
 */
router.on('before', (event) => {
    const azienda = usePage().props?.auth?.user?.client_id;
    if (azienda) {
        event.detail.visit.headers['X-Azienda'] = String(azienda);
    }
});

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        return createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#4B5563',
    },
});
