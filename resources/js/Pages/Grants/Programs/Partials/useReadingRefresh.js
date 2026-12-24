import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';

const EVERY_MS = 5000;

/** Mentre la lettura è in corso, ricarica solo i dati indicati. */
export function useReadingRefresh(isRunning, only) {
    let timer;

    onMounted(() => {
        timer = setInterval(() => {
            if (isRunning() && !document.hidden) {
                router.reload({ only });
            }
        }, EVERY_MS);
    });
    onBeforeUnmount(() => clearInterval(timer));
}
