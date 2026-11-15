<?php

namespace App\Http\Requests\Concerns;

use App\Models\Project;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Autorizzazione per le FormRequest annidate sotto una commessa.
 *
 * Il middleware `resource.access` ha già verificato la visibilità del
 * progetto, questa è la seconda barriera: se qualcuno togliesse il
 * middleware dalla rotta, la richiesta resterebbe comunque negata.
 */
trait AuthorizesProjectWrite
{
    public function authorize(): bool
    {
        $project = $this->route('project');

        if (! $project instanceof Project) {
            return false;
        }

        return (bool) $this->user()?->can('update', $project);
    }

    /**
     * Regola per i campi che puntano a un cliente: l'ID deve esistere
     * e appartenere ai clienti visibili all'utente.
     */
    protected function visibleClientIdRule(): Exists
    {
        return $this->visibleIdRule('clients');
    }

    protected function visibleProjectIdRule(): Exists
    {
        return $this->visibleIdRule('projects');
    }

    private function visibleIdRule(string $table): Exists
    {
        $rule = Rule::exists($table, 'id');

        $visibleClientIds = $this->user()?->visibleClientIds();

        // null = nessun limite (admin)
        if ($visibleClientIds === null) {
            return $rule;
        }

        $column = $table === 'clients' ? 'id' : 'client_id';

        // L'array vuoto non è un filtro valido in SQL: [0] non corrisponde
        // a nessuna chiave e nega tutto, che è il comportamento corretto.
        return $rule->whereIn($column, $visibleClientIds !== [] ? $visibleClientIds : [0]);
    }
}
