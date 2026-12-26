import { guardBack } from '@/utils/backGuard';
import { losesChanges } from '@/utils/unsavedChanges';
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, watch } from 'vue';

const QUESTION = 'Ci sono modifiche non salvate. Se esci adesso le perdi. Vuoi uscire lo stesso?';

/**
 * Chiede conferma prima di lasciare un modulo con modifiche non salvate:
 * un collegamento, la freccia «indietro», la chiusura della scheda.
 *
 * Restituisce `saving`, da chiamare subito prima di inviare il modulo: quella
 * è l'unica uscita che non perde niente.
 */
export function useUnsavedChanges(form) {
    let own = false;
    let here = null;
    let stop = null;

    const onUnload = (event) => {
        if (form.isDirty) event.preventDefault();
    };

    // La freccia «indietro» non passa da Inertia: quando il browser avvisa ha
    // già cambiato indirizzo, e per restare si rimette quello di prima.
    const onBack = (event) => {
        if (!form.isDirty || here === null || location.pathname === new URL(here.url).pathname) return;
        if (window.confirm(QUESTION)) return;
        event.stopImmediatePropagation();
        window.history.pushState(here.state, '', here.url);
    };

    watch(
        () => form.isDirty,
        (dirty) => {
            here = dirty ? { state: window.history.state, url: location.href } : null;
        },
    );

    onMounted(() => {
        window.addEventListener('beforeunload', onUnload);
        guardBack(onBack);
        stop = router.on('before', (event) => {
            const saving = own;
            own = false;

            return !losesChanges({ dirty: form.isDirty, saving, visit: event.detail.visit }) || window.confirm(QUESTION);
        });
    });

    onBeforeUnmount(() => {
        window.removeEventListener('beforeunload', onUnload);
        guardBack(null);
        stop?.();
    });

    return { saving: () => (own = true) };
}
