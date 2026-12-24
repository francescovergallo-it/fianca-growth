<?php

namespace App\Services\Drive;

use App\Models\ClientDocument;
use App\Models\GrantApplication;
use Illuminate\Support\Facades\DB;

/**
 * In quale cartella va un documento, dal suo tipo.
 *
 * Senza una corrispondenza certa si va in «99 Altro»: un documento nella
 * cartella sbagliata non lo cerca nessuno, uno in «Altro» sì.
 */
class DriveDocumentRouter
{
    /** Documenti dell'azienda: valgono per tutte le pratiche. */
    private const COMPANY = [
        'visura_camerale' => DriveFolderBlueprint::CLIENT_VISURE,
        'statuto' => DriveFolderBlueprint::CLIENT_SOCIETARIO,
        'atto_costitutivo' => DriveFolderBlueprint::CLIENT_SOCIETARIO,
        'libro_soci' => DriveFolderBlueprint::CLIENT_SOCIETARIO,
        'bilancio' => DriveFolderBlueprint::CLIENT_BILANCI,
        'bilancio_collegata' => DriveFolderBlueprint::CLIENT_BILANCI,
        'dichiarazione_redditi' => DriveFolderBlueprint::CLIENT_BILANCI,
        'dichiarazione_dimensione_impresa' => DriveFolderBlueprint::CLIENT_DIMENSIONE,
        'durc' => DriveFolderBlueprint::CLIENT_DURC,
        'rating_legalita' => DriveFolderBlueprint::CLIENT_DURC,
        'certificazione_parita_genere' => DriveFolderBlueprint::CLIENT_DURC,
        'societa_benefit' => DriveFolderBlueprint::CLIENT_DURC,
    ];

    /** Documenti di una pratica: servono solo se si sa quale. */
    private const APPLICATION = [
        'preventivo' => DriveFolderBlueprint::APPLICATION_PREVENTIVI,
        'accettazione_preventivo' => DriveFolderBlueprint::APPLICATION_PREVENTIVI,
        'conferma_ordine' => DriveFolderBlueprint::APPLICATION_PREVENTIVI,
        'fattura' => DriveFolderBlueprint::APPLICATION_FATTURE,
        'fattura_accompagnatoria' => DriveFolderBlueprint::APPLICATION_FATTURE,
        'ddt' => DriveFolderBlueprint::APPLICATION_FATTURE,
        'quietanza' => DriveFolderBlueprint::APPLICATION_QUIETANZE,
        'contabile_bonifico' => DriveFolderBlueprint::APPLICATION_QUIETANZE,
        'liberatoria_fornitore' => DriveFolderBlueprint::APPLICATION_QUIETANZE,
        'contratto_leasing' => DriveFolderBlueprint::APPLICATION_SPESE,
        'piano_rate' => DriveFolderBlueprint::APPLICATION_SPESE,
        'provvedimento_concessione' => DriveFolderBlueprint::APPLICATION_CONCESSIONE,
        'domanda_presentata' => DriveFolderBlueprint::APPLICATION_DOMANDA,
        'dichiarazione_de_minimis' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
        'dichiarazione_requisiti' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
        'dichiarazione_dnsh' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
        'matrice_ambientale' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
        'verifica_climatica' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
        'relazione_tecnico_estimativa' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
        'computo_metrico' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
        'perizia_giurata_collegate' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
        'cv_consulente' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
        'delibera_finanziamento' => DriveFolderBlueprint::APPLICATION_DOMANDA_RICEVUTO,
    ];

    /**
     * @return array{node: string, application: GrantApplication|null}
     */
    public function route(ClientDocument $document): array
    {
        $code = (string) $document->documentType?->code;

        if (isset(self::COMPANY[$code])) {
            return ['node' => self::COMPANY[$code], 'application' => null];
        }

        $application = isset(self::APPLICATION[$code]) ? $this->applicationOf($document) : null;

        return $application === null
            ? ['node' => DriveFolderBlueprint::CLIENT_ALTRO, 'application' => null]
            : ['node' => self::APPLICATION[$code], 'application' => $application];
    }

    /**
     * La pratica del documento, se è una sola.
     *
     * Il documento appartiene al cliente: la pratica si ricava da dove è stato
     * collegato. Con due pratiche diverse non si sceglie.
     */
    private function applicationOf(ClientDocument $document): ?GrantApplication
    {
        $ids = collect()
            ->merge(DB::table('import_batches')->where('id', $document->import_batch_id)->pluck('grant_application_id'))
            ->merge(DB::table('grant_application_documents')->where('client_document_id', $document->id)->pluck('grant_application_id'))
            ->merge(DB::table('grant_applications')->where('grant_document_id', $document->id)->pluck('id'))
            ->merge(DB::table('document_requests')->where('fulfilled_document_id', $document->id)->pluck('grant_application_id'))
            ->merge(DB::table('procurement_documents')
                ->join('procurements', 'procurements.id', '=', 'procurement_documents.procurement_id')
                ->where('procurement_documents.client_document_id', $document->id)
                ->pluck('procurements.grant_application_id'))
            ->merge(DB::table('supplier_releases')
                ->join('procurements', 'procurements.id', '=', 'supplier_releases.procurement_id')
                ->where('supplier_releases.signed_document_id', $document->id)
                ->pluck('procurements.grant_application_id'))
            ->merge(DB::table('expense_payments')
                ->join('expenses', 'expenses.id', '=', 'expense_payments.expense_id')
                ->where('expense_payments.proof_document_id', $document->id)
                ->pluck('expenses.grant_application_id'))
            ->filter()->unique();

        return $ids->count() === 1
            ? GrantApplication::query()->where('client_id', $document->client_id)->find($ids->first())
            : null;
    }
}
