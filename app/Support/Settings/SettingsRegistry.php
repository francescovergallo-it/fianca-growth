<?php

namespace App\Support\Settings;

/**
 * Catalogo di tutte le impostazioni gestibili dall'Area Configurazioni.
 *
 * Nessuna chiave segreta viene scritta qui: il registro descrive soltanto
 * quali impostazioni esistono, come si validano e dove si applicano.
 */
class SettingsRegistry
{
    /**
     * Gruppi mostrati come sezioni della pagina, nell'ordine indicato.
     *
     * @return array<int, array<string, string>>
     */
    public static function groups(): array
    {
        return [
            [
                'key' => 'mail',
                'label' => 'Posta elettronica (SMTP)',
                'description' => 'Server di invio usato per inviti, notifiche e avvisi. '
                    .'Con mailer "log" le email non vengono spedite ma scritte nel file di log: '
                    .'utile in sviluppo, da non usare in produzione.',
            ],
            [
                'key' => 'ai_claude',
                'label' => 'Claude (Anthropic)',
                'description' => 'Chiave API e modello usati per l\'assistente e le analisi testuali. '
                    .'La chiave si genera dalla console Anthropic e resta cifrata a database.',
            ],
            [
                'key' => 'ai_gemini',
                'label' => 'Gemini (Google)',
                'description' => 'Chiave API e modello usati oggi per estrazione visure, '
                    .'suggerimenti sulle azioni e report.',
            ],
            [
                'key' => 'ai_general',
                'label' => 'Comportamento AI',
                'description' => 'Provider, regione di elaborazione e conservazione dei log delle '
                    .'interazioni. Riguardano il trattamento dei dati, non le credenziali.',
            ],
            [
                'key' => 'notion',
                'label' => 'Notion',
                'description' => 'Integrazione con lo spazio di lavoro Notion. FIANCA Growth resta la '
                    .'fonte di verita\': su Notion escono metadati operativi e link, mai documenti, '
                    .'importi di bilancio o dati personali. La sincronizzazione va attivata '
                    .'cliente per cliente dalla scheda azienda.',
            ],
            [
                'key' => 'access',
                'label' => 'Accessi degli utenti',
                'description' => 'Regole di ingresso alla piattaforma. I ruoli e l\'assegnazione dei '
                    .'clienti si gestiscono nella pagina Utenti.',
            ],
        ];
    }

    /**
     * @return array<int, SettingDefinition>
     */
    public static function definitions(): array
    {
        return [
            ...self::mail(),
            ...self::claude(),
            ...self::gemini(),
            ...self::aiGeneral(),
            ...self::access(),
        ];
    }

    /**
     * @return array<string, SettingDefinition>
     */
    public static function keyed(): array
    {
        $keyed = [];

        foreach (self::definitions() as $definition) {
            $keyed[$definition->key] = $definition;
        }

        return $keyed;
    }

    public static function find(string $key): ?SettingDefinition
    {
        return self::keyed()[$key] ?? null;
    }

    /**
     * @return array<int, SettingDefinition>
     */
    private static function mail(): array
    {
        return [
            new SettingDefinition(
                key: 'mail.mailer',
                group: 'mail',
                label: 'Modalità di invio',
                type: 'select',
                rules: ['nullable', 'in:smtp,log'],
                options: [
                    'smtp' => 'SMTP (invio reale)',
                    'log' => 'Solo log (nessun invio)',
                ],
                configPath: 'mail.default',
                help: 'In produzione deve essere SMTP.',
            ),
            new SettingDefinition(
                key: 'mail.host',
                group: 'mail',
                label: 'Host SMTP',
                rules: ['nullable', 'string', 'max:255'],
                configPath: 'mail.mailers.smtp.host',
                placeholder: 'smtps.aruba.it',
            ),
            new SettingDefinition(
                key: 'mail.port',
                group: 'mail',
                label: 'Porta',
                type: 'number',
                rules: ['nullable', 'integer', 'min:1', 'max:65535'],
                configPath: 'mail.mailers.smtp.port',
                help: '465 con SSL, 587 con TLS.',
                placeholder: '465',
            ),
            new SettingDefinition(
                key: 'mail.scheme',
                group: 'mail',
                label: 'Cifratura',
                type: 'select',
                rules: ['nullable', 'in:smtps,smtp'],
                options: [
                    'smtps' => 'SSL/TLS implicito (porta 465)',
                    'smtp' => 'STARTTLS (porta 587)',
                ],
                configPath: 'mail.mailers.smtp.scheme',
            ),
            new SettingDefinition(
                key: 'mail.username',
                group: 'mail',
                label: 'Utente',
                rules: ['nullable', 'string', 'max:255'],
                configPath: 'mail.mailers.smtp.username',
            ),
            new SettingDefinition(
                key: 'mail.password',
                group: 'mail',
                label: 'Password',
                type: 'password',
                rules: ['nullable', 'string', 'max:255'],
                configPath: 'mail.mailers.smtp.password',
                help: 'Salvata cifrata. Lascia vuoto per non modificarla.',
                secret: true,
            ),
            new SettingDefinition(
                key: 'mail.from_address',
                group: 'mail',
                label: 'Indirizzo mittente',
                type: 'email',
                rules: ['nullable', 'email', 'max:255'],
                configPath: 'mail.from.address',
                placeholder: 'noreply@fianca.it',
            ),
            new SettingDefinition(
                key: 'mail.from_name',
                group: 'mail',
                label: 'Nome mittente',
                rules: ['nullable', 'string', 'max:255'],
                configPath: 'mail.from.name',
            ),
        ];
    }

    /**
     * @return array<int, SettingDefinition>
     */
    private static function claude(): array
    {
        return [
            new SettingDefinition(
                key: 'ai.claude.api_key',
                group: 'ai_claude',
                label: 'Chiave API Anthropic',
                type: 'password',
                rules: ['nullable', 'string', 'max:255'],
                configPath: 'services.claude.api_key',
                help: 'Salvata cifrata. Lascia vuoto per non modificarla.',
                placeholder: 'sk-ant-...',
                secret: true,
            ),
            new SettingDefinition(
                key: 'ai.claude.model',
                group: 'ai_claude',
                label: 'Modello',
                type: 'select',
                rules: ['nullable', 'string', 'max:100'],
                options: [
                    'claude-opus-5' => 'Claude Opus 5 (consigliato)',
                    'claude-sonnet-5' => 'Claude Sonnet 5 (più economico)',
                    'claude-haiku-4-5' => 'Claude Haiku 4.5 (rapido)',
                ],
                configPath: 'services.claude.model',
                help: 'Opus 5 è il più capace; Sonnet 5 costa meno a parità di compiti semplici.',
            ),
        ];
    }

    /**
     * @return array<int, SettingDefinition>
     */
    private static function gemini(): array
    {
        return [
            new SettingDefinition(
                key: 'ai.gemini.api_key',
                group: 'ai_gemini',
                label: 'Chiave API Gemini',
                type: 'password',
                rules: ['nullable', 'string', 'max:255'],
                configPath: 'services.gemini.api_key',
                help: 'Salvata cifrata. Lascia vuoto per non modificarla.',
                secret: true,
            ),
            new SettingDefinition(
                key: 'ai.gemini.model',
                group: 'ai_gemini',
                label: 'Modello',
                rules: ['nullable', 'string', 'max:100'],
                configPath: 'services.gemini.model',
                placeholder: 'gemini-2.5-flash',
            ),
        ];
    }

    /**
     * @return array<int, SettingDefinition>
     */
    private static function aiGeneral(): array
    {
        return [
            new SettingDefinition(
                key: 'ai.provider',
                group: 'ai_general',
                label: 'Provider in uso',
                type: 'select',
                rules: ['nullable', 'in:gemini_api,vertex_ai'],
                options: [
                    'gemini_api' => 'Gemini API (attivo)',
                    'vertex_ai' => 'Vertex AI in regione UE (non ancora implementato)',
                ],
                configPath: 'fianca.ai.provider',
                help: 'Vertex AI è predisposto ma non ancora implementato: selezionarlo non cambia il comportamento.',
            ),
            new SettingDefinition(
                key: 'ai.region',
                group: 'ai_general',
                label: 'Regione di elaborazione',
                rules: ['nullable', 'string', 'max:50'],
                configPath: 'fianca.ai.region',
                placeholder: 'europe-west8',
            ),
            new SettingDefinition(
                key: 'ai.retention_months',
                group: 'ai_general',
                label: 'Conservazione log AI (mesi)',
                type: 'number',
                rules: ['nullable', 'integer', 'min:1', 'max:60'],
                configPath: 'fianca.ai.retention_months',
                help: 'Oltre questo periodo le interazioni AI registrate vengono eliminate.',
            ),
        ];
    }

    /**
     * @return array<int, SettingDefinition>
     */
    private static function access(): array
    {
        return [
            new SettingDefinition(
                key: 'access.registration_enabled',
                group: 'access',
                label: 'Registrazione pubblica',
                type: 'boolean',
                rules: ['nullable', 'boolean'],
                configPath: 'fianca.registration_enabled',
                help: 'Da tenere disattivata. Se attiva, chiunque conosca l\'indirizzo può creare un account '
                    .'(resterà comunque senza ruolo, quindi senza accesso ai dati).',
            ),
            new SettingDefinition(
                key: 'access.invitation_expires_hours',
                group: 'access',
                label: 'Durata degli inviti (ore)',
                type: 'number',
                rules: ['nullable', 'integer', 'min:1', 'max:720'],
                configPath: 'fianca.invitations.expires_hours',
                help: 'Dopo questo tempo il link di invito non funziona più e va rinviato.',
            ),
            new SettingDefinition(
                key: 'access.session_lifetime',
                group: 'access',
                label: 'Durata della sessione (minuti)',
                type: 'number',
                rules: ['nullable', 'integer', 'min:5', 'max:43200'],
                configPath: 'session.lifetime',
                help: 'Dopo questo periodo di inattività l\'utente deve accedere di nuovo.',
            ),
            new SettingDefinition(
                key: 'notion.enabled',
                group: 'notion',
                label: 'Integrazione attiva',
                type: 'boolean',
                rules: ['nullable', 'boolean'],
                configPath: 'notion.enabled',
                help: 'Interruttore generale. Anche quando e\' attiva, i dati escono solo per i '
                    .'clienti su cui la sincronizzazione e\' stata abilitata singolarmente.',
            ),
            new SettingDefinition(
                key: 'notion.token',
                group: 'notion',
                label: 'Token di integrazione',
                rules: ['nullable', 'string', 'max:255'],
                configPath: 'notion.token',
                help: 'Si genera da notion.so/my-integrations creando un\'integrazione interna. '
                    .'Resta cifrato a database e non viene mai mostrato per intero. '
                    .'Ricorda di CONDIVIDERE ogni database con l\'integrazione: senza, non lo vede.',
                placeholder: 'ntn_...',
                secret: true,
            ),
            new SettingDefinition(
                key: 'notion.db_applications',
                group: 'notion',
                label: 'Database delle pratiche',
                rules: ['nullable', 'string', 'max:64'],
                configPath: 'notion.databases.applications',
                help: 'ID del database Notion. Si trova nell\'URL della pagina: la stringa di 32 '
                    .'caratteri. Lasciare vuoto per non sincronizzare le pratiche.',
            ),
            new SettingDefinition(
                key: 'notion.db_deadlines',
                group: 'notion',
                label: 'Database delle scadenze',
                rules: ['nullable', 'string', 'max:64'],
                configPath: 'notion.databases.deadlines',
                help: 'Scadenze e avvisi aperti. Lasciare vuoto per non sincronizzarli.',
            ),
            new SettingDefinition(
                key: 'notion.db_actions',
                group: 'notion',
                label: 'Database delle azioni',
                rules: ['nullable', 'string', 'max:64'],
                configPath: 'notion.databases.actions',
                help: 'Azioni del piano di miglioramento (Metodo 4A), con stato e scadenza.',
            ),
            new SettingDefinition(
                key: 'notion.db_clients',
                group: 'notion',
                label: 'Database dei clienti',
                rules: ['nullable', 'string', 'max:64'],
                configPath: 'notion.databases.clients',
                help: 'Solo anagrafica essenziale: nome, provincia, ATECO, dimensione, numero di '
                    .'pratiche aperte. Niente partita IVA, indirizzi o contatti.',
            ),
            new SettingDefinition(
                key: 'notion.db_meeting_notes',
                group: 'notion',
                label: 'Database delle note riunione (in entrata)',
                rules: ['nullable', 'string', 'max:64'],
                configPath: 'notion.databases.meeting_notes',
                help: 'Le note scritte in Notion vengono importate come note interne sul cliente. '
                    .'Mai per sovrascrivere stati, importi o date.',
            ),
            new SettingDefinition(
                key: 'notion.db_crm',
                group: 'notion',
                label: 'Database CRM (in entrata)',
                rules: ['nullable', 'string', 'max:64'],
                configPath: 'notion.databases.crm',
                help: 'Aziende che nascono in Notion. L\'import CREA i clienti che non esistono e '
                    .'non modifica mai quelli esistenti: su un cliente gia\' in FIANCA le '
                    .'differenze vengono segnalate, non applicate.',
            ),
            new SettingDefinition(
                key: 'access.tenancy_enforced',
                group: 'access',
                label: 'Separazione per studio (multi-tenant)',
                type: 'boolean',
                rules: ['nullable', 'boolean'],
                configPath: 'fianca.tenancy_enforced',
                help: 'Da attivare solo quando la piattaforma serve più studi: filtra tutti i dati per '
                    .'studio di appartenenza. Con un solo studio va lasciata disattivata.',
            ),
        ];
    }
}
