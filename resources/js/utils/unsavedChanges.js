/**
 * Questa visita porta via la pagina, con dentro qualcosa di non salvato?
 *
 * `saving`: la visita è il salvataggio stesso. Chi tiene la pagina com'è
 * (preserveState) o la prepara soltanto (prefetch) non fa perdere niente.
 */
export const losesChanges = ({ dirty, saving, visit }) =>
    Boolean(dirty && !saving && !visit.prefetch && visit.preserveState !== true);

/** I messaggi da mostrare: le conferme chieste dal server non sono errori di chi scrive. */
export const errorMessages = (errors) => [
    ...new Set(
        Object.entries(errors ?? {})
            .filter(([key]) => key !== 'documents_token')
            .map(([, text]) => text),
    ),
];

/** «Non salvato» detto con parole. */
export const errorSummary = (count) => (count === 1 ? 'Non salvato: c\'è un dato da correggere.' : `Non salvato: ci sono ${count} dati da correggere.`);
