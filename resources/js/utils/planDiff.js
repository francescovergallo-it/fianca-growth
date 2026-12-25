/**
 * Che cosa cambia fra due versioni del piano, voce per voce.
 *
 * Una voce si riconosce dalla provenienza (`previous_item_id`); se manca, da
 * capitolo e descrizione uguali, ma solo quando non c'è ambiguità.
 */
import { parseItalianNumber } from './number.js';

const amount = (item) => parseItalianNumber(item.planned_amount) ?? 0;
const key = (item) =>
    `${item.grant_expense_category_id}|${(item.description ?? '').trim().replace(/\s+/g, ' ').toLowerCase()}`;

const FIELDS = {
    description: 'Descrizione',
    grant_expense_category_id: 'Capitolo',
    planned_amount: 'Importo',
    supplier_id: 'Fornitore',
};

export function planDiff(from, to) {
    const left = [...from];
    const take = (match) => {
        const found = left.filter(match);

        return found.length === 1 ? left.splice(left.indexOf(found[0]), 1)[0] : null;
    };

    // Prima le provenienze certe, poi le somiglianze: al contrario una voce
    // rinominata potrebbe prendere il posto di un'altra.
    const pairs = to.map((item) => ({
        item,
        old: item.previous_item_id ? take((candidate) => candidate.id === item.previous_item_id) : null,
    }));
    pairs.forEach((pair) => {
        pair.old ??= take((candidate) => key(candidate) === key(pair.item));
    });

    const rows = pairs.map(({ item, old }) => {
        const after = amount(item);
        const before = old ? amount(old) : 0;
        const changed = old
            ? Object.keys(FIELDS).filter((field) =>
                  field === 'planned_amount'
                      ? Math.abs(before - after) >= 0.005
                      : String(old[field] ?? '').trim() !== String(item[field] ?? '').trim(),
              )
            : [];

        return {
            status: old ? (changed.length ? 'cambiata' : 'uguale') : 'nuova',
            description: item.description,
            old_description: old && old.description !== item.description ? old.description : null,
            changed: changed.map((field) => FIELDS[field]),
            before,
            after,
            delta: after - before,
        };
    });

    left.forEach((old) =>
        rows.push({ status: 'tolta', description: old.description, old_description: null, changed: [], before: amount(old), after: 0, delta: -amount(old) }),
    );

    const before = rows.reduce((sum, row) => sum + row.before, 0);
    const after = rows.reduce((sum, row) => sum + row.after, 0);

    return { rows: rows.filter((row) => row.status !== 'uguale'), unchanged: rows.filter((row) => row.status === 'uguale').length, before, after, delta: after - before };
}
