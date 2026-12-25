<?php

namespace App\Services\Drive;

use App\Support\SecretSanitizer;
use App\Support\TlsVerification;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Verifica che i riferimenti a Google Drive salvati a database esistano
 * ancora.
 *
 * Serve nel momento del passaggio al Drive condiviso. Spostando i file su
 * Google, **gli id cambiano**: le colonne `google_drive_folder_id` e
 * `*_drive_file_id` continuano a contenere gli id vecchi, che puntano a
 * qualcosa che non c'è più.
 *
 * Senza questa verifica l'errore si manifesterebbe un cliente alla volta, mesi
 * dopo, come «l'archivio di quell'azienda non si apre» — e sarebbe
 * indistinguibile da un problema di permessi.
 *
 * Si esegue **due volte**: prima dello spostamento, per avere la fotografia di
 * cosa c'è; dopo, per sapere cosa è rimasto indietro.
 */
class GoogleDriveAudit
{
    /**
     * Le colonne che contengono un id di Google Drive.
     *
     * Elenco esplicito e non ricavato dallo schema: una colonna nuova che
     * contiene un id di Drive deve comparire **qui**, e il test che confronta
     * questo elenco con lo schema lo impone. Una ricerca automatica per nome
     * sembrerebbe più furba e salterebbe la prima colonna chiamata
     * diversamente.
     *
     * @var array<string, array{label: string, name: string|null, columns: array<int, string>}>
     */
    public const SOURCES = [
        'clients' => [
            'label' => 'Aziende',
            'name' => 'company_name',
            'columns' => ['google_drive_folder_id'],
        ],
        'projects' => [
            'label' => 'Commesse',
            'name' => 'name',
            'columns' => ['google_drive_folder_id', 'last_visura_drive_file_id'],
        ],
        'project_phases' => [
            'label' => 'Fasi',
            'name' => 'phase',
            'columns' => ['google_drive_file_id'],
        ],
        'grant_programs' => [
            'label' => 'Bandi',
            'name' => 'name',
            'columns' => [
                'google_drive_folder_id',
                'awarded_practice_drive_file_id',
                'closed_practice_drive_file_id',
            ],
        ],
        'project_grant_checklists' => [
            'label' => 'Checklist di bando',
            'name' => 'document_name',
            'columns' => ['google_drive_file_id'],
        ],
        'client_documents' => [
            'label' => 'Documenti cliente',
            'name' => 'original_filename',
            'columns' => ['google_drive_file_id'],
        ],
        'grant_application_documents' => [
            'label' => 'Documenti di pratica',
            'name' => null,
            'columns' => ['google_drive_file_id'],
        ],

        /*
         * Anche le cartelle dell'archivio si verificano.
         *
         * `drive_folders` è il registro dei nodi creati da
         * `DriveFolderProvisioner`, e quegli id si rompono esattamente come
         * gli altri: una cartella eliminata o spostata a mano su Drive lascia
         * qui un id che non punta a niente, e il prossimo documento finirebbe
         * in un posto che non esiste.
         */
        'drive_copies' => [
            'label' => 'Copie dei documenti',
            'name' => null,
            'columns' => ['drive_file_id'],
        ],
        'drive_folders' => [
            'label' => 'Cartelle dell\'archivio',
            'name' => 'name',
            'columns' => ['drive_folder_id'],
        ],
        'document_intakes' => [
            'label' => 'Cartelle da cui si sono presi documenti',
            'name' => 'label',
            'columns' => ['drive_folder_id'],
        ],
        'document_intake_files' => [
            'label' => 'Documenti da riconoscere',
            'name' => 'filename',
            'columns' => ['drive_file_id'],
        ],
    ];

    public function __construct(private readonly GoogleDriveContext $context) {}

    /**
     * Tutti i riferimenti salvati, raggruppati per tabella e colonna.
     *
     * @return array<int, array{table: string, label: string, column: string, id: int, name: string, drive_id: string}>
     */
    public function references(): array
    {
        $righe = [];

        foreach (self::SOURCES as $table => $meta) {
            foreach ($meta['columns'] as $column) {
                $select = ['id', $column];

                if ($meta['name'] !== null) {
                    $select[] = $meta['name'];
                }

                $risultati = DB::table($table)
                    ->whereNotNull($column)
                    ->where($column, '!=', '')
                    ->get($select);

                foreach ($risultati as $riga) {
                    $righe[] = [
                        'table' => $table,
                        'label' => $meta['label'],
                        'column' => $column,
                        'id' => (int) $riga->id,
                        'name' => $meta['name'] !== null
                            ? (string) ($riga->{$meta['name']} ?? '')
                            : '#'.$riga->id,
                        'drive_id' => (string) $riga->{$column},
                    ];
                }
            }
        }

        return $righe;
    }

    /**
     * Verifica ogni riferimento contro Google Drive.
     *
     * Gli id si verificano **una volta sola** anche quando compaiono su righe
     * diverse: lo stesso documento riusato da tre pratiche è un id solo, e
     * interrogarlo tre volte consuma la quota dell'API senza aggiungere
     * niente.
     *
     * @return array<int, array<string, mixed>> le righe non raggiungibili
     */
    public function findBroken(?callable $onProgress = null): array
    {
        $riferimenti = $this->references();
        $drive = $this->drive();

        /** @var array<string, array{ok: bool, reason: string|null, in_shared_drive: bool}> $esiti */
        $esiti = [];
        $rotti = [];

        foreach ($riferimenti as $riferimento) {
            $driveId = $riferimento['drive_id'];

            if (! array_key_exists($driveId, $esiti)) {
                $esiti[$driveId] = $this->probe($drive, $driveId);

                if ($onProgress !== null) {
                    $onProgress($driveId, $esiti[$driveId]);
                }
            }

            $esito = $esiti[$driveId];

            if ($esito['ok'] && $esito['in_shared_drive']) {
                continue;
            }

            $rotti[] = [
                ...$riferimento,
                'reason' => $esito['ok']
                    ? 'Raggiungibile, ma FUORI dal Drive condiviso configurato.'
                    : (string) $esito['reason'],
            ];
        }

        return $rotti;
    }

    /**
     * Interroga un singolo id.
     *
     * @return array{ok: bool, reason: string|null, in_shared_drive: bool}
     */
    private function probe(Drive $drive, string $driveId): array
    {
        try {
            $file = $drive->files->get($driveId, $this->context->fileOptions([
                'fields' => 'id,name,trashed,driveId',
            ]));
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'reason' => $this->readableError($exception),
                'in_shared_drive' => false,
            ];
        }

        if (($file->trashed ?? false) === true) {
            return [
                'ok' => false,
                'reason' => 'Nel cestino di Drive.',
                'in_shared_drive' => false,
            ];
        }

        $atteso = $this->context->sharedDriveId();

        /*
         * Senza un Drive condiviso configurato non c'è un «dentro» da
         * verificare: il riferimento è buono se esiste.
         */
        if ($atteso === null) {
            return ['ok' => true, 'reason' => null, 'in_shared_drive' => true];
        }

        return [
            'ok' => true,
            'reason' => null,
            'in_shared_drive' => (string) ($file->driveId ?? '') === $atteso,
        ];
    }

    /**
     * Prova l'accesso al Drive condiviso.
     *
     * È il primo controllo da fare: **il service account va aggiunto come
     * membro** del Drive condiviso, e se non lo è ogni altra verifica
     * risponde «non trovato» facendo sembrare rotto tutto.
     *
     * @return array{ok: bool, message: string}
     */
    public function testAccess(): array
    {
        $driveId = $this->context->sharedDriveId();

        if ($driveId === null) {
            return [
                'ok' => true,
                'message' => 'Nessun Drive condiviso configurato: si usa il Drive personale'
                    .($this->context->impersonatedUser() !== null
                        ? ' impersonando '.$this->context->impersonatedUser().'.'
                        : ' del service account.'),
            ];
        }

        try {
            $drive = $this->drive();
            $info = $drive->drives->get($driveId, ['fields' => 'id,name']);
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'message' => 'Drive condiviso non raggiungibile. '.$this->readableError($exception),
            ];
        }

        return [
            'ok' => true,
            'message' => sprintf('Drive condiviso «%s» raggiungibile.', (string) ($info->name ?? $driveId)),
        ];
    }

    private function drive(): Drive
    {
        if (! class_exists(Drive::class)) {
            throw new RuntimeException('La libreria google/apiclient non è installata.');
        }

        $credentials = (string) config('services.google_drive.service_account_credentials');

        if ($credentials === '') {
            throw new RuntimeException('Credenziali del service account Google non configurate.');
        }

        $path = str_starts_with($credentials, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:\\\\/', $credentials) === 1
            ? $credentials
            : base_path($credentials);

        if (! file_exists($path)) {
            throw new RuntimeException('File delle credenziali non trovato: '.$path);
        }

        $client = new GoogleClient;
        $client->setAuthConfig($path);
        $client->setScopes([Drive::DRIVE_READONLY]);
        $client->setHttpClient(new GuzzleClient(
            TlsVerification::guzzleOptions('google_workspace')
        ));

        $subject = $this->context->impersonatedUser();

        if ($subject !== null) {
            $client->setSubject($subject);
        }

        return new Drive($client);
    }

    /**
     * Traduce l'errore di Google in qualcosa su cui si può agire.
     *
     * «404» non dice se il file è stato spostato o se il service account non è
     * membro del Drive: sono due interventi diversi.
     */
    private function readableError(Throwable $exception): string
    {
        $messaggio = $exception->getMessage();

        /*
         * «API non abilitata» è anch'esso un 403, e va distinto PRIMA.
         *
         * Confuso con un problema di permessi manda a ricontrollare la
         * condivisione del Drive all'infinito: la condivisione è giusta, è il
         * progetto Google che non ha il servizio acceso. È un intervento in un
         * altro posto (console Google, non Drive) e lo fa un'altra persona.
         */
        if (str_contains($messaggio, 'accessNotConfigured')
            || str_contains($messaggio, 'SERVICE_DISABLED')
            || str_contains($messaggio, 'has not been used in project')) {
            return 'L\'API Google Drive non è abilitata nel progetto Google del service '
                .'account. Non è un problema di condivisione: va accesa dalla console '
                .'Google (API e servizi → Abilita API → Google Drive API), poi '
                .'ripassano un paio di minuti prima che valga.';
        }

        if (str_contains($messaggio, 'notFound') || str_contains($messaggio, '404')) {
            return 'Non trovato: spostato, eliminato, oppure il service account '
                .'non è membro del Drive che lo contiene.';
        }

        if (str_contains($messaggio, 'forbidden') || str_contains($messaggio, '403')) {
            return 'Accesso negato: il service account non ha i permessi su questo file.';
        }

        if (str_contains($messaggio, 'unauthorized') || str_contains($messaggio, '401')) {
            return 'Credenziali rifiutate: controlla il file del service account.';
        }

        return SecretSanitizer::sanitize($messaggio);
    }
}
