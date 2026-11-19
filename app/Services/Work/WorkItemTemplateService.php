<?php

namespace App\Services\Work;

use App\Models\GrantProgram;
use App\Models\WorkItem;
use App\Models\WorkItemTemplate;
use Illuminate\Database\Eloquent\Collection;

/**
 * I modelli di attività: scriverli, correggerli, togliere quelli sbagliati.
 *
 * Cosa serve per un bando lo sa chi lo lavora, non chi scrive il programma:
 * per questo i modelli sono un dato modificabile dall'interfaccia e non un
 * elenco nel codice.
 *
 * Due regole che non stanno nella UI
 * ----------------------------------
 * **Un modello già usato non si cancella, si disattiva.** La colonna
 * `work_items.work_item_template_id` va a `null` quando il modello sparisce, e
 * da quel momento `recalculateDueDates()` non sa più di quanti giorni
 * anticipare quell'attività: le scadenze smettono di seguire la data di
 * riferimento **senza che niente lo segnali**. Disattivato, il modello non
 * genera più niente di nuovo e le pratiche in corso continuano a funzionare.
 *
 * **Correggere un modello non tocca le attività già generate.** Un'attività in
 * corso è lavoro di qualcuno, con una scadenza su cui si è organizzato;
 * riscriverla da sotto perché il modello è cambiato sposterebbe le date di
 * tutti senza avvisare nessuno. Il nuovo peso e i nuovi giorni valgono per le
 * pratiche successive - e per le esistenti c'è il ricalcolo, che si chiede.
 */
class WorkItemTemplateService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?GrantProgram $program = null): WorkItemTemplate
    {
        return WorkItemTemplate::query()->create([
            'tenant_id' => $program->tenant_id ?? (string) config('fianca.default_tenant', 'default'),
            'grant_program_id' => $program?->id,
            'title' => trim((string) $data['title']),
            'description' => $this->testo($data['description'] ?? null),
            'category' => $this->testo($data['category'] ?? null) ?? 'istruttoria',
            'weight' => (int) ($data['weight'] ?? 1),
            'days_before_reference' => (int) ($data['days_before_reference'] ?? 0),
            'sort_order' => (int) ($data['sort_order'] ?? $this->prossimoOrdine($program)),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(WorkItemTemplate $template, array $data): WorkItemTemplate
    {
        $template->update([
            'title' => trim((string) ($data['title'] ?? $template->title)),
            'description' => array_key_exists('description', $data)
                ? $this->testo($data['description'])
                : $template->description,
            'category' => $this->testo($data['category'] ?? null) ?? $template->category,
            'weight' => (int) ($data['weight'] ?? $template->weight),
            'days_before_reference' => (int) ($data['days_before_reference'] ?? $template->days_before_reference),
            'sort_order' => (int) ($data['sort_order'] ?? $template->sort_order),
            'is_active' => array_key_exists('is_active', $data)
                ? (bool) $data['is_active']
                : $template->is_active,
        ]);

        return $template->refresh();
    }

    /**
     * Toglie un modello, se si può togliere.
     *
     * @return string cosa è stato fatto: `deleted` o `deactivated`
     */
    public function remove(WorkItemTemplate $template): string
    {
        if ($this->usesOf($template) > 0) {
            /*
             * Non è un rifiuto: è la stessa intenzione, eseguita in un modo
             * che non rompe le pratiche in corso. Rifiutare e fermarsi
             * lascerebbe in elenco un modello che nessuno vuole più, e
             * qualcuno lo userebbe.
             */
            $template->update(['is_active' => false]);

            return 'deactivated';
        }

        $template->delete();

        return 'deleted';
    }

    /**
     * Quante attività sono già nate da questo modello.
     */
    public function usesOf(WorkItemTemplate $template): int
    {
        return WorkItem::query()->where('work_item_template_id', $template->id)->count();
    }

    /**
     * I modelli di un bando, oppure i generici dello studio.
     *
     * @return Collection<int, WorkItemTemplate>
     */
    public function listFor(?GrantProgram $program): Collection
    {
        return WorkItemTemplate::query()
            ->when(
                $program === null,
                fn ($query) => $query->whereNull('grant_program_id'),
                fn ($query) => $query->where('grant_program_id', $program->id)
            )
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Il riepilogo che serve alla pagina di un bando.
     *
     * Porta con sé **quali modelli valgono davvero**: quelli del bando se ce
     * ne sono, altrimenti i generici. La domanda «ma allora questo bando cosa
     * genera» è la prima che si fa guardando due elenchi vicini, e senza
     * risposta si finirebbe per duplicare i generici su ogni bando.
     *
     * @return array<string, mixed>
     */
    public function overviewFor(GrantProgram $program): array
    {
        $propri = $this->listFor($program);
        $generici = $this->listFor(null);

        $attiviPropri = $propri->where('is_active', true);
        $usaProprio = $attiviPropri->isNotEmpty();

        return [
            'own' => $propri->map(fn (WorkItemTemplate $t): array => $this->riga($t))->values()->all(),
            'generic' => $generici->map(fn (WorkItemTemplate $t): array => $this->riga($t))->values()->all(),
            'in_use' => $usaProprio ? 'own' : ($generici->where('is_active', true)->isNotEmpty() ? 'generic' : 'none'),
            'total_weight' => ($usaProprio ? $attiviPropri : $generici->where('is_active', true))
                ->sum('weight'),
            'notice' => $usaProprio
                ? 'Questo bando ha attività proprie: i modelli generici dello studio non si '
                    .'aggiungono, vengono sostituiti.'
                : ($generici->where('is_active', true)->isNotEmpty()
                    ? 'Questo bando non ha attività proprie: si usano i modelli generici dello studio.'
                    : 'Nessun modello attivo, né di questo bando né generico: la generazione delle '
                        .'attività non parte.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function riga(WorkItemTemplate $template): array
    {
        return [
            'id' => $template->id,
            'title' => $template->title,
            'description' => $template->description,
            'category' => $template->category,
            'weight' => $template->weight,
            'days_before_reference' => $template->days_before_reference,
            'sort_order' => $template->sort_order,
            'is_active' => $template->is_active,
            'is_generic' => $template->isGeneric(),

            // Quante pratiche lo stanno già usando: è il dato che decide se
            // togliendolo si cancella o si disattiva, e va detto PRIMA.
            'uses' => $this->usesOf($template),
        ];
    }

    private function prossimoOrdine(?GrantProgram $program): int
    {
        $ultimo = WorkItemTemplate::query()
            ->when(
                $program === null,
                fn ($query) => $query->whereNull('grant_program_id'),
                fn ($query) => $query->where('grant_program_id', $program->id)
            )
            ->max('sort_order');

        return $ultimo === null ? 0 : ((int) $ultimo) + 1;
    }

    private function testo(mixed $valore): ?string
    {
        if ($valore === null) {
            return null;
        }

        $pulito = trim((string) $valore);

        return $pulito === '' ? null : $pulito;
    }
}
