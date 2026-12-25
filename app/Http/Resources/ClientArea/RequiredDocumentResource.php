<?php

namespace App\Http\Resources\ClientArea;

use App\Models\GrantApplicationDocument;

/**
 * Un documento richiesto da una pratica, nel percorso guidato del cliente.
 *
 * Il motivo del rifiuto c'e': senza, un documento rifiutato e' un vicolo
 * cieco e il cliente ricarica lo stesso file.
 *
 * @mixin GrantApplicationDocument
 */
class RequiredDocumentResource extends ClientAreaResource
{
    /**
     * @return array<string, mixed>
     */
    protected function allowed(): array
    {
        /** @var GrantApplicationDocument $document */
        $document = $this->resource;

        $linked = $document->clientDocument;

        return [
            'id' => $document->id,
            'title' => $document->displayTitle(),
            'phase_label' => $document->phaseLabel(),
            'phase_description' => $document->phase->clientDescription(),
            'is_mandatory' => $document->is_mandatory,

            // Serve al form di caricamento: il cliente carica dal requisito e
            // il tipo di documento è già deciso dal catalogo del bando.
            // Non è un dato riservato, è la riga di una tabella di anagrafica.
            'document_type_id' => $document->document_type_id,
            'date_needed' => $document->documentType?->dateNeeded(),

            'status' => $document->status,
            'status_label' => $document->clientStatusLabel(),
            'is_satisfied' => $document->isSatisfied(),

            // Le istruzioni scritte dall'operatore, nel bando o sulla pratica.
            'instructions' => $document->instructionsForClient(),
            'template_url' => $document->requirement->template_url ?? null,

            // Il documento in archivio che soddisfa il requisito: serve a far
            // capire al cliente che non deve ricaricarlo.
            'archived_document_title' => $linked->title ?? null,
            'expires_at' => $linked?->validUntil($document->maxAgeDays())?->toDateString(),
            // Il bando lo vuole recente: meglio dirlo prima che carichi quello vecchio.
            'max_age_days' => $document->maxAgeDays(),

            // Perche' e' stato rifiutato: e' il testo che lo studio ha
            // scritto per lui.
            'rejection_reason' => $linked !== null && $linked->isRejected()
                ? $linked->verification_note
                : null,

            'due_date' => $document->due_date?->toDateString(),
        ];
    }
}
