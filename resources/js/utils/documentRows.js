/*
 * I documenti di un bando: una riga per documento nel modulo, una per fase sul
 * server.
 *
 * Due fasi stanno sulla stessa riga solo se dicono le stesse cose. Se le
 * istruzioni sono diverse restano due righe: unirle ne perderebbe una.
 */
export const PHASES = ['application', 'interim_report', 'final_report'];

const SHARED = [
    'is_mandatory',
    'client_instructions',
    'internal_notes',
    'min_investment_amount',
    'max_age_days',
    'template_path',
    'template_url',
    'is_active',
    'needs_review',
];

const blank = (value) => (value === null || value === undefined ? '' : value);

export const newRow = (typeId, phase) => ({
    document_type_id: typeId,
    phases: [phase],
    is_mandatory: true,
    client_instructions: '',
    internal_notes: '',
    min_investment_amount: '',
    max_age_days: '',
    template_path: '',
    template_url: '',
    is_active: true,
    needs_review: false,
});

export const toRows = (requirements) => {
    const rows = new Map();

    requirements.forEach((requirement) => {
        const shared = Object.fromEntries(SHARED.map((key) => [key, blank(requirement[key])]));
        const key = JSON.stringify([requirement.document_type_id, shared]);

        if (!rows.has(key)) {
            rows.set(key, { document_type_id: requirement.document_type_id, phases: [], ...shared });
        }

        const { phases } = rows.get(key);

        if (!phases.includes(requirement.phase)) {
            phases.push(requirement.phase);
        }
    });

    return [...rows.values()];
};

export const toRequirements = (rows) =>
    rows
        .flatMap(({ phases, ...row }) =>
            PHASES.filter((phase) => phases.includes(phase)).map((phase) => ({
                ...row,
                phase,
                min_investment_amount: row.min_investment_amount === '' ? null : row.min_investment_amount,
                max_age_days: row.max_age_days || null,
                template_path: row.template_path || null,
                template_url: row.template_url || null,
            })),
        )
        .map((row, index) => ({ ...row, sort_order: index }));

/**
 * Aggiunge i documenti scelti a una fase, sulla riga che già c'è se è una sola.
 *
 * Un documento suggerito dalla lettura porta con sé quello che dice il bando:
 * se è facoltativo e a quali condizioni.
 */
export const addTypes = (rows, typeIds, phase, suggested = []) => {
    typeIds.forEach((typeId) => {
        const same = rows.filter((row) => row.document_type_id === typeId);

        if (same.some((row) => row.phases.includes(phase))) return;
        if (same.length === 1) same[0].phases.push(phase);
        else {
            const { id, ...found } = suggested.find((item) => item.id === typeId) ?? {};
            rows.push({ ...newRow(typeId, phase), ...found });
        }
    });
};
