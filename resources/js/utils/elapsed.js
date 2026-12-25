/** Da quanto tempo, in parole: «2 min 05 s». Vuoto se la data non c'è. */
export function elapsed(since, now = Date.now()) {
    const start = since ? Date.parse(since) : NaN;

    if (Number.isNaN(start)) {
        return '';
    }

    // L'orologio del computer può essere indietro rispetto al server.
    const seconds = Math.max(0, Math.floor((now - start) / 1000));

    return seconds < 60 ? `${seconds} s` : `${Math.floor(seconds / 60)} min ${String(seconds % 60).padStart(2, '0')} s`;
}
