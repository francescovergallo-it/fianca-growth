<?php

use App\Enums\GrantApplicationStatus;
use App\Enums\GrantPhase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Migrazione dei dati: ogni commessa collegata a un bando diventa una pratica.
 *
 * IDEMPOTENTE: salta i progetti per cui esiste già una pratica con quel
 * `migrated_from_project_id`. Rieseguirla non duplica nulla.
 *
 * REVERSIBILE in modo mirato: `down()` elimina SOLO le righe create da questa
 * migrazione, riconosciute dalle colonne `migrated_from_*`. Le pratiche
 * inserite a mano dopo la migrazione non vengono toccate.
 *
 * LE COLONNE VECCHIE RESTANO. `projects.grant_reference_id`,
 * `total_investment_amount`, `cig_code`, `final_reporting_due_date` e la
 * tabella `project_grant_checklists` continuano a esistere. Si rimuovono in
 * una migrazione separata, dopo che la fase 3 è stata validata in esercizio:
 * se la mappatura qui sotto si rivelasse sbagliata su un dato reale,
 * l'originale deve essere ancora leggibile.
 */
return new class extends Migration
{
    public function up(): void
    {
        $projects = DB::table('projects')
            ->whereNotNull('grant_reference_id')
            ->whereNull('deleted_at')
            ->get();

        foreach ($projects as $project) {
            $existing = DB::table('grant_applications')
                ->where('migrated_from_project_id', $project->id)
                ->first();

            if ($existing !== null) {
                continue;
            }

            $now = Carbon::now();

            $applicationId = DB::table('grant_applications')->insertGetId([
                'tenant_id' => $project->tenant_id ?? 'default',
                'client_id' => $project->client_id,
                'grant_program_id' => $project->grant_reference_id,
                'project_id' => $project->id,

                // Il nome della commessa è l'unico identificativo disponibile:
                // meglio di un codice vuoto che nessuno sa ricollegare.
                'code' => $this->codeFor($project),
                'cig' => $project->cig_code ?? null,

                'requested_at' => $project->start_date ?? null,
                'final_reporting_due_date' => $project->final_reporting_due_date ?? null,
                'planned_investment_amount' => $project->total_investment_amount ?? null,

                'status' => $this->statusFor($project)->value,

                'internal_notes' => 'Pratica creata dalla migrazione della commessa #'
                    .$project->id.' ('.$project->name.'). Verificare importi, date e stato.',

                'migrated_from_project_id' => $project->id,
                'created_by' => $project->created_by ?? null,
                'updated_by' => $project->updated_by ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // Lo storico parte con il passaggio di migrazione: senza, la
            // pratica sembrerebbe ferma nello stesso stato da sempre e il
            // motore di avvisi la segnalerebbe a torto.
            DB::table('grant_application_status_history')->insert([
                'grant_application_id' => $applicationId,
                'from_status' => null,
                'to_status' => $this->statusFor($project)->value,
                'user_id' => null,
                'note' => 'Stato iniziale dedotto dalla migrazione della commessa.',
                'changed_at' => $project->updated_at ?? $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->migrateChecklists($project->id, $applicationId);
        }
    }

    public function down(): void
    {
        // Prima i documenti: hanno una chiave esterna verso le pratiche.
        DB::table('grant_application_documents')
            ->whereNotNull('migrated_from_checklist_id')
            ->delete();

        DB::table('grant_application_status_history')
            ->whereIn(
                'grant_application_id',
                DB::table('grant_applications')
                    ->whereNotNull('migrated_from_project_id')
                    ->pluck('id')
            )
            ->delete();

        DB::table('grant_applications')
            ->whereNotNull('migrated_from_project_id')
            ->delete();
    }

    /**
     * Stato iniziale, dedotto in modo prudente.
     *
     * Non si prova a indovinare se la domanda è stata presentata o ammessa:
     * il progetto non contiene quell'informazione. Una pratica dichiarata
     * «ammessa» a torto farebbe partire controlli di rendicontazione su una
     * domanda mai inviata, quindi si resta sempre un passo indietro.
     *
     * I valori confrontati sono quelli **che la colonna può davvero
     * contenere**: `projects.status` è un enum a database
     * (`draft|active|paused|completed|archived`). La versione precedente
     * cercava `chiuso`, `completato`, `closed`, `sospeso`, `annullato` — nessuno
     * dei quali esiste, quindi *ogni* commessa migrata diventava «in
     * preparazione», comprese quelle chiuse. SQLite non applica gli enum e i
     * test scrivevano i valori italiani, così la mappatura sembrava funzionare
     * su dati che in produzione non possono esistere; MariaDB rifiuta
     * l'inserimento e l'ha reso evidente.
     *
     * `paused` resta «in preparazione» e non «archiviata»: una commessa
     * sospesa non è chiusa, e archiviarla la farebbe sparire dagli elenchi
     * invece di tenerla sotto gli occhi.
     */
    private function statusFor(object $project): GrantApplicationStatus
    {
        $status = mb_strtolower(trim((string) ($project->status ?? '')));

        /*
         * Si tollerano anche le varianti testuali: la colonna è un enum oggi,
         * ma un database restaurato da un backup più vecchio potrebbe
         * contenere testo libero, e in quel caso una mappatura troppo rigida
         * riporterebbe lo stesso errore che questa correzione elimina.
         */
        if (in_array($status, ['completed', 'completato', 'chiuso', 'closed'], true)) {
            return GrantApplicationStatus::Chiusa;
        }

        if (in_array($status, ['archived', 'archiviato', 'annullato'], true)) {
            return GrantApplicationStatus::Archiviata;
        }

        return GrantApplicationStatus::InPreparazione;
    }

    private function codeFor(object $project): string
    {
        $name = trim((string) ($project->name ?? ''));

        return $name !== '' ? mb_substr($name, 0, 200) : 'Commessa #'.$project->id;
    }

    /**
     * Le checklist di progetto diventano documenti della pratica.
     *
     * Il vecchio modello non sapeva in quale fase del bando servisse un
     * documento: tutte finiscono in `application`, che è la fase più
     * frequente, e la nota lo dichiara perché un operatore possa correggere.
     */
    private function migrateChecklists(int $projectId, int $applicationId): void
    {
        $checklists = DB::table('project_grant_checklists')
            ->where('project_id', $projectId)
            ->orderBy('id')
            ->get();

        // Associazione per nome con il catalogo dei tipi: se c'è un tipo con
        // quel nome, il documento nasce già classificato.
        $typeIdsByName = [];

        foreach (DB::table('document_types')->select('id', 'name')->get() as $type) {
            $typeIdsByName[mb_strtolower(trim((string) $type->name))] = $type->id;
        }

        $now = Carbon::now();

        foreach ($checklists as $index => $checklist) {
            $exists = DB::table('grant_application_documents')
                ->where('migrated_from_checklist_id', $checklist->id)
                ->exists();

            if ($exists) {
                continue;
            }

            $name = mb_strtolower(trim((string) ($checklist->document_name ?? '')));

            DB::table('grant_application_documents')->insert([
                'grant_application_id' => $applicationId,
                'grant_document_requirement_id' => null,
                'client_document_id' => null,

                // Se il nome della checklist corrisponde a un tipo in
                // catalogo, il documento nasce classificato e può beneficiare
                // del riuso dall'archivio.
                'document_type_id' => $typeIdsByName[$name] ?? null,

                'phase' => GrantPhase::Application->value,
                'is_mandatory' => true,
                'status' => $this->documentStatusFor((string) ($checklist->status ?? '')),

                'title' => $checklist->document_name ?? null,
                'due_date' => $checklist->due_date ?? null,
                'delivered_at' => $checklist->delivered_at ?? null,

                'note' => trim(implode("\n", array_filter([
                    $checklist->description ?? null,
                    $checklist->notes ?? null,
                    'Migrato dalla checklist di progetto #'.$checklist->id
                        .'. La fase è stata impostata a «Domanda»: verificare.',
                ]))),

                'google_drive_file_id' => $checklist->google_drive_file_id ?? null,
                'google_drive_file_url' => $checklist->google_drive_file_url ?? null,

                'migrated_from_checklist_id' => $checklist->id,
                'sort_order' => $index,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

    }

    private function documentStatusFor(string $checklistStatus): string
    {
        return $checklistStatus === 'done' ? 'provided' : 'missing';
    }
};
