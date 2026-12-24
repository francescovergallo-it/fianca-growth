<?php

namespace App\Services\Drive;

use App\Models\Client;
use App\Models\DriveFolder;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Services\Settings\SettingsManager;
use App\Services\Tenancy\TenantContext;
use App\Support\SecretSanitizer;
use App\Support\TlsVerification;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Crea l'archivio su Drive secondo `DriveFolderBlueprint`.
 *
 * Tre proprietà, in ordine di importanza.
 *
 * **Idempotente.** Si può rieseguire quante volte si vuole: ogni nodo già
 * registrato in `drive_folders` viene riusato. Un provisioning che duplica è
 * peggio di uno che non parte, perché i documenti si dividono fra le due copie.
 *
 * **Adotta ciò che trova.** Al primo giro il Drive può già contenere cartelle
 * create a mano. Se sotto il genitore esiste **esattamente una** cartella con
 * quel nome, si adotta invece di crearne una seconda. Se ce ne sono due, si
 * **ferma** e lo dice: scegliere a caso fra due cartelle omonime significa
 * mettere i documenti in quella sbagliata una volta su due, e non accorgersene.
 *
 * **Si può provare a vuoto.** `plan()` restituisce cosa verrebbe creato senza
 * toccare niente — e funziona anche senza accesso a Drive, perché la struttura
 * è un dato.
 *
 * I rami nascono quando servono
 * -----------------------------
 * Decisione del committente: l'azienda nasce con anagrafica, bilanci, DURC e
 * «Altro»; il ramo di una commessa nasce con la commessa, quello di una pratica
 * con la pratica. Creare in anticipo cartelle per cose che potrebbero non
 * esistere mai rende il Drive illeggibile, ed è il motivo per cui si smette di
 * usarlo.
 */
class DriveFolderProvisioner
{
    private const FOLDER_MIME = 'application/vnd.google-apps.folder';

    private const SHORTCUT_MIME = 'application/vnd.google-apps.shortcut';

    public const CLIENTS_OFF = 'La copia dei documenti dei clienti sul Drive è spenta nelle Configurazioni.';

    private ?Drive $drive = null;

    public function __construct(
        private readonly GoogleDriveContext $context,
        private readonly DriveFolderBlueprint $blueprint,
        private readonly TenantContext $tenants,
        private readonly SettingsManager $settings,
    ) {}

    /**
     * La scrittura è possibile?
     *
     * Serve un Drive condiviso: creare l'archivio nel Drive personale di una
     * persona è esattamente ciò da cui si sta uscendo, e farlo renderebbe il
     * passaggio successivo più costoso invece di meno.
     */
    public function isReady(): bool
    {
        return $this->readinessProblem() === null;
    }

    /**
     * Il Drive in uso è davvero di questo studio?
     *
     * Uno studio che non ha indicato il suo eredita quello della piattaforma:
     * scriverci metterebbe i documenti dei suoi clienti nel Drive di un altro.
     */
    private function driveBelongsToStudio(): bool
    {
        return $this->tenantId() === $this->tenants->defaultTenantId()
            || $this->settings->hasOwnRow('studio.drive_shared_drive_id');
    }

    /**
     * Lo studio ha acceso la copia dei dati dei suoi clienti?
     *
     * Conta solo la scelta dello studio stesso: non si eredita da nessuno.
     */
    public function allowsClientDocuments(): bool
    {
        return $this->settings->hasOwnRow('studio.drive_client_documents')
            && $this->settings->get('studio.drive_client_documents') === true;
    }

    /**
     * Come `readinessProblem()`, per tutto ciò che riguarda un cliente: file,
     * ma anche cartelle, che ne portano il nome.
     */
    public function clientDocumentsProblem(): ?string
    {
        return $this->readinessProblem() ?? ($this->allowsClientDocuments()
            ? null
            : self::CLIENTS_OFF);
    }

    public function readinessProblem(): ?string
    {
        if (! $this->context->usesSharedDrive()) {
            return 'Nessun Drive condiviso configurato (GOOGLE_DRIVE_SHARED_DRIVE_ID). '
                .'L\'archivio non si crea nel Drive personale di una persona: è la '
                .'situazione da cui si sta uscendo.';
        }

        if (! $this->driveBelongsToStudio()) {
            return 'Lo studio non ha indicato un suo Drive condiviso nelle Impostazioni.';
        }

        if (blank(config('services.google_drive.service_account_credentials'))) {
            return 'Credenziali del service account non configurate.';
        }

        return null;
    }

    // ------------------------------------------------------------------
    // La prova a vuoto
    // ------------------------------------------------------------------

    /**
     * Cosa verrebbe creato, senza toccare Drive.
     *
     * I percorsi sono **completi**: un nodo di una pratica risale fino alla
     * radice passando per l'azienda. Mostrare un percorso troncato
     * renderebbe la prova a vuoto inutile proprio nel suo scopo — far leggere
     * la struttura prima che esista.
     *
     * @return array<int, array{node: string, path: string, exists: bool}>
     */
    public function plan(?Client $client = null, ?Project $project = null, ?GrantApplication $application = null, ?GrantProgram $program = null): array
    {
        $gruppi = [[
            DriveFolderBlueprint::OWNER_STUDIO,
            0,
            $this->blueprint->studio(),
            [],
        ]];

        if ($client !== null) {
            $gruppi[] = [
                $client->getMorphClass(),
                $client->id,
                $this->blueprint->client(),
                [DriveFolderBlueprint::CLIENT_ROOT => $this->blueprint->clientFolderName($client)],
            ];
        }

        if ($project !== null) {
            $gruppi[] = [
                $project->getMorphClass(),
                $project->id,
                $this->blueprint->project(),
                [DriveFolderBlueprint::PROJECT_ROOT => $this->blueprint->projectFolderName($project)],
            ];
        }

        if ($application !== null) {
            $application->loadMissing('program:id,name');

            $gruppi[] = [
                $application->getMorphClass(),
                $application->id,
                $this->blueprint->application(),
                [DriveFolderBlueprint::APPLICATION_ROOT => $this->blueprint->applicationFolderName($application)],
            ];
        }

        if ($program !== null) {
            $anno = $this->blueprint->programYearOf($program);

            $gruppi[] = [DriveFolderBlueprint::OWNER_STUDIO, 0, $this->blueprint->programYear($anno), []];
            $gruppi[] = [
                $program->getMorphClass(),
                $program->id,
                $this->blueprint->program($anno),
                [DriveFolderBlueprint::PROGRAM_ROOT => $this->programFolderName($program)],
            ];
        }

        /*
         * Una mappa sola per risolvere i percorsi.
         *
         * I nodi di una pratica hanno per genitore un nodo dell'azienda: senza
         * una mappa unica la catena si fermerebbe al primo nodo di un altro
         * gruppo, e il percorso risulterebbe «05 Pratiche/PRA-001» invece di
         * «Clienti/Rossi Srl/05 Pratiche/PRA-001».
         */
        $tutti = [];

        foreach ($gruppi as [, , $nodi, $nomi]) {
            foreach ($nodi as $slug => $nodo) {
                $tutti[$slug] = [
                    'name' => $nomi[$slug] ?? $nodo['name'],
                    'parent' => $nodo['parent'],
                ];
            }
        }

        $righe = [];

        foreach ($gruppi as [$ownerType, $ownerId, $nodi]) {
            $esistenti = $this->registered($ownerType, $ownerId)
                ->pluck('drive_folder_id', 'node')
                ->all();

            foreach (array_keys($nodi) as $slug) {
                $righe[] = [
                    'node' => $slug,
                    'path' => $this->pathIn($slug, $tutti),
                    'exists' => array_key_exists($slug, $esistenti),
                ];
            }
        }

        return $righe;
    }

    /**
     * Il percorso leggibile di un nodo.
     *
     * @param  array<string, array{name: string|null, parent: string|null}>  $tutti
     */
    private function pathIn(string $slug, array $tutti): string
    {
        $pezzi = [];
        $corrente = $slug;

        // Guardia sulla profondita': un genitore scritto male creerebbe un
        // ciclo, e un ciclo qui bloccherebbe il comando invece di dirlo.
        $profondita = 0;

        while ($corrente !== null && $profondita++ < 20) {
            $nodo = $tutti[$corrente] ?? null;

            if ($nodo === null) {
                $pezzi[] = '?'.$corrente;

                break;
            }

            $pezzi[] = (string) $nodo['name'];
            $corrente = $nodo['parent'];
        }

        return implode('/', array_reverse($pezzi));
    }

    // ------------------------------------------------------------------
    // La creazione
    // ------------------------------------------------------------------

    /**
     * Crea (o riusa) i nodi dello studio. Restituisce slug => id di Drive.
     *
     * @return array<string, string>
     */
    public function ensureStudio(): array
    {
        return $this->ensure(
            DriveFolderBlueprint::OWNER_STUDIO,
            0,
            $this->blueprint->studio(),
            [],
            fn (): string => (string) $this->context->sharedDriveId()
        );
    }

    /**
     * @return array<string, string>
     */
    public function ensureForClient(Client $client): array
    {
        $this->assertOwnTenant($client->tenant_id);

        // Qui passano anche commesse e pratiche: è il punto che nessuna strada salta.
        $problema = $this->clientDocumentsProblem();

        if ($problema !== null) {
            throw new RuntimeException($problema);
        }

        $studio = $this->ensureStudio();

        return $this->ensure(
            $client->getMorphClass(),
            $client->id,
            $this->blueprint->client(),
            [DriveFolderBlueprint::CLIENT_ROOT => $this->blueprint->clientFolderName($client)],
            fn (string $slug): string => $studio[$slug] ?? throw new RuntimeException(
                'Nodo dello studio mancante: '.$slug
            )
        );
    }

    /**
     * @return array<string, string>
     */
    public function ensureForProject(Project $project): array
    {
        $client = $project->client;

        if ($client === null) {
            throw new RuntimeException('La commessa non è collegata a un\'azienda.');
        }

        $cartelleCliente = $this->ensureForClient($client);

        return $this->ensure(
            $project->getMorphClass(),
            $project->id,
            $this->blueprint->project(),
            [DriveFolderBlueprint::PROJECT_ROOT => $this->blueprint->projectFolderName($project)],
            fn (string $slug): string => $cartelleCliente[$slug] ?? throw new RuntimeException(
                'Nodo dell\'azienda mancante: '.$slug
            )
        );
    }

    /**
     * @return array<string, string>
     */
    public function ensureForApplication(GrantApplication $application): array
    {
        $client = $application->client;

        if ($client === null) {
            throw new RuntimeException('La pratica non è collegata a un\'azienda.');
        }

        $application->loadMissing('program:id,name');

        $cartelleCliente = $this->ensureForClient($client);

        return $this->ensure(
            $application->getMorphClass(),
            $application->id,
            $this->blueprint->application(),
            [DriveFolderBlueprint::APPLICATION_ROOT => $this->blueprint->applicationFolderName($application)],
            fn (string $slug): string => $cartelleCliente[$slug] ?? throw new RuntimeException(
                'Nodo dell\'azienda mancante: '.$slug
            )
        );
    }

    /**
     * Il ramo di un bando, sotto «00 Studio/Bandi/anno».
     *
     * L'anno si decide alla nascita della cartella: se poi la data di apertura
     * cambia, la cartella resta dov'è.
     *
     * @return array<string, string>
     */
    public function ensureForProgram(GrantProgram $program): array
    {
        $this->assertOwnTenant($program->tenant_id);
        $year = $this->blueprint->programYearOf($program);

        return $this->ensure(
            $program->getMorphClass(),
            $program->id,
            $this->blueprint->program($year),
            [DriveFolderBlueprint::PROGRAM_ROOT => $this->programFolderName($program)],
            function (string $slug) use ($year): string {
                $studio = $this->ensureStudio();

                return $this->ensure(
                    DriveFolderBlueprint::OWNER_STUDIO,
                    0,
                    $this->blueprint->programYear($year),
                    [],
                    fn (string $parent): string => $studio[$parent]
                )[$slug];
            }
        );
    }

    /**
     * La cartella del bando già registrata, o null.
     */
    public function programFolderId(GrantProgram $program): ?string
    {
        return $this->registered($program->getMorphClass(), $program->id)
            ->where('node', DriveFolderBlueprint::PROGRAM_ROOT)
            ->value('drive_folder_id');
    }

    /**
     * Due bandi con lo stesso nome non condividono la cartella: il secondo
     * adotterebbe quella del primo.
     */
    private function programFolderName(GrantProgram $program): string
    {
        $name = $this->blueprint->programFolderName($program);

        $taken = DriveFolder::withoutTenancy()
            ->where('tenant_id', $this->tenantId())
            ->where('node', DriveFolderBlueprint::PROGRAM_ROOT)
            ->where('name', $name)
            ->where('owner_id', '!=', $program->id)
            ->exists();

        return $taken ? $name.' — #'.$program->id : $name;
    }

    private function tenantId(): string
    {
        return $this->tenants->tenantId() ?? $this->tenants->defaultTenantId();
    }

    /**
     * Il Drive in uso è quello dello studio corrente: predisporre qui
     * l'archivio di un altro studio metterebbe i suoi documenti nel Drive
     * sbagliato, senza errori.
     */
    private function assertOwnTenant(?string $tenantId): void
    {
        if (($tenantId ?? $this->tenants->defaultTenantId()) !== $this->tenantId()) {
            throw new RuntimeException('L\'archivio appartiene a un altro studio.');
        }
    }

    /**
     * @return Builder<DriveFolder>
     */
    private function registered(string $ownerType, int $ownerId): Builder
    {
        return DriveFolder::withoutTenancy()
            ->where('tenant_id', $this->tenantId())
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
    }

    /**
     * Il motore: per ogni nodo, riusa, adotta o crea.
     *
     * @param  array<string, array{name: string|null, parent: string|null}>  $nodi
     * @param  array<string, string>  $nomi  nomi che vengono dall'entità, non dalla struttura
     * @param  callable(string): string  $parentEsterno  risolve un genitore di un altro proprietario
     * @return array<string, string>
     */
    private function ensure(string $ownerType, int $ownerId, array $nodi, array $nomi, callable $parentEsterno): array
    {
        $problema = $this->readinessProblem();

        if ($problema !== null) {
            throw new RuntimeException($problema);
        }

        /** @var array<string, string> $risolti */
        $risolti = $this->registered($ownerType, $ownerId)->pluck('drive_folder_id', 'node')->all();

        if (array_diff_key($nodi, $risolti) === []) {
            return $risolti;
        }

        // Uno alla volta: due documenti caricati insieme per un'azienda nuova
        // creerebbero due cartelle uguali.
        return Cache::lock(sprintf('drive-folders:%s:%s:%d', $this->tenantId(), $ownerType, $ownerId), 300)
            ->block(120, fn (): array => $this->createMissing($ownerType, $ownerId, $nodi, $nomi, $parentEsterno));
    }

    /**
     * @param  array<string, array{name: string|null, parent: string|null}>  $nodi
     * @param  array<string, string>  $nomi
     * @param  callable(string): string  $parentEsterno
     * @return array<string, string>
     */
    private function createMissing(string $ownerType, int $ownerId, array $nodi, array $nomi, callable $parentEsterno): array
    {
        // Si rilegge: chi aveva il turno prima può averle già create.
        /** @var array<string, string> $risolti */
        $risolti = $this->registered($ownerType, $ownerId)->pluck('drive_folder_id', 'node')->all();

        foreach ($nodi as $slug => $nodo) {
            if (array_key_exists($slug, $risolti)) {
                continue;
            }

            $genitore = $nodo['parent'];

            $parentId = $genitore === null
                ? (string) $this->context->sharedDriveId()
                : ($risolti[$genitore] ?? $parentEsterno($genitore));

            $nome = $nomi[$slug] ?? (string) $nodo['name'];

            if (trim($nome) === '') {
                throw new RuntimeException('Nodo senza nome: '.$slug);
            }

            [$id, $adottata] = $this->findOrCreateFolder($parentId, $nome);

            DriveFolder::query()->create([
                'tenant_id' => $this->tenantId(),
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'node' => $slug,
                'drive_folder_id' => $id,
                'name' => $nome,
                'adopted' => $adottata,
            ]);

            $risolti[$slug] = $id;
        }

        return $risolti;
    }

    /**
     * Trova una cartella con questo nome sotto il genitore, o la crea.
     *
     * @return array{0: string, 1: bool} id e se è stata adottata
     */
    private function findOrCreateFolder(string $parentId, string $name): array
    {
        $esistenti = $this->findFolders($parentId, $name);

        if (count($esistenti) === 1) {
            return [$esistenti[0], true];
        }

        if (count($esistenti) > 1) {
            /*
             * Due cartelle omonime: ci si ferma.
             *
             * Scegliere la prima significa mettere i documenti in quella
             * sbagliata una volta su due, e non accorgersene. Google Drive
             * permette gli omonimi, quindi il caso è reale: va risolto a mano.
             */
            throw new RuntimeException(sprintf(
                'Sul Drive ci sono %d cartelle chiamate «%s» nella stessa posizione. '
                .'Unificale o rinominane una: scegliere a caso metterebbe i documenti '
                .'in quella sbagliata.',
                count($esistenti),
                $name
            ));
        }

        return [$this->createFolder($parentId, $name), false];
    }

    /**
     * @return array<int, string>
     */
    protected function findFolders(string $parentId, string $name): array
    {
        $query = sprintf(
            "'%s' in parents and name = '%s' and mimeType = '%s' and trashed = false",
            addslashes($parentId),
            addslashes($name),
            self::FOLDER_MIME
        );

        try {
            $files = $this->drive()->files->listFiles($this->context->listOptions([
                'q' => $query,
                'pageSize' => 10,
                'fields' => 'files(id,name)',
            ]))->getFiles();
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Lettura del Drive non riuscita. '.self::readableError($exception),
                0,
                $exception
            );
        }

        return array_values(array_filter(array_map(
            fn ($file): string => (string) ($file->id ?? ''),
            $files ?? []
        )));
    }

    protected function createFolder(string $parentId, string $name): string
    {
        $cartella = new DriveFile([
            'name' => $name,
            'mimeType' => self::FOLDER_MIME,
            'parents' => [$parentId],
        ]);

        try {
            $creata = $this->drive()->files->create(
                $cartella,
                $this->context->fileOptions(['fields' => 'id'])
            );
        } catch (Throwable $exception) {
            throw new RuntimeException(
                sprintf('Creazione della cartella «%s» non riuscita. ', $name)
                .self::readableError($exception),
                0,
                $exception
            );
        }

        $id = (string) ($creata->id ?? '');

        if ($id === '') {
            throw new RuntimeException('Drive non ha restituito l\'id della cartella creata.');
        }

        return $id;
    }

    // ------------------------------------------------------------------
    // Scorciatoie
    // ------------------------------------------------------------------

    /**
     * Mette una scorciatoia a un file dentro una cartella.
     *
     * È il modo scelto per non duplicare: la visura vive in «01 Anagrafica» e
     * la pratica che la richiede ne ha una scorciatoia. Si apre da entrambi i
     * posti e la versione è **una sola** — due copie divergono, una scade e
     * l'altra no, e non si sa quale sia stata inoltrata.
     *
     * Restituisce l'id della scorciatoia, o null se non si è potuta creare:
     * una scorciatoia mancante non deve far fallire l'operazione che l'ha
     * richiesta, perché il documento è già al suo posto.
     */
    public function linkFileInto(string $targetFileId, string $folderId, string $name): ?string
    {
        // Il nome della scorciatoia è quello di un documento del cliente.
        if ($targetFileId === '' || $folderId === '' || ! $this->allowsClientDocuments()) {
            return null;
        }

        try {
            $esistenti = $this->drive()->files->listFiles($this->context->listOptions([
                'q' => sprintf(
                    "'%s' in parents and mimeType = '%s' and trashed = false",
                    addslashes($folderId),
                    self::SHORTCUT_MIME
                ),
                'pageSize' => 100,
                'fields' => 'files(id,shortcutDetails(targetId))',
            ]))->getFiles();

            foreach ($esistenti ?? [] as $file) {
                if ((string) ($file->shortcutDetails->targetId ?? '') === $targetFileId) {
                    // Già collegato: rifarlo creerebbe scorciatoie doppie allo
                    // stesso file.
                    return (string) ($file->id ?? '');
                }
            }

            $scorciatoia = new DriveFile([
                'name' => $name,
                'mimeType' => self::SHORTCUT_MIME,
                'parents' => [$folderId],
                'shortcutDetails' => ['targetId' => $targetFileId],
            ]);

            $creata = $this->drive()->files->create(
                $scorciatoia,
                $this->context->fileOptions(['fields' => 'id'])
            );

            return (string) ($creata->id ?? '') ?: null;
        } catch (Throwable $exception) {
            Log::warning('[Drive] Scorciatoia non creata.', [
                'motivo' => self::readableError($exception),
            ]);

            return null;
        }
    }

    // ------------------------------------------------------------------
    // Interni
    // ------------------------------------------------------------------

    /**
     * Il client, con lo scope di SCRITTURA.
     *
     * `DRIVE_FILE` non basta: permette di toccare solo i file creati
     * dall'applicazione, quindi non vedrebbe le cartelle già presenti sul
     * Drive e non potrebbe adottarle — creerebbe un doppione di ognuna.
     */
    private function drive(): Drive
    {
        if ($this->drive !== null) {
            return $this->drive;
        }

        if (! class_exists(Drive::class)) {
            throw new RuntimeException('La libreria google/apiclient non è installata.');
        }

        $credentials = (string) config('services.google_drive.service_account_credentials');
        $path = str_starts_with($credentials, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:\\\\/', $credentials) === 1
            ? $credentials
            : base_path($credentials);

        if (! file_exists($path)) {
            throw new RuntimeException('File delle credenziali non trovato: '.$path);
        }

        $client = new GoogleClient;
        $client->setAuthConfig($path);
        $client->setScopes([Drive::DRIVE]);
        $client->setHttpClient(new GuzzleClient(
            TlsVerification::guzzleOptions('google_workspace')
        ));

        // Con un Drive condiviso non si impersona: `isReady()` lo pretende.
        $subject = $this->context->impersonatedUser();

        if ($subject !== null) {
            $client->setSubject($subject);
        }

        return $this->drive = new Drive($client);
    }

    public static function readableError(Throwable $exception): string
    {
        $messaggio = $exception->getMessage();

        if ($exception->getCode() === 404 || str_contains($messaggio, '404') || str_contains($messaggio, 'notFound')) {
            return 'Non trovato: il service account è stato aggiunto come membro del '
                .'Drive condiviso? Senza, ogni cartella risponde «non trovato».';
        }

        if ($exception->getCode() === 403 || str_contains($messaggio, '403') || str_contains($messaggio, 'forbidden')) {
            return 'Accesso negato: al service account serve il ruolo Gestore o Autore '
                .'di contenuti sul Drive condiviso, non Visualizzatore.';
        }

        return SecretSanitizer::sanitize($messaggio);
    }
}
