import { usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

/**
 * Il server chiede conferma quando un salvataggio tocca pratiche aperte:
 * risponde con l'anteprima e non salva. Qui la si tiene finché si decide.
 */
export function useDocumentChanges() {
    const page = usePage();
    const preview = ref(null);

    return {
        preview,
        // Da chiamare in `onError`: true se l'errore era solo la richiesta di conferma.
        catchPreview: (errors) => {
            preview.value = errors.documents_token ? (page.props.flash?.document_changes ?? null) : null;

            return preview.value !== null;
        },
        close: () => (preview.value = null),
    };
}
