/** Una riga vuota dell'elenco di pratiche già avviate. */
export const emptyRow = () => ({
    client_id: '',
    grant_program_id: '',
    status: '',
    code: '',
    protocol_number: '',
    cup: '',
    submitted_at: '',
    granted_at: '',
    planned_investment_amount: '',
    requested_aid_amount: '',
    granted_aid_amount: '',
    another: false,
});

/** Nessuno ci ha scritto niente. */
export const isEmptyRow = (row) => Object.keys(emptyRow()).every((key) => !row[key]);

/** Le righe lette dal foglio, dopo quelle già scritte: le vuote lasciano il posto. */
export const mergeRows = (rows, read, max) => {
    const all = [
        ...rows.filter((row) => !isEmptyRow(row)),
        ...read.map((row) => Object.fromEntries(Object.entries({ ...emptyRow(), ...row }).map(([key, value]) => [key, value ?? '']))),
    ];

    return { rows: all.slice(0, max), left: Math.max(0, all.length - max) };
};

/** I dati già pronti: letti da un documento solo, ritrovati nel testo, e dove la pratica è vuota. */
export const readyChoices = (fields) =>
    Object.fromEntries(
        fields.map((field) => [
            field.key,
            field.current === null && field.options.length === 1 && field.options[0].found !== false ? field.options[0].document_id : '',
        ]),
    );
