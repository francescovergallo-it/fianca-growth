<?php

namespace App\Exceptions;

use App\Services\Grants\Documents\DocumentChangePlan;
use Exception;
use Illuminate\Http\RedirectResponse;

/**
 * La modifica tocca delle pratiche e nessuno ne ha ancora confermato l'anteprima.
 *
 * Nasce dentro la transazione del salvataggio, che quindi si annulla per
 * intero: annullare dall'anteprima non lascia niente da disfare.
 */
class DocumentChangesNeedConfirmation extends Exception
{
    public function __construct(public readonly DocumentChangePlan $plan, public readonly bool $stale)
    {
        parent::__construct($stale
            ? 'I dati sono cambiati dopo l\'anteprima: ricontrollala e conferma di nuovo. Non è stato salvato niente.'
            : 'Questa modifica riguarda pratiche già aperte: controlla l\'anteprima e conferma.');
    }

    public function report(): bool
    {
        // Non è un errore: è una domanda a chi sta salvando.
        return true;
    }

    public function render(): RedirectResponse
    {
        return back()
            ->withErrors(['documents_token' => $this->getMessage()])
            ->with('document_changes', $this->plan->toArray() + ['stale' => $this->stale]);
    }
}
