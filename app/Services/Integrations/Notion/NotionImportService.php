<?php

namespace App\Services\Integrations\Notion;

use App\Enums\AuditAction;
use App\Models\Client;
use App\Models\ClientNote;
use App\Models\NotionImportLog;
use App\Models\NotionSyncLink;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Notion in entrata: note di riunione e anagrafiche.
 *
 * Due flussi, una regola sola sopra entrambi: **FIANCA Growth resta la fonte
 * di verità.** L'import aggiunge, non riscrive.
 *
 * Note di riunione
 * ----------------
 * Le note scritte in Notion diventano note interne sul cliente. Una nota che
 * non si riesce ad attribuire a un'azienda **non si importa**: appenderla al
 * cliente sbagliato è peggio che non importarla, perché il verbale di una
 * riunione finirebbe nella scheda di un'altra azienda. Il motivo finisce nel
 * registro, perché scartare in silenzio significa che chi l'ha scritta crede
 * che sia arrivata.
 *
 * Anagrafiche (CRM)
 * -----------------
 * L'import **crea i clienti che non esistono e non modifica mai quelli
 * esistenti**. Dove i dati divergono, le differenze si *segnalano* nel
 * registro e si decide a mano: un import che sovrascrive una partita IVA
 * corretta con una sbagliata scritta di fretta in Notion fa un danno che
 * nessuno nota per mesi. Mai per sovrascrivere stati, importi o date.
 *
 * Un cliente nato così resta con `notion_sync_enabled` **spento**: avere
 * importato un'azienda da Notion non è il consenso a mandarle i dati verso
 * Notion. Sono due decisioni diverse e la seconda si prende dalla scheda.
 */
class NotionImportService
{
    /**
     * I campi dell'anagrafica che l'import sa leggere.
     *
     * Solo anagrafica: niente importi, niente stati, niente date di pratica.
     * Quelli nascono in FIANCA e un import non li tocca.
     */
    private const CRM_FIELDS = [
        'vat_number' => 'Partita IVA',
        'province' => 'Provincia',
        'city' => 'Città',
        'ateco_code' => 'ATECO',
        'company_size' => 'Dimensione',
        'contact_name' => 'Referente',
        'contact_email' => 'Email',
        'contact_phone' => 'Telefono',
    ];

    /**
     * Le dimensioni ammesse in anagrafica.
     *
     * Le stesse di `StoreClientRequest`: un valore diverso a database
     * romperebbe i filtri e le regole di intensità che si aspettano questi.
     */
    private const COMPANY_SIZES = ['micro', 'piccola', 'media', 'startup'];

    /** La mappatura dei campi anagrafici sulle chiavi di `notion.properties.crm`. */
    private const CRM_PROPERTY_KEYS = [
        'vat_number' => 'vat_number',
        'province' => 'province',
        'city' => 'city',
        'ateco_code' => 'ateco',
        'company_size' => 'size',
        'contact_name' => 'contact_name',
        'contact_email' => 'contact_email',
        'contact_phone' => 'contact_phone',
    ];

    public function __construct(
        private readonly NotionConnector $notion,
        private readonly AuditLogger $audit,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('notion.enabled', false) && $this->notion->isConfigured();
    }

    public function databaseFor(string $target): ?string
    {
        $id = config('notion.databases.'.$target);

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }

    // ------------------------------------------------------------------
    // Note di riunione
    // ------------------------------------------------------------------

    /**
     * Importa le note di riunione come note interne sul cliente.
     *
     * @return array<string, int> conteggi per esito
     */
    public function importMeetingNotes(): array
    {
        $esiti = $this->emptyTally();

        $database = $this->databaseFor(NotionImportLog::TARGET_MEETING_NOTES);

        if (! $this->isEnabled() || $database === null) {
            return $esiti;
        }

        $map = (array) config('notion.properties.meeting_notes');

        foreach ($this->rows($database, NotionImportLog::TARGET_MEETING_NOTES) as $row) {
            $pageId = (string) ($row['id'] ?? '');

            if ($pageId === '') {
                continue;
            }

            $properties = (array) ($row['properties'] ?? []);

            $titolo = $this->readProperty($properties, $map['title'] ?? 'Titolo');
            $titolo = $titolo !== '' ? $titolo : 'Nota senza titolo';

            $riferimentoCliente = $this->readProperty($properties, $map['client'] ?? 'Cliente');
            $client = $this->resolveClient($properties, $map['client'] ?? 'Cliente');

            if ($client === null) {
                /*
                 * Non si indovina.
                 *
                 * Una nota attribuita all'azienda sbagliata è un danno
                 * silenzioso: il verbale finisce in un'altra scheda e chi lo
                 * legge lo prende per buono.
                 */
                $this->logRow(
                    NotionImportLog::TARGET_MEETING_NOTES,
                    NotionImportLog::OUTCOME_SKIPPED,
                    $pageId,
                    $titolo,
                    $riferimentoCliente === ''
                        ? sprintf(
                            'Nessuna azienda indicata: compila la proprietà «%s» in Notion.',
                            $map['client'] ?? 'Cliente'
                        )
                        : sprintf(
                            'Nessun cliente di FIANCA corrisponde a «%s». Controlla la '
                            .'ragione sociale, oppure crea prima la scheda azienda.',
                            $riferimentoCliente
                        )
                );

                $esiti['skipped']++;

                continue;
            }

            try {
                $corpo = $this->notion->pagePlainText($pageId);
            } catch (RuntimeException $exception) {
                $this->logRow(
                    NotionImportLog::TARGET_MEETING_NOTES,
                    NotionImportLog::OUTCOME_SKIPPED,
                    $pageId,
                    $titolo,
                    'Contenuto non leggibile. '.$exception->getMessage(),
                    $client->id
                );

                $esiti['skipped']++;

                continue;
            }

            $data = $this->readProperty($properties, $map['date'] ?? 'Data');
            $autore = $this->readProperty($properties, $map['author'] ?? 'Autore');

            $hash = hash('sha256', $titolo."\0".$corpo."\0".$data."\0".$autore);

            $nota = ClientNote::query()->firstOrNew([
                'source' => ClientNote::SOURCE_NOTION,
                'external_id' => $pageId,
            ]);

            if ($nota->exists && $nota->content_hash === $hash) {
                $this->logRow(
                    NotionImportLog::TARGET_MEETING_NOTES,
                    NotionImportLog::OUTCOME_UNCHANGED,
                    $pageId,
                    $titolo,
                    null,
                    $client->id
                );

                $esiti['unchanged']++;

                continue;
            }

            $nuova = ! $nota->exists;

            $nota->fill([
                'client_id' => $client->id,
                'title' => Str::limit($titolo, 250, ''),
                'body' => $corpo,
                'external_url' => is_string($row['url'] ?? null) ? $row['url'] : null,
                'content_hash' => $hash,
                'author_name' => $autore !== '' ? Str::limit($autore, 250, '') : null,
                'occurred_on' => $this->parseDate($data),
            ])->save();

            $this->logRow(
                NotionImportLog::TARGET_MEETING_NOTES,
                $nuova ? NotionImportLog::OUTCOME_CREATED : NotionImportLog::OUTCOME_UPDATED,
                $pageId,
                $titolo,
                null,
                $client->id
            );

            $esiti[$nuova ? 'created' : 'updated']++;
        }

        return $esiti;
    }

    // ------------------------------------------------------------------
    // Anagrafiche (CRM)
    // ------------------------------------------------------------------

    /**
     * Importa le anagrafiche: crea quelle che non esistono, segnala le
     * differenze su quelle che esistono.
     *
     * @return array<string, int> conteggi per esito
     */
    public function importCrm(): array
    {
        $esiti = $this->emptyTally();
        $esiti['differences'] = 0;

        $database = $this->databaseFor(NotionImportLog::TARGET_CRM);

        if (! $this->isEnabled() || $database === null) {
            return $esiti;
        }

        $map = (array) config('notion.properties.crm');

        foreach ($this->rows($database, NotionImportLog::TARGET_CRM) as $row) {
            $pageId = (string) ($row['id'] ?? '');

            if ($pageId === '') {
                continue;
            }

            $properties = (array) ($row['properties'] ?? []);

            $ragioneSociale = $this->readProperty($properties, $map['title'] ?? 'Azienda');

            if ($ragioneSociale === '') {
                $this->logRow(
                    NotionImportLog::TARGET_CRM,
                    NotionImportLog::OUTCOME_SKIPPED,
                    $pageId,
                    null,
                    'Riga senza ragione sociale: non c\'è niente con cui creare una scheda.'
                );

                $esiti['skipped']++;

                continue;
            }

            $valori = $this->crmValues($properties, $map);

            $esistente = $this->findExistingClient($ragioneSociale, $valori['vat_number'] ?? null);

            if ($esistente !== null) {
                $differenze = $this->differences($esistente, $valori);

                if ($differenze === []) {
                    $this->logRow(
                        NotionImportLog::TARGET_CRM,
                        NotionImportLog::OUTCOME_UNCHANGED,
                        $pageId,
                        $ragioneSociale,
                        null,
                        $esistente->id
                    );

                    $esiti['unchanged']++;

                    continue;
                }

                /*
                 * Il cliente esiste e i dati divergono: si SEGNALA, non si
                 * applica.
                 *
                 * FIANCA Growth è la fonte di verità. Un import che
                 * sovrascrive una partita IVA corretta con una sbagliata
                 * scritta di fretta in Notion fa un danno che nessuno nota
                 * per mesi.
                 */
                $this->logRow(
                    NotionImportLog::TARGET_CRM,
                    NotionImportLog::OUTCOME_DIFFERENCES,
                    $pageId,
                    $ragioneSociale,
                    "Differenze NON applicate (in FIANCA → su Notion):\n".implode("\n", $differenze),
                    $esistente->id
                );

                $esiti['differences']++;

                continue;
            }

            /*
             * La dimensione non si inventa.
             *
             * `company_size` non è un'etichetta: decide l'intensità di aiuto e
             * l'ammissibilità al bando. Scrivere «micro» per difetto
             * significherebbe che una media impresa importata da Notion si
             * presenta con l'intensità sbagliata, e nessuno lo nota finché non
             * arriva il diniego.
             */
            $dimensione = $this->companySize($valori['company_size'] ?? null);

            if ($dimensione === null) {
                $this->logRow(
                    NotionImportLog::TARGET_CRM,
                    NotionImportLog::OUTCOME_SKIPPED,
                    $pageId,
                    $ragioneSociale,
                    sprintf(
                        'Dimensione mancante o non riconosciuta%s. La dimensione decide '
                        .'l\'intensità di aiuto, quindi non viene scelta per difetto: '
                        .'compila «%s» in Notion con uno fra %s.',
                        ($valori['company_size'] ?? null) !== null
                            ? sprintf(' («%s»)', $valori['company_size'])
                            : '',
                        $map['size'] ?? 'Dimensione',
                        implode(', ', self::COMPANY_SIZES)
                    )
                );

                $esiti['skipped']++;

                continue;
            }

            $valori['company_size'] = $dimensione;

            $client = $this->createFromCrm($ragioneSociale, $valori);

            $this->logRow(
                NotionImportLog::TARGET_CRM,
                NotionImportLog::OUTCOME_CREATED,
                $pageId,
                $ragioneSociale,
                'Scheda creata dall\'import. Nessun collaboratore è assegnato e la '
                .'sincronizzazione verso Notion è spenta: sono decisioni da prendere '
                .'sulla scheda.',
                $client->id
            );

            $esiti['created']++;
        }

        return $esiti;
    }

    // ------------------------------------------------------------------
    // Manutenzione del registro
    // ------------------------------------------------------------------

    /**
     * Elimina le righe di registro più vecchie della conservazione.
     *
     * Le righe che chiedono una decisione (non importate, differenze) si
     * conservano comunque: sono l'unico posto in cui quella segnalazione
     * esiste.
     */
    public function pruneLogs(): int
    {
        $giorni = max(1, (int) config('notion.import.log_retention_days', 60));

        return NotionImportLog::query()
            ->where('imported_at', '<', now()->subDays($giorni))
            ->whereNotIn('outcome', [
                NotionImportLog::OUTCOME_SKIPPED,
                NotionImportLog::OUTCOME_DIFFERENCES,
            ])
            ->delete();
    }

    // ------------------------------------------------------------------
    // Interni
    // ------------------------------------------------------------------

    /**
     * Le righe del database, con il tetto dichiarato nel registro.
     *
     * Il tetto esiste perché un database con tremila righe farebbe trenta
     * richieste di fila e consumerebbe il limite di frequenza di Notion. Le
     * righe oltre il tetto **si dichiarano**: un troncamento silenzioso si
     * legge come «importato tutto».
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $database, string $target): array
    {
        $tetto = max(1, (int) config('notion.import.max_pages', 200));

        try {
            // Si chiede una riga in più del tetto, così si sa se ce n'erano
            // altre invece di indovinarlo dal fatto che sono esattamente N.
            $rows = $this->notion->queryDatabase($database, [], $tetto + 1);
        } catch (Throwable $exception) {
            $this->logRow(
                $target,
                NotionImportLog::OUTCOME_SKIPPED,
                null,
                null,
                'Lettura del database non riuscita. '.$exception->getMessage()
            );

            Log::warning('Import Notion non riuscito.', [
                'target' => $target,
                'motivo' => $exception->getMessage(),
            ]);

            return [];
        }

        if (count($rows) > $tetto) {
            $this->logRow(
                $target,
                NotionImportLog::OUTCOME_SKIPPED,
                null,
                null,
                sprintf(
                    'Il database ha più di %d righe: le successive non sono state lette. '
                    .'Alza NOTION_IMPORT_MAX_PAGES o restringi il database con una vista.',
                    $tetto
                )
            );

            $rows = array_slice($rows, 0, $tetto);
        }

        return array_values($rows);
    }

    /**
     * A quale cliente appartiene questa pagina?
     *
     * Due strade, in ordine di affidabilità:
     *
     * 1. **relazione** verso il database dei clienti. Se quel cliente è già
     *    uscito da FIANCA, la pagina collegata è la *nostra*, e
     *    `notion_sync_links` la riconduce al record esatto. È l'unico modo
     *    senza ambiguità;
     * 2. **testo** (titolo, `select`, testo semplice): si confronta la
     *    ragione sociale normalizzata.
     *
     * @param  array<string, mixed>  $properties
     */
    private function resolveClient(array $properties, string $propertyName): ?Client
    {
        $property = $properties[$propertyName] ?? null;

        if (is_array($property) && ($property['type'] ?? null) === 'relation') {
            foreach ((array) ($property['relation'] ?? []) as $relazione) {
                $pageId = $relazione['id'] ?? null;

                if (! is_string($pageId) || $pageId === '') {
                    continue;
                }

                $link = NotionSyncLink::query()
                    ->forTarget(NotionSyncLink::TARGET_CLIENTS)
                    ->where('notion_page_id', $pageId)
                    ->first();

                $client = $link?->syncable;

                if ($client instanceof Client) {
                    return $client;
                }
            }
        }

        $testo = $this->readProperty($properties, $propertyName);

        return $testo === '' ? null : $this->findByName($testo);
    }

    /**
     * Il cliente con questa ragione sociale, se è uno solo.
     *
     * Se la normalizzazione ne trova due (succede: «Rossi Srl» e «Rossi
     * S.r.l.» possono essere due aziende diverse), **non si scegli**: la nota
     * va nel registro come non importata. Indovinare qui significa mettere un
     * verbale nella scheda sbagliata.
     */
    private function findByName(string $name): ?Client
    {
        $normalizzato = $this->normalize($name);

        if ($normalizzato === '') {
            return null;
        }

        $candidati = Client::query()
            ->get(['id', 'company_name'])
            ->filter(fn (Client $client): bool => $this->normalize($client->company_name) === $normalizzato);

        return $candidati->count() === 1 ? Client::query()->find($candidati->first()?->id) : null;
    }

    /**
     * Il cliente già presente, per partita IVA o ragione sociale.
     *
     * La partita IVA viene prima: la ragione sociale si scrive in dieci modi,
     * la partita IVA in uno.
     */
    private function findExistingClient(string $companyName, ?string $vatNumber): ?Client
    {
        if ($vatNumber !== null && $vatNumber !== '') {
            $soloCifre = preg_replace('/\D+/', '', $vatNumber) ?? '';

            if ($soloCifre !== '') {
                $perPartitaIva = Client::query()
                    ->get(['id', 'vat_number'])
                    ->first(fn (Client $client): bool => preg_replace('/\D+/', '', (string) $client->vat_number) === $soloCifre);

                if ($perPartitaIva !== null) {
                    return Client::query()->find($perPartitaIva->id);
                }
            }
        }

        return $this->findByName($companyName);
    }

    /**
     * Crea la scheda da una riga di CRM.
     *
     * `created_by` resta nullo: non c'è un utente dietro, il comando gira di
     * notte. E `notion_sync_enabled` resta **spento** — avere importato
     * un'azienda da Notion non è il consenso a mandarle i dati verso Notion.
     *
     * Nessun collaboratore viene assegnato: l'import non sa chi segue
     * l'azienda, e assegnare a caso darebbe accesso a chi non deve averlo.
     * Finché non si assegna, la scheda la vedono gli amministratori.
     *
     * @param  array<string, string|null>  $valori
     */
    private function createFromCrm(string $companyName, array $valori): Client
    {
        $client = Client::query()->create([
            'company_name' => $companyName,
            'notion_sync_enabled' => false,
            ...array_filter(
                $valori,
                fn (?string $valore): bool => $valore !== null && $valore !== ''
            ),
        ]);

        $this->audit->log(
            action: AuditAction::ClientImportedFromNotion,
            subject: $client,
            meta: [
                'origine' => 'import Notion (CRM)',
                'azienda' => $companyName,
                'nota' => 'Creato dall\'import: nessuna assegnazione, sincronizzazione '
                    .'verso Notion spenta, nessun consenso AI.',
            ],
            clientId: $client->id,
        );

        return $client;
    }

    /**
     * Le differenze fra la scheda in FIANCA e la riga su Notion.
     *
     * Solo sui campi che su Notion sono **compilati**: una colonna vuota in
     * Notion non è una differenza, è un dato che là non c'è.
     *
     * @param  array<string, string|null>  $valori
     * @return list<string>
     */
    private function differences(Client $client, array $valori): array
    {
        $differenze = [];

        foreach ($valori as $campo => $valoreNotion) {
            if ($valoreNotion === null || $valoreNotion === '') {
                continue;
            }

            $valoreLocale = (string) ($client->{$campo} ?? '');

            if ($this->normalize($valoreLocale) === $this->normalize($valoreNotion)) {
                continue;
            }

            $differenze[] = sprintf(
                '· %s: «%s» → «%s»',
                self::CRM_FIELDS[$campo] ?? $campo,
                $valoreLocale !== '' ? $valoreLocale : 'vuoto',
                $valoreNotion
            );
        }

        return $differenze;
    }

    /**
     * I valori anagrafici letti dalla riga.
     *
     * @param  array<string, mixed>  $properties
     * @param  array<string, mixed>  $map
     * @return array<string, string|null>
     */
    private function crmValues(array $properties, array $map): array
    {
        $valori = [];

        foreach (self::CRM_PROPERTY_KEYS as $campo => $chiave) {
            $nome = $map[$chiave] ?? null;

            if (! is_string($nome) || trim($nome) === '') {
                continue;
            }

            $valore = $this->readProperty($properties, $nome);
            $valori[$campo] = $valore !== '' ? $valore : null;
        }

        return $valori;
    }

    /**
     * Legge una proprietà Notion come testo semplice.
     *
     * Notion ha una decina di forme per lo stesso valore, e la forma la
     * decide chi ha creato la colonna: la provincia può essere testo, un
     * `select` o una formula. Leggere solo `rich_text` funzionerebbe sul
     * database di prova e tornerebbe vuoto su quello vero.
     *
     * @param  array<string, mixed>  $properties
     */
    private function readProperty(array $properties, ?string $name): string
    {
        if ($name === null || trim($name) === '') {
            return '';
        }

        $property = $properties[$name] ?? null;

        if (! is_array($property)) {
            return '';
        }

        return $this->plainValue($property);
    }

    /**
     * @param  array<string, mixed>  $property
     */
    private function plainValue(array $property): string
    {
        $type = $property['type'] ?? null;

        return match ($type) {
            'title', 'rich_text' => trim(collect((array) ($property[$type] ?? []))
                ->map(fn ($piece): string => is_array($piece) ? (string) ($piece['plain_text'] ?? '') : '')
                ->implode('')),

            'select', 'status' => trim((string) ($property[$type]['name'] ?? '')),

            'multi_select' => collect((array) ($property['multi_select'] ?? []))
                ->map(fn ($option): string => is_array($option) ? (string) ($option['name'] ?? '') : '')
                ->filter()
                ->implode(', '),

            // `isset()` copre già il null: una colonna numerica vuota arriva
            // come `null` e deve restare stringa vuota, non diventare «0».
            'number' => isset($property['number']) ? (string) $property['number'] : '',

            'date' => trim((string) ($property['date']['start'] ?? '')),

            'email', 'phone_number', 'url' => trim((string) ($property[$type] ?? '')),

            'checkbox' => ($property['checkbox'] ?? false) ? 'sì' : 'no',

            'people' => collect((array) ($property['people'] ?? []))
                ->map(fn ($person): string => is_array($person) ? (string) ($person['name'] ?? '') : '')
                ->filter()
                ->implode(', '),

            // Formule e rollup: il valore vero è annidato un livello sotto.
            'formula' => is_array($property['formula'] ?? null)
                ? $this->plainValue($property['formula'] + ['type' => $property['formula']['type'] ?? ''])
                : '',

            'rollup' => collect((array) ($property['rollup']['array'] ?? []))
                ->map(fn ($item): string => is_array($item) ? $this->plainValue($item) : '')
                ->filter()
                ->implode(', '),

            default => '',
        };
    }

    /**
     * La dimensione, se è una di quelle ammesse.
     *
     * Si accettano anche le etichette per esteso («Microimpresa», «Piccola
     * impresa»): su Notion la colonna la compila una persona, e pretendere il
     * valore tecnico farebbe scartare righe corrette.
     */
    private function companySize(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $normalizzato = $this->normalize($value);

        foreach (self::COMPANY_SIZES as $ammessa) {
            if ($normalizzato === $ammessa || str_starts_with($normalizzato, $ammessa)) {
                return $ammessa;
            }
        }

        return null;
    }

    private function parseDate(string $value): ?string
    {
        if (trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            // Una data illeggibile non è un motivo per perdere la nota.
            return null;
        }
    }

    /**
     * Normalizza per il confronto: minuscole, niente punteggiatura né forma
     * societaria, spazi collassati.
     *
     * «Rossi S.r.l.» e «ROSSI SRL» sono la stessa azienda scritta da due
     * persone diverse. Confrontare le stringhe grezze produrrebbe un cliente
     * duplicato a ogni import.
     */
    private function normalize(string $value): string
    {
        $value = Str::lower(Str::ascii(trim($value)));

        /*
         * I punti e gli apostrofi si TOLGONO, non si sostituiscono con uno
         * spazio.
         *
         * «S.r.l.» deve diventare «srl» per poter essere riconosciuta come
         * forma societaria: sostituendo i punti con spazi diventerebbe «s r
         * l», che non corrisponde a niente, e «Rossi S.r.l.» non verrebbe
         * riconosciuta come «Rossi SRL». Lo stesso per «D'Angelo».
         */
        $value = (string) preg_replace('/[.\']+/', '', $value);

        $value = (string) preg_replace('/[^a-z0-9 ]+/', ' ', $value);
        $value = (string) preg_replace(
            '/\b(srl|srls|spa|sas|snc|sapa|scarl|soc|societa|coop|ss)\b/',
            ' ',
            $value
        );

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /**
     * @return array<string, int>
     */
    private function emptyTally(): array
    {
        return ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];
    }

    private function logRow(
        string $target,
        string $outcome,
        ?string $pageId,
        ?string $subject,
        ?string $detail,
        ?int $clientId = null,
    ): void {
        NotionImportLog::query()->create([
            'target' => $target,
            'outcome' => $outcome,
            'notion_page_id' => $pageId,
            'subject' => $subject !== null ? Str::limit($subject, 290, '') : null,
            'detail' => $detail,
            'client_id' => $clientId,
            'imported_at' => now(),
        ]);
    }
}
