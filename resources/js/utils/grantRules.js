// Le regole del bando dette in una frase, prima di salvarle e in lettura.

const number = new Intl.NumberFormat('it-IT', { maximumFractionDigits: 2 });

const isNumber = (value) =>
    value !== '' && value !== null && value !== undefined && !Number.isNaN(Number(value));

const percent = (value) => (isNumber(value) ? `${number.format(Number(value))}%` : '…%');

const euro = (value) => (isNumber(value) ? `${number.format(Number(value))} €` : '… €');

export const chapterLabel = (chapter) =>
    [...new Set([chapter?.code, chapter?.name].map((v) => String(v ?? '').trim()).filter(Boolean))].join(' — ');

const EVENTS = {
    granted_at: 'dalla concessione',
    submitted_at: 'dalla presentazione della domanda',
    investment_start_date: "dall'inizio dell'investimento",
};

// Solo le regole sugli importi si verificano sulla pratica prima della
// rendicontazione finale: le altre possono solo avvisare.
const AMOUNT_RULES = ['min_share', 'max_share', 'max_amount', 'min_total', 'max_total'];

export const canBlock = (type) => AMOUNT_RULES.includes(type);

export const usesChapters = (type) => ['min_share', 'max_share', 'max_amount'].includes(type);

const scopeText = (scope, chapters) => {
    if (scope?.threshold_group) {
        const members = chapters.filter((c) => c.threshold_group === scope.threshold_group);

        return members.length
            ? `La somma di ${members.map(chapterLabel).join(' + ')}`
            : `La somma dei capitoli del gruppo «${scope.threshold_group}»`;
    }

    const names = (scope?.category_codes ?? []).map((code) => {
        const chapter = chapters.find((c) => c.code === code);

        return chapter ? chapterLabel(chapter) : `${code} (capitolo non trovato)`;
    });

    if (names.length === 0) return null;

    return names.length === 1 ? `La spesa in ${names[0]}` : `La somma di ${names.join(' + ')}`;
};

/** Che cosa pretende la regola, senza dire che cosa succede se è violata. */
export const ruleStatement = ({ type, params = {}, scope = {} }, chapters = []) => {
    const subject = scopeText(scope, chapters);

    switch (type) {
        case 'min_share':
            return `${subject ?? 'La spesa nei capitoli da scegliere'} deve essere almeno il ${percent(params.percent)} dell'investimento totale.`;
        case 'max_share':
            return `${subject ?? 'La spesa nei capitoli da scegliere'} non può superare il ${percent(params.percent)} dell'investimento totale.`;
        case 'max_amount':
            return `${subject ?? "L'investimento totale"} non può superare ${euro(params.amount)}.`;
        case 'min_total':
            return `L'investimento totale del progetto deve essere almeno ${euro(params.amount)}.`;
        case 'max_total':
            return `L'investimento totale del progetto non può superare ${euro(params.amount)}.`;
        case 'deadline':
            return `Termine: ${isNumber(params.months) ? params.months : '…'} mesi ${EVENTS[params.event] ?? "dall'evento da scegliere"}.`;
        case 'document_validity':
            return `Il documento non può avere più di ${isNumber(params.days) ? params.days : '…'} giorni.`;
        default:
            return '';
    }
};

export const ruleConsequence = ({ type, severity }) => {
    if (severity === 'blocking' && canBlock(type)) {
        return 'Se non è rispettata, la pratica non passa alla rendicontazione finale finché un amministratore non supera il blocco con un motivo. Le spese si registrano comunque.';
    }

    return 'Se non è rispettata, Growth avvisa e non ferma niente.';
};

/** I limiti di un capitolo, ognuno con l'importo su cui si calcola. */
export const chapterLimits = (chapter) => {
    const parts = [];
    const min = isNumber(chapter.min_share_percent);
    const max = isNumber(chapter.max_share_percent);

    if (min && max) {
        parts.push(`dal ${percent(chapter.min_share_percent)} al ${percent(chapter.max_share_percent)} dell'investimento totale`);
    } else if (min) {
        parts.push(`almeno il ${percent(chapter.min_share_percent)} dell'investimento totale`);
    } else if (max) {
        parts.push(`al massimo il ${percent(chapter.max_share_percent)} dell'investimento totale`);
    }

    if (isNumber(chapter.min_amount)) parts.push(`almeno ${euro(chapter.min_amount)}`);
    if (isNumber(chapter.max_amount)) parts.push(`al massimo ${euro(chapter.max_amount)}`);

    if (parts.length === 0) return '';

    const both =
        (max && isNumber(chapter.max_amount)) || (min && isNumber(chapter.min_amount));

    return `${parts.join(' · ')}${both ? ' (vale il più restrittivo)' : ''}`;
};
