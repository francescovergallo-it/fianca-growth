<?php

use App\Http\Controllers\AlertController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AtecoController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\BankStatementController;
use App\Http\Controllers\ClientArea\ApplicationController as ClientAreaApplicationController;
use App\Http\Controllers\ClientArea\AssistantController as ClientAreaAssistantController;
use App\Http\Controllers\ClientArea\CompanyController as ClientAreaCompanyController;
use App\Http\Controllers\ClientArea\DashboardController as ClientAreaDashboardController;
use App\Http\Controllers\ClientArea\DocumentController as ClientAreaDocumentController;
use App\Http\Controllers\ClientArea\ExpenseController as ClientAreaExpenseController;
use App\Http\Controllers\ClientArea\GuideController as ClientAreaGuideController;
use App\Http\Controllers\ClientArea\NotificationController as ClientAreaNotificationController;
use App\Http\Controllers\ClientArea\OpportunityController as ClientAreaOpportunityController;
use App\Http\Controllers\ClientArea\PrivacyController as ClientAreaPrivacyController;
use App\Http\Controllers\ClientArea\ProfileController as ClientAreaProfileController;
use App\Http\Controllers\ClientArea\ReportingController as ClientAreaReportingController;
use App\Http\Controllers\ClientArea\RequestController as ClientAreaRequestController;
use App\Http\Controllers\ClientArea\SignatureController as ClientAreaSignatureController;
use App\Http\Controllers\ClientArea\ThreadController as ClientAreaThreadController;
use App\Http\Controllers\ClientAreaTextController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientDocumentController;
use App\Http\Controllers\ClientPreviewController;
use App\Http\Controllers\ClientSignatureController;
use App\Http\Controllers\ClientStructureController;
use App\Http\Controllers\ClientVisuraController;
use App\Http\Controllers\CollectionController;
use App\Http\Controllers\CompanyProfileController;
use App\Http\Controllers\ComplianceController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DigitalChannelController;
use App\Http\Controllers\DocumentIntakeController;
use App\Http\Controllers\DocumentRequestController;
use App\Http\Controllers\DocumentTypeController;
use App\Http\Controllers\DocumentValidityController;
use App\Http\Controllers\DossierImportController;
use App\Http\Controllers\DossierVariationController;
use App\Http\Controllers\DriveRemovalController;
use App\Http\Controllers\ExpenseChapterController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ExpenseOpinionController;
use App\Http\Controllers\ExpenseTaxonomyController;
use App\Http\Controllers\GoogleWorkspaceController;
use App\Http\Controllers\GrantApplicationController;
use App\Http\Controllers\GrantApplicationDocumentController;
use App\Http\Controllers\GrantCommunicationController;
use App\Http\Controllers\GrantDashboardController;
use App\Http\Controllers\GrantDraftController;
use App\Http\Controllers\GrantFaqController;
use App\Http\Controllers\GrantFitController;
use App\Http\Controllers\GrantPhaseConversionController;
use App\Http\Controllers\GrantProgramController;
use App\Http\Controllers\GrantReadingController;
use App\Http\Controllers\GrantReportController;
use App\Http\Controllers\GrantSourceController;
use App\Http\Controllers\GrantSpaceController;
use App\Http\Controllers\IntegrationsController;
use App\Http\Controllers\InterventionController;
use App\Http\Controllers\InvestmentPlanController;
use App\Http\Controllers\LeasePlanController;
use App\Http\Controllers\MandateController;
use App\Http\Controllers\MessageThreadController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\OpportunityController;
use App\Http\Controllers\PracticeRegistrationController;
use App\Http\Controllers\ProcessController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectLinkController;
use App\Http\Controllers\RadarController;
use App\Http\Controllers\ReportingDossierController;
use App\Http\Controllers\SalesPerformanceController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StudioLogoController;
use App\Http\Controllers\SupplierReleaseController;
use App\Http\Controllers\SupplierReleaseUploadController;
use App\Http\Controllers\SurveyController;
use App\Http\Controllers\TechCensusController;
use App\Http\Controllers\TelegramChannelController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\TimeEntryController;
use App\Http\Controllers\ToleranceRuleController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserInvitationController;
use App\Http\Controllers\WorkItemController;
use App\Http\Controllers\WorkItemTemplateController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Convenzioni di autorizzazione
|--------------------------------------------------------------------------
|
| role:staff   -> lettura delle pagine interne
| role:write   -> creazione e modifica
| role:admin   -> utenti, ruoli, configurazioni
| role:client  -> solo Area Cliente
|
| Si dichiara il GRUPPO, non l'elenco dei ruoli: quali ruoli stanno in quale
| gruppo lo decide App\Enums\UserRole, che è l'unico posto da cambiare quando
| se ne aggiunge uno. Un elenco scritto a mano qui dentro si dimentica, e la
| riga dimenticata non dà errore: cambia soltanto chi entra.
|
| Tutte le rotte con parametro {project}, {client} o {grantApplication}
| stanno dentro il gruppo `resource.access`, che verifica la visibilità della
| risorsa con le policy.
| Il ruolo `client` non entra in nessuna pagina interna: usa /area-cliente.
|
| Non aggiungere rotte con quei parametri fuori da quel gruppo: il test
| Tests\Feature\Security\RouteCoverageTest fallisce se succede.
|
*/

/*
|--------------------------------------------------------------------------
| Webhook di Telegram
|--------------------------------------------------------------------------
|
| L'unica rotta senza sessione, quindi l'unica dove l'autenticazione va
| costruita a mano: al posto del cookie c'e' il segreto del webhook, che
| Telegram rimanda nell'header a ogni chiamata e che il controller verifica
| a tempo costante. Senza quel controllo l'endpoint sarebbe pubblico, e
| l'autorizzazione del canale si basa su un chat_id che si potrebbe
| falsificare.
|
| Fuori dal CSRF (vedi bootstrap/app.php): non c'e' una sessione da
| proteggere, e il segreto e' un controllo piu' forte.
*/
Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->name('telegram.webhook');

/*
|--------------------------------------------------------------------------
| Liberatoria del fornitore: la pagina pubblica
|--------------------------------------------------------------------------
|
| Senza accesso, perche' il fornitore non ha un utente. La protegge il
| token: 64 caratteri casuali, monouso, con scadenza. La pagina mostra solo
| a chi e' rivolta (impresa e acquisto), niente importi e niente pratica.
| Il limite di richieste rende inutile provare token a caso.
*/
Route::middleware('throttle:20,1')->group(function () {
    Route::get('/liberatoria/{token}', [SupplierReleaseUploadController::class, 'show'])
        ->name('supplier-release.upload');
    Route::post('/liberatoria/{token}', [SupplierReleaseUploadController::class, 'store'])
        ->name('supplier-release.upload.store');
});

Route::get('/', function () {
    if (auth()->check()) {
        // Lo staff alla Panoramica, il cliente alla sua area: /dashboard e'
        // dello staff, e un cliente ci troverebbe un 403.
        return redirect(auth()->user()->homeUrl());
    }

    return redirect()->route('login');
});

Route::middleware('auth')->group(function () {
    // Utente autenticato ma senza ruolo: vedi EnsureUserIsActivated.
    Route::get('/account-in-attesa', fn () => Inertia::render('Auth/PendingActivation'))
        ->name('pending-activation');

    /*
    |----------------------------------------------------------------------
    | Secondo fattore (TOTP)
    |----------------------------------------------------------------------
    | Obbligatorio per admin ed editor, facoltativo per viewer e clienti.
    | Il codice si chiede a ogni nuovo accesso: la conferma vive nella
    | sessione, non in un cookie «ricordami» che lo ridurrebbe a una
    | formalita'.
    |
    | Queste rotte sono quelle che EnsureTwoFactor lascia sempre passare
    | (EnsureTwoFactor::ALWAYS_ALLOWED): senza, il reindirizzamento
    | girerebbe su se stesso e non ci sarebbe modo di uscire.
    */
    Route::get('/due-fattori/configura', [TwoFactorController::class, 'enroll'])
        ->name('two-factor.enroll');
    Route::post('/due-fattori/configura', [TwoFactorController::class, 'store'])
        ->name('two-factor.store');
    Route::post('/due-fattori/conferma', [TwoFactorController::class, 'confirm'])
        ->name('two-factor.confirm');
    Route::get('/due-fattori/codice', [TwoFactorController::class, 'challenge'])
        ->name('two-factor.challenge');
    Route::post('/due-fattori/codice', [TwoFactorController::class, 'verify'])
        ->name('two-factor.verify');
    Route::post('/due-fattori/codici-recupero', [TwoFactorController::class, 'regenerateRecoveryCodes'])
        ->name('two-factor.recovery-codes');
    Route::delete('/due-fattori', [TwoFactorController::class, 'destroy'])
        ->name('two-factor.destroy');

    // Accessibili a qualunque ruolo, anche al cliente.
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    /*
    |----------------------------------------------------------------------
    | Area Cliente
    |----------------------------------------------------------------------
    | Rotte separate, controller dedicati in App\Http\Controllers\ClientArea,
    | layout proprio, mobile-first.
    |
    | NESSUN id di cliente negli URL, di proposito: ogni query filtra su
    | `auth()->user()->client_id`, e cio' che appartiene a un'altra azienda
    | semplicemente non esiste. Non c'e' niente da manipolare.
    |
    | Ogni risposta passa da una API Resource con ALLOWLIST dei campi: una
    | colonna aggiunta domani non esce finche' qualcuno non la nomina.
    */
    Route::middleware(['client.preview', 'role:client', 'company.active', 'privacy.ack'])
        ->prefix('area-cliente')
        ->name('client-area.')
        ->group(function () {
            Route::get('/', [ClientAreaDashboardController::class, 'index'])->name('index');

            // Per chi segue più aziende: se ne vede una alla volta.
            Route::post('/azienda', [ClientAreaCompanyController::class, 'switch'])
                ->name('company.switch');

            /*
            | «La mia azienda»: i dati aziendali, letti dalla visura o scritti a
            | mano. Sono una proposta: li conferma lo studio.
            */
            Route::get('/la-mia-azienda', [ClientAreaProfileController::class, 'show'])
                ->name('profile.show');
            Route::post('/la-mia-azienda', [ClientAreaProfileController::class, 'update'])
                ->name('profile.update');
            Route::post('/la-mia-azienda/visura', [ClientAreaProfileController::class, 'readVisura'])
                ->name('profile.visura');

            Route::get('/pratiche/{application}', [ClientAreaApplicationController::class, 'show'])
                ->whereNumber('application')
                ->name('applications.show');

            Route::post('/pratiche/{application}/fatture', [ClientAreaExpenseController::class, 'store'])
                ->whereNumber('application')
                ->name('applications.expenses.store');
            Route::post('/pratiche/{application}/fatture/{expense}/parere', [ClientAreaExpenseController::class, 'askOpinion'])
                ->whereNumber(['application', 'expense'])
                ->name('applications.expenses.opinion');

            /*
            | Classificazione da parte dell'impresa (§5.3), dietro interruttore.
            | La risposta e la ricerca sono proposte: il personale conferma.
            */
            Route::post('/pratiche/{application}/righe/{line}/voce', [ClientAreaExpenseController::class, 'answerLine'])
                ->whereNumber(['application', 'line'])
                ->name('applications.lines.answer');
            Route::get('/classificazione/cerca', [ClientAreaExpenseController::class, 'searchTaxonomy'])
                ->name('classification.search');

            /*
            | Rendicontazione: le due segnalazioni dell'impresa.
            |
            | «Ho ricevuto una PEC» e «Posso cambiare questo acquisto?»
            | diventano avvisi per lo studio. La risposta la dà lo studio: il
            | simulatore gira, ma il suo esito va nell'avviso, non al cliente.
            */
            Route::post('/pratiche/{application}/pec', [ClientAreaReportingController::class, 'reportPec'])
                ->whereNumber('application')
                ->name('applications.pec.store');
            Route::post('/pratiche/{application}/acquisti/{procurement}/variazione', [ClientAreaReportingController::class, 'askVariation'])
                ->whereNumber(['application', 'procurement'])
                ->name('applications.variation.ask');

            Route::get('/documenti', [ClientAreaDocumentController::class, 'index'])->name('documents.index');
            Route::post('/documenti', [ClientAreaDocumentController::class, 'store'])->name('documents.store');
            Route::get('/documenti/{document}/scarica', [ClientAreaDocumentController::class, 'download'])
                ->whereNumber('document')
                ->name('documents.download');

            // Timbro e firma: si caricano e si revocano, non si rivedono.
            Route::post('/timbro-firma', [ClientAreaSignatureController::class, 'store'])
                ->name('signatures.store');
            Route::post('/timbro-firma/{asset}/revoca', [ClientAreaSignatureController::class, 'revoke'])
                ->whereNumber('asset')
                ->name('signatures.revoke');

            Route::post('/opportunita/{opportunity}/decisione', [ClientAreaOpportunityController::class, 'decide'])
                ->whereNumber('opportunity')
                ->name('opportunities.decide');

            /*
            | Centro notifiche.
            |
            | Non c'e' una rotta per cancellare: una notifica eliminata porta via
            | la traccia di quando il cliente e' stato avvisato, e «non me l'avete
            | mai detto» e' la discussione che questa pagina deve poter chiudere.
            */
            Route::get('/notifiche', [ClientAreaNotificationController::class, 'index'])
                ->name('notifications.index');
            Route::get('/notifiche/{notification}/apri', [ClientAreaNotificationController::class, 'open'])
                ->whereNumber('notification')
                ->name('notifications.open');
            Route::post('/notifiche/segna-lette', [ClientAreaNotificationController::class, 'markAllRead'])
                ->name('notifications.read-all');
            Route::post('/notifiche/riepilogo-email', [ClientAreaNotificationController::class, 'updateDigestPreference'])
                ->name('notifications.digest');
            Route::post('/notifiche/avvisi-bandi', [ClientAreaNotificationController::class, 'updateGrantPreference'])
                ->name('notifications.grants');

            /*
        | Richiesta di approfondimento.
        |
        | Diventa un avviso per lo studio, non una email: un avviso si
        | assegna, si prende in carico e si chiude. Una richiesta arrivata per
        | email la legge chi c'e', e se quel giorno non c'e' nessuno non la
        | legge nessuno.
        */
            Route::post('/richieste', [ClientAreaRequestController::class, 'store'])
                ->name('requests.store');

            // Guida «Come funziona»: testi scritti dall'admin, non nel codice.
            Route::get('/come-funziona', [ClientAreaGuideController::class, 'index'])
                ->name('guide.index');

            /*
            | Conversazioni con lo studio.
            |
            | Sono dell'AZIENDA, non della singola persona: due utenti della
            | stessa azienda vedono la stessa conversazione. E' il contrario
            | delle conversazioni con l'assistente, che sono di chi le ha
            | fatte - e la differenza e' che qui dall'altra parte c'e' lo
            | studio, e una risposta data all'azienda e' data all'azienda.
            */
            Route::get('/conversazioni', [ClientAreaThreadController::class, 'index'])
                ->name('threads.index');
            Route::post('/conversazioni', [ClientAreaThreadController::class, 'store'])
                ->name('threads.store');
            Route::get('/conversazioni/{thread}', [ClientAreaThreadController::class, 'show'])
                ->whereNumber('thread')
                ->name('threads.show');
            Route::post('/conversazioni/{thread}/risposta', [ClientAreaThreadController::class, 'reply'])
                ->whereNumber('thread')
                ->name('threads.reply');

            /*
            | Assistente dell'azienda.
            |
            | La rotta esiste sempre, anche a interruttore spento: la pagina si
            | apre e dice perche' non e' utilizzabile. Dichiararla solo quando
            | l'interruttore e' acceso darebbe un 404 - che un cliente legge
            | come un guasto, e che porta una telefonata.
            |
            | Il catalogo degli strumenti qui e' un altro (ClientToolRegistry):
            | quattro letture sulla sua azienda, e nessun parametro per
            | indicarne un'altra. Il gateway AI accetta un utente `client`
            | soltanto da questa via, e solo con l'interruttore acceso.
            */
            Route::get('/assistente', [ClientAreaAssistantController::class, 'index'])
                ->name('assistant.index');
            Route::post('/assistente', [ClientAreaAssistantController::class, 'ask'])
                ->name('assistant.ask');

            /*
            | Privacy.
            |
            | `privacy.show` e `privacy.acknowledge` sono le due rotte che il
            | middleware privacy.ack lascia SEMPRE passare: altrimenti il
            | reindirizzamento girerebbe su se stesso. L'elenco sta nella
            | costante EnsurePrivacyAcknowledged::ALWAYS_ALLOWED.
            */
            Route::get('/privacy', [ClientAreaPrivacyController::class, 'show'])
                ->name('privacy.show');
            Route::post('/privacy/presa-atto', [ClientAreaPrivacyController::class, 'acknowledge'])
                ->name('privacy.acknowledge');
            Route::post('/privacy/consenso-ai', [ClientAreaPrivacyController::class, 'updateAiConsent'])
                ->name('privacy.ai-consent');
        });

    /*
    |----------------------------------------------------------------------
    | Gestione utenti (solo admin)
    |----------------------------------------------------------------------
    */
    /*
    | Il lavoro proprio e quello di tutti.
    |
    | Fuori dal gruppo `resource.access` perche' non hanno una risorsa
    | nell'URL: elencano le attivita' di CHI GUARDA, e il filtro e' l'utente
    | autenticato - non un id che si possa cambiare.
    */
    Route::middleware('role:write')->group(function () {
        Route::get('/mio-lavoro', [WorkItemController::class, 'mine'])
            ->name('work.mine');
    });

    Route::middleware('role:staff')->group(function () {
        Route::get('/supervisione', [WorkItemController::class, 'supervision'])
            ->name('work.supervision');

        /*
        | Contabilita' e performance: chi vede l'intero portafoglio.
        |
        | Il permesso vero lo applica il controller (e il servizio): qui basta
        | che non entri un utente cliente. Chi lavora una pratica non conferma
        | i propri incassi - sbloccherebbe il proprio lavoro.
        */
        Route::get('/contabilita', [CollectionController::class, 'index'])
            ->name('work.accounting');
    });

    /*
    | Estratti conto, riconciliazione e performance commerciali.
    |
    | Tutto riservato a chi vede l'intero portafoglio: qui si decide che un
    | cliente ha pagato, e si guarda il fatturato delle persone. Il permesso
    | vero lo applica il controller, come per gli incassi.
    |
    | L'ESTRATTO CONTO NON E' UN DOCUMENTO DI UN CLIENTE: e' nostro, sta in
    | archivio privato e non passa dalle policy dei documenti cliente.
    */
    Route::middleware('role:staff')->group(function () {
        Route::get('/estratti-conto', [BankStatementController::class, 'index'])
            ->name('statements.index');
        Route::post('/estratti-conto', [BankStatementController::class, 'store'])
            ->name('statements.store');
        Route::get('/estratti-conto/{bankStatement}', [BankStatementController::class, 'show'])
            ->whereNumber('bankStatement')
            ->name('statements.show');
        Route::get('/estratti-conto/{bankStatement}/scarica', [BankStatementController::class, 'download'])
            ->whereNumber('bankStatement')
            ->name('statements.download');
        Route::post('/estratti-conto/{bankStatement}/ricontrolla', [BankStatementController::class, 'rematch'])
            ->whereNumber('bankStatement')
            ->name('statements.rematch');
        Route::post('/estratti-conto/righe/{bankStatementLine}/conferma', [BankStatementController::class, 'confirm'])
            ->whereNumber('bankStatementLine')
            ->name('statements.lines.confirm');
        Route::post('/estratti-conto/righe/{bankStatementLine}/da-parte', [BankStatementController::class, 'ignore'])
            ->whereNumber('bankStatementLine')
            ->name('statements.lines.ignore');

        Route::get('/performance', [SalesPerformanceController::class, 'index'])
            ->name('sales.performance');
        Route::post('/performance/obiettivi', [SalesPerformanceController::class, 'storeTarget'])
            ->name('sales.targets.store');
        Route::post('/contabilita/voci/{billableItem}/attribuzione', [SalesPerformanceController::class, 'attribute'])
            ->whereNumber('billableItem')
            ->name('sales.items.attribute');
    });

    /*
    | Conversazioni con i clienti.
    |
    | Leggono tutti gli operatori che vedono quel cliente (il filtro e'
    | `visibleTo` nello scope del modello); risponde chi puo' scrivere.
    | Un visualizzatore legge e non risponde: assegnargli un filo
    | produrrebbe una conversazione che il destinatario non puo' portare
    | avanti.
    |
    | Tutto quello che sta in un filo il CLIENTE LO VEDE: non esistono
    | messaggi interni qui dentro, e la nota fra colleghi ha il suo posto
    | nelle note dell'azienda.
    */
    // «Visualizza come cliente»: solo lettura, e resta nel registro.
    Route::middleware(['role:staff', 'resource.access'])->group(function () {
        Route::post('/clients/{client}/visualizza-come-cliente', [ClientPreviewController::class, 'start'])
            ->name('clients.preview.start');
        Route::post('/visualizza-come-cliente/esci', [ClientPreviewController::class, 'stop'])
            ->name('clients.preview.stop');
    });

    Route::middleware('role:staff')->group(function () {
        Route::get('/conversazioni', [MessageThreadController::class, 'index'])
            ->name('threads.index');
        Route::get('/conversazioni/{messageThread}', [MessageThreadController::class, 'show'])
            ->whereNumber('messageThread')
            ->name('threads.show');
    });

    Route::middleware('role:write')->group(function () {
        Route::post('/conversazioni', [MessageThreadController::class, 'store'])
            ->name('threads.store');
        Route::post('/conversazioni/{messageThread}/risposta', [MessageThreadController::class, 'reply'])
            ->whereNumber('messageThread')
            ->name('threads.reply');
        Route::post('/conversazioni/{messageThread}/parere/bozza', [ExpenseOpinionController::class, 'draft'])
            ->whereNumber('messageThread')
            ->middleware('throttle:20,1')
            ->name('threads.opinion.draft');
        Route::post('/conversazioni/{messageThread}/parere/nota', [ExpenseOpinionController::class, 'proposeNote'])
            ->whereNumber('messageThread')
            ->name('threads.opinion.note');
        Route::post('/conversazioni/{messageThread}/incarico', [MessageThreadController::class, 'assign'])
            ->whereNumber('messageThread')
            ->name('threads.assign');
        Route::post('/conversazioni/{messageThread}/chiudi', [MessageThreadController::class, 'close'])
            ->whereNumber('messageThread')
            ->name('threads.close');
        Route::post('/conversazioni/{messageThread}/riapri', [MessageThreadController::class, 'reopen'])
            ->whereNumber('messageThread')
            ->name('threads.reopen');
    });

    /*
    | Modelli di attivita': come lavora lo studio.
    |
    | NON stanno con il catalogo dei bandi, che e' admin: il catalogo e' dato
    | normativo, questi descrivono il processo interno e li scrive chi
    | distribuisce il lavoro. Il permesso vero (seesFullPortfolio) lo applica
    | il controller, come per la supervisione.
    |
    | Due rotte per creare: una annidata sul bando, una senza, per i modelli
    | generici dello studio. Lo stesso metodo riceve il bando o null.
    */
    /*
    |--------------------------------------------------------------------------
    | Censimento delle spese: tassonomia comune e ammissibilita' per bando
    |--------------------------------------------------------------------------
    |
    | Lo consulta tutto il personale, lo SCRIVE l'amministrazione: una
    | sottocategoria classificata male o un'ammissibilita' sbagliata non si
    | vede subito, si vede in rendicontazione su tutte le pratiche collegate
    | insieme. Il permesso lo applica il controller con le Gate del catalogo
    | bandi, per la stessa ragione e con la stessa regola.
    */
    Route::middleware('role:staff')->group(function () {
        Route::get('/censimento-spese', [ExpenseTaxonomyController::class, 'index'])
            ->name('taxonomy.index');
        Route::get('/censimento-spese/cerca', [ExpenseTaxonomyController::class, 'search'])
            ->name('taxonomy.search');
        Route::get('/censimento-spese/foglio', [ExpenseTaxonomyController::class, 'exportSheet'])
            ->name('taxonomy.sheet.export');
        Route::post('/censimento-spese/foglio', [ExpenseTaxonomyController::class, 'importSheet'])
            ->name('taxonomy.sheet.import');
        Route::post('/censimento-spese/categorie', [ExpenseTaxonomyController::class, 'storeCategory'])
            ->name('taxonomy.categories.store');
        Route::post(
            '/censimento-spese/categorie/{category}/sottocategorie',
            [ExpenseTaxonomyController::class, 'storeSubcategory']
        )->name('taxonomy.subcategories.store');
        Route::delete(
            '/censimento-spese/sottocategorie/{subcategory}',
            [ExpenseTaxonomyController::class, 'destroySubcategory']
        )->name('taxonomy.subcategories.destroy');
        Route::post('/censimento-spese/unisci', [ExpenseTaxonomyController::class, 'merge'])
            ->name('taxonomy.merge');
        Route::post('/censimento-spese/ammissibilita', [ExpenseTaxonomyController::class, 'setEligibility'])
            ->name('taxonomy.eligibility.store');
        Route::post('/censimento-spese/valida', [ExpenseTaxonomyController::class, 'validateRow'])
            ->name('taxonomy.validate');

        // Le tolleranze sugli scostamenti: nessun valore di partenza.
        Route::get('/censimento-spese/tolleranze', [ToleranceRuleController::class, 'index'])
            ->name('taxonomy.tolerances.index');
        Route::get('/censimento-spese/statistiche-abbinamento', [ExpenseTaxonomyController::class, 'matchingStatistics'])
            ->name('taxonomy.matching-stats');
        Route::post('/censimento-spese/tolleranze', [ToleranceRuleController::class, 'store'])
            ->name('taxonomy.tolerances.store');
        Route::post('/censimento-spese/tolleranze/{toleranceRule}/attiva', [ToleranceRuleController::class, 'toggle'])
            ->name('taxonomy.tolerances.toggle');
        Route::post('/censimento-spese/tolleranze/{toleranceRule}/valida', [ToleranceRuleController::class, 'validateRule'])
            ->name('taxonomy.tolerances.validate');
    });

    Route::middleware('role:staff')->group(function () {
        Route::get('/modelli-attivita', [WorkItemTemplateController::class, 'index'])
            ->name('work-item-templates.index');
        Route::post('/modelli-attivita', [WorkItemTemplateController::class, 'store'])
            ->name('work-item-templates.store');
        Route::post('/bandi/{grantProgram}/modelli-attivita', [WorkItemTemplateController::class, 'store'])
            ->name('grant-programs.work-item-templates.store');
        Route::patch('/modelli-attivita/{workItemTemplate}', [WorkItemTemplateController::class, 'update'])
            ->name('work-item-templates.update');
        Route::delete('/modelli-attivita/{workItemTemplate}', [WorkItemTemplateController::class, 'destroy'])
            ->name('work-item-templates.destroy');
    });

    Route::middleware('role:staff')->group(function () {
        Route::post('/contabilita/voci/{billableItem}/incassi', [CollectionController::class, 'store'])
            ->name('collections.store');
        Route::post('/contabilita/incassi/{billablePayment}/ricevuto', [CollectionController::class, 'markReceived'])
            ->name('collections.received');
        Route::delete('/contabilita/incassi/{billablePayment}', [CollectionController::class, 'destroy'])
            ->name('collections.destroy');
    });

    Route::middleware('role:admin')->group(function () {
        Route::resource('users', UserController::class)->except(['show']);

        /*
        | Sblocco del secondo fattore di un altro utente.
        |
        | L'admin sblocca i colleghi da qui; per l'admin stesso resta
        | `php artisan fianca:disable-2fa`, perche' per entrare
        | nell'interfaccia serve il secondo fattore — e se lo ha perso non
        | puo' sbloccarsi da solo.
        */
        Route::post('users/{user}/link-password', [UserController::class, 'sendPasswordLink'])
            ->name('users.password-link');
        Route::delete('users/{user}/due-fattori', [UserController::class, 'disableTwoFactor'])
            ->name('users.two-factor.destroy');

        // Il permesso dedicato all'uso di timbri e firme dei clienti: un atto a se', registrato.
        Route::post('users/{user}/permesso-firme', [UserController::class, 'toggleSignaturePermission'])
            ->name('users.signature-permission');

        // Il permesso «Valida bandi»: a una persona, non a un ruolo.
        Route::post('users/{user}/permesso-validazione', [UserController::class, 'toggleGrantValidation'])
            ->name('users.grant-validation-permission');

        /*
        | Revoca del canale Telegram di un utente.
        |
        | Accanto a quella del secondo fattore perche' e' lo stesso
        | gesto: un telefono perso si chiude da qui, e chi lo fa non deve
        | cercare in due posti diversi.
        */
        Route::delete('/users/{user}/telegram', [UserController::class, 'revokeTelegram'])
            ->name('users.telegram.destroy');

        Route::post('users/invitations', [UserInvitationController::class, 'store'])
            ->name('users.invitations.store');
        Route::post('users/invitations/{invitation}/resend', [UserInvitationController::class, 'resend'])
            ->name('users.invitations.resend');
        Route::delete('users/invitations/{invitation}', [UserInvitationController::class, 'destroy'])
            ->name('users.invitations.destroy');

        /*
        |------------------------------------------------------------------
        | Area Configurazioni
        |------------------------------------------------------------------
        | SMTP, chiavi API di Claude e Gemini, regole di accesso.
        | I segreti restano cifrati e non tornano mai in chiaro al frontend.
        */
        Route::get('/configurazioni', [SettingsController::class, 'index'])
            ->name('settings.index');
        Route::put('/configurazioni', [SettingsController::class, 'update'])
            ->name('settings.update');
        Route::post('/configurazioni/reset', [SettingsController::class, 'reset'])
            ->name('settings.reset');
        Route::post('/configurazioni/logo', [StudioLogoController::class, 'store'])
            ->name('settings.logo.store');
        Route::delete('/configurazioni/logo', [StudioLogoController::class, 'destroy'])
            ->name('settings.logo.destroy');
        /*
        |------------------------------------------------------------------
        | Testi dell'Area Cliente
        |------------------------------------------------------------------
        | Guida, informativa privacy e testo del consenso AI.
        |
        | Non stanno nel codice per due ragioni diverse: le spiegazioni della
        | guida cambiano dopo un mese di telefonate coi clienti, e
        | l'informativa la scrive il titolare del trattamento, non chi scrive
        | il software.
        |
        | Flusso: bozza -> pubblica -> (se cambia) versione nuova -> pubblica.
        | Una versione pubblicata non si modifica, perche' l'accettazione
        | registrata deve continuare a puntare al testo che il cliente ha
        | visto davvero.
        */
        /*
        |------------------------------------------------------------------
        | Integrazioni (Notion)
        |------------------------------------------------------------------
        | Esiste per una ragione sola: una sincronizzazione che fallisce in
        | silenzio e' peggio di una che non esiste, perche' si continua a
        | guardare un Notion fermo credendolo aggiornato. Qui gli errori si
        | vedono, si capisce cosa fare, e si riprova.
        */
        Route::get('/configurazioni/integrazioni', [IntegrationsController::class, 'index'])
            ->name('settings.integrations.index');
        Route::post('/configurazioni/integrazioni/prova', [IntegrationsController::class, 'testConnection'])
            ->name('settings.integrations.test');
        Route::post('/configurazioni/integrazioni/prova-database', [IntegrationsController::class, 'testDatabase'])
            ->name('settings.integrations.test-database');
        Route::post('/configurazioni/integrazioni/riprova', [IntegrationsController::class, 'retryFailed'])
            ->name('settings.integrations.retry');
        Route::post('/configurazioni/integrazioni/sincronizza', [IntegrationsController::class, 'syncNow'])
            ->name('settings.integrations.sync');
        Route::post('/configurazioni/integrazioni/importa', [IntegrationsController::class, 'importNow'])
            ->name('settings.integrations.import');

        Route::get('/configurazioni/validita-documenti', [DocumentValidityController::class, 'index'])
            ->name('settings.document-validity.index');
        Route::put('/configurazioni/validita-documenti', [DocumentValidityController::class, 'update'])
            ->name('settings.document-validity.update');

        Route::get('/configurazioni/testi-area-cliente', [ClientAreaTextController::class, 'index'])
            ->name('settings.client-area-texts.index');
        Route::post('/configurazioni/testi-area-cliente', [ClientAreaTextController::class, 'store'])
            ->name('settings.client-area-texts.store');
        Route::put('/configurazioni/testi-area-cliente/{clientAreaText}', [ClientAreaTextController::class, 'update'])
            ->name('settings.client-area-texts.update');
        Route::post('/configurazioni/testi-area-cliente/{clientAreaText}/pubblica', [ClientAreaTextController::class, 'publish'])
            ->name('settings.client-area-texts.publish');
        Route::post('/configurazioni/testi-area-cliente/{clientAreaText}/ritira', [ClientAreaTextController::class, 'unpublish'])
            ->name('settings.client-area-texts.unpublish');
        Route::post('/configurazioni/testi-area-cliente/{clientAreaText}/nuova-versione', [ClientAreaTextController::class, 'newVersion'])
            ->name('settings.client-area-texts.new-version');
        Route::delete('/configurazioni/testi-area-cliente/{clientAreaText}', [ClientAreaTextController::class, 'destroy'])
            ->name('settings.client-area-texts.destroy');

        Route::post('/configurazioni/prova-email', [SettingsController::class, 'testMail'])
            ->middleware('throttle:6,1')
            ->name('settings.test-mail');
        Route::post('/configurazioni/prova-ai', [SettingsController::class, 'testAi'])
            ->middleware('throttle:6,1')
            ->name('settings.test-ai');

        /*
        |------------------------------------------------------------------
        | Registro delle azioni (audit)
        |------------------------------------------------------------------
        | Sola lettura: le righe non si modificano né si eliminano.
        */
        Route::get('/registro-azioni', [AuditLogController::class, 'index'])
            ->name('audit.index');
    });

    /*
    |----------------------------------------------------------------------
    | Dashboard
    |----------------------------------------------------------------------
    | La dashboard filtra sempre con Project::visibleTo().
    | Gli export aggregati non sono ammessi al viewer.
    */
    Route::middleware(['verified', 'role:staff'])->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        /*
        | Cruscotto di finanza agevolata.
        |
        | Pagina separata dalla dashboard del Metodo 4A, non una scheda in piu'
        | dentro quella: le due rispondono a domande diverse. La 4A risponde a
        | «come vanno le commesse e chi ci sta lavorando», questa a «cosa devo
        | sbloccare oggi sulle pratiche».
        |
        | In sola lettura per tutto lo staff, viewer compreso: un conteggio
        | aggregato sui clienti che gia' vede non gli dice niente di nuovo.
        */
        Route::get('/cruscotto', [GrantDashboardController::class, 'index'])
            ->name('grants.dashboard');

        /*
        | Capitoli di spesa su tutte le pratiche.
        |
        | Terza pagina d'insieme, e la domanda e' un'altra ancora: non «come va
        | questa pratica» (la bussola) ne' «cosa sblocco oggi» (il cruscotto),
        | ma SU COSA SI STA SPENDENDO - e dove il pianificato non si sta
        | trasformando in speso. Non si ricava guardando venti bussole.
        |
        | Sola lettura per tutto lo staff: i numeri sono gia' filtrati da
        | visibleTo(), quindi ognuno vede l'aggregato dei propri clienti.
        */
        Route::get('/capitoli-spesa', [ExpenseChapterController::class, 'index'])
            ->name('grants.expense-chapters');

        /*
        | Assistente «Chiedi a FIANCA Growth».
        |
        | Admin, editor e viewer: tutti e tre in sola lettura, perche' gli
        | strumenti dell'assistente leggono e non scrivono. Il ruolo `client`
        | e' escluso a tre livelli — dalla rotta, dal gateway AI
        | (assertActorMayUseAi) e dagli strumenti, che filtrano su visibleTo.
        | E' ridondante di proposito: questa e' la pagina da cui si legge
        | tutto.
        |
        | Le conversazioni sono di chi le ha fatte: non esiste una rotta per
        | leggere quelle di un altro utente, nemmeno per l'admin.
        */
        /*
        | Il proprio canale Telegram.
        |
        | Il codice monouso si genera QUI, da una sessione con password e
        | secondo fattore superati: e' cio' che rende l'autorizzazione del
        | canale derivata da un accesso forte invece che sostitutiva.
        |
        | Ogni utente gestisce il proprio e nessun altro: non esiste una rotta
        | per collegare la chat di qualcun altro. La revoca di un terzo sta nel
        | pannello Utenti.
        */
        Route::get('/assistente/telegram', [TelegramChannelController::class, 'index'])
            ->name('telegram.index');
        Route::post('/assistente/telegram/codice', [TelegramChannelController::class, 'store'])
            ->name('telegram.code');
        Route::post('/assistente/telegram/riconferma', [TelegramChannelController::class, 'reconfirm'])
            ->name('telegram.reconfirm');
        Route::post('/assistente/telegram/prova', [TelegramChannelController::class, 'test'])
            ->name('telegram.test');
        Route::delete('/assistente/telegram', [TelegramChannelController::class, 'destroy'])
            ->name('telegram.destroy');

        Route::get('/assistente', [AssistantController::class, 'index'])
            ->name('assistant.index');
        Route::post('/assistente', [AssistantController::class, 'ask'])
            ->name('assistant.ask');
        Route::post('/assistente/messaggi/{message}/giudizio', [AssistantController::class, 'feedback'])
            ->whereNumber('message')
            ->name('assistant.feedback');
        Route::get('/assistente/{conversation}/esporta', [AssistantController::class, 'export'])
            ->whereNumber('conversation')
            ->name('assistant.export');
        Route::delete('/assistente/{conversation}', [AssistantController::class, 'destroy'])
            ->whereNumber('conversation')
            ->name('assistant.destroy');
        Route::post('/dashboard/preset', [DashboardController::class, 'savePreset'])->name('dashboard.preset.save');
        Route::get('/dashboard/preset', [DashboardController::class, 'applyPreset'])->name('dashboard.preset.apply');
    });

    Route::middleware(['verified', 'role:write'])->group(function () {
        Route::get('/dashboard/export-csv', [DashboardController::class, 'exportCsv'])->name('dashboard.export-csv');
        Route::get('/dashboard/export-xlsx', [DashboardController::class, 'exportXlsx'])->name('dashboard.export-xlsx');
    });

    /*
    |----------------------------------------------------------------------
    | Clienti
    |----------------------------------------------------------------------
    */
    // Prima la scrittura: `clients/{client}` si prenderebbe `clients/create`.
    Route::middleware(['role:write', 'resource.access'])->group(function () {
        Route::post('/clients/visura/leggi', [ClientVisuraController::class, 'read'])
            ->name('clients.visura.read');
        Route::resource('clients', ClientController::class)->except(['index', 'show']);
    });

    Route::middleware(['role:staff', 'resource.access'])->group(function () {
        Route::resource('clients', ClientController::class)->only(['index', 'show']);
    });

    /*
    |----------------------------------------------------------------------
    | Avvisi e scadenze
    |----------------------------------------------------------------------
    | Elenco filtrato per cliente assegnato dallo scope visibleTo: non passa
    | da resource.access perche non ha un id di risorsa nell URL.
    |
    | Il ruolo client NON e ammesso: questa e una pagina interna, con i
    | contatori di lavoro dello studio e i filtri per operatore. Il cliente
    | vede i propri avvisi nell Area Cliente, dove passano da AlertResource e
    | arrivano solo quelli con un messaggio scritto per lui.
    |
    | Lo scope visibleTo lo prevede ancora, e deve: la stessa query serve
    | l Area Cliente.
    */
    Route::middleware('role:staff')->group(function () {
        Route::get('/avvisi', [AlertController::class, 'index'])->name('alerts.index');
    });

    Route::middleware('role:write')->group(function () {
        Route::post('/avvisi/{alert}/prendi-in-carico', [AlertController::class, 'take'])
            ->name('alerts.take');
        Route::post('/avvisi/{alert}/risolvi', [AlertController::class, 'resolve'])
            ->name('alerts.resolve');
        Route::post('/avvisi/{alert}/ignora', [AlertController::class, 'ignore'])
            ->name('alerts.ignore');
        Route::post('/avvisi/{alert}/assegna', [AlertController::class, 'assign'])
            ->name('alerts.assign');
    });

    Route::middleware('role:admin')->group(function () {
        Route::post('/avvisi/ricalcola', [AlertController::class, 'refresh'])
            ->name('alerts.refresh');
    });

    /*
    |----------------------------------------------------------------------
    | Catalogo bandi
    |----------------------------------------------------------------------
    | Non è una risorsa di un cliente: il catalogo è condiviso, quindi non
    | passa da `resource.access` (che verifica l'appartenenza di progetti e
    | clienti). L'autorizzazione è nella GrantProgramPolicy: lo staff legge,
    | solo l'admin scrive.
    */
    /*
    | Radar bandi: gli avvisi trovati sulle fonti pubbliche, prima del
    | catalogo. Condiviso come il catalogo; i permessi sono nella
    | RadarItemPolicy (staff legge, chi scrive scarta, l'admin promuove).
    */
    Route::middleware('role:staff')->group(function () {
        Route::get('/radar', [RadarController::class, 'index'])->name('radar.index');
        // Prima delle rotte con {radarItem}: «giro» e «selezione» non sono id.
        Route::post('/radar/giro', [RadarController::class, 'run'])->name('radar.run');
        Route::post('/radar/selezione', [RadarController::class, 'bulk'])->name('radar.bulk');
        Route::get('/radar/{radarItem}', [RadarController::class, 'show'])->name('radar.show');
        Route::get('/radar/{radarItem}/aziende', [GrantFitController::class, 'radar'])->name('radar.fit');
        Route::post('/radar/{radarItem}/segui', [RadarController::class, 'follow'])->name('radar.follow');
        Route::delete('/radar/{radarItem}/segui', [RadarController::class, 'unfollow'])->name('radar.unfollow');
        Route::post('/radar/{radarItem}/promuovi', [RadarController::class, 'promote'])->name('radar.promote');
        Route::post('/radar/{radarItem}/scarta', [RadarController::class, 'discard'])->name('radar.discard');
        Route::post('/radar/{radarItem}/ripristina', [RadarController::class, 'restore'])->name('radar.restore');
        Route::post('/radar/{radarItem}/scheda', [RadarController::class, 'enrich'])->name('radar.enrich');
    });

    // ATTENZIONE ALL'ORDINE: /bandi/crea va dichiarata PRIMA di
    // /bandi/{grantProgram}, altrimenti "crea" viene interpretato come id di
    // un bando e la pagina risponde 404.
    Route::middleware('role:admin')->group(function () {
        Route::get('/bandi/crea', [GrantProgramController::class, 'create'])
            ->name('grant-programs.create');
        Route::get('/bandi/documenti-per-fase', [GrantPhaseConversionController::class, 'show'])
            ->name('grant-programs.phases.preview');
        Route::post('/bandi/documenti-per-fase', [GrantPhaseConversionController::class, 'store'])
            ->name('grant-programs.phases.apply');
        Route::post('/bandi/tipi-documento', DocumentTypeController::class)
            ->name('document-types.store');
        Route::post('/bandi', [GrantProgramController::class, 'store'])
            ->name('grant-programs.store');
    });

    Route::middleware('role:staff')->group(function () {
        Route::get('/bandi', [GrantProgramController::class, 'index'])
            ->name('grant-programs.index');
        Route::get('/codici-ateco', AtecoController::class)->name('ateco.index');
        // Prima di /bandi/{grantProgram}: «confronto» non è un id.
        Route::get('/bandi/confronto', [GrantFitController::class, 'compare'])
            ->name('grant-programs.compare');
        Route::get('/bandi/{grantProgram}/aziende', [GrantFitController::class, 'program'])
            ->name('grant-programs.fit');
        Route::get('/bandi/{grantProgram}', [GrantProgramController::class, 'show'])
            ->name('grant-programs.show');
        Route::get('/bandi/{grantProgram}/modello-liberatoria', [GrantProgramController::class, 'downloadReleaseModel'])
            ->name('grant-programs.release-model.download');
        Route::get('/bandi/{grantProgram}/lettura', [GrantReadingController::class, 'show'])
            ->name('grant-programs.reading');
        Route::get('/bandi/{grantProgram}/documenti-ufficiali/{document}', [GrantReadingController::class, 'document'])
            ->name('grant-programs.documents.show');
        Route::get('/bandi/{grantProgram}/spazio-ai', [GrantSpaceController::class, 'show'])
            ->name('grant-programs.space');
        Route::get('/bandi/{grantProgram}/spazio-ai/documenti/{file}', [GrantSpaceController::class, 'file'])
            ->name('grant-programs.space.file');
        Route::get('/bandi/{grantProgram}/spazio-ai/bozze', [GrantDraftController::class, 'index'])
            ->name('grant-programs.drafts');
        Route::get('/bandi/{grantProgram}/spazio-ai/bozze/{draft}', [GrantDraftController::class, 'show'])
            ->name('grant-programs.drafts.show');
        Route::get('/bandi/{grantProgram}/spazio-ai/bozze/{draft}/word', [GrantDraftController::class, 'word'])
            ->name('grant-programs.drafts.word');

        // Non è degli amministratori: decide il permesso «Valida bandi».
        Route::post('/bandi/{grantProgram}/valida', [GrantProgramController::class, 'validateProgram'])
            ->name('grant-programs.validate');
    });

    // Chiedere spende credito: chi legge soltanto vede le risposte e basta.
    Route::middleware('role:write')->group(function () {
        Route::post('/bandi/{grantProgram}/spazio-ai', [GrantSpaceController::class, 'ask'])
            ->name('grant-programs.space.ask');
        Route::delete('/bandi/{grantProgram}/spazio-ai/domande/{question}', [GrantSpaceController::class, 'destroyQuestion'])
            ->name('grant-programs.space.questions.destroy');
        Route::post('/bandi/{grantProgram}/spazio-ai/domande/{question}/faq', [GrantFaqController::class, 'store'])
            ->name('grant-programs.faqs.store');
        Route::put('/bandi/{grantProgram}/faq/{faq}', [GrantFaqController::class, 'update'])
            ->name('grant-programs.faqs.update');
        Route::delete('/bandi/{grantProgram}/faq/{faq}', [GrantFaqController::class, 'destroy'])
            ->name('grant-programs.faqs.destroy');
        Route::post('/bandi/{grantProgram}/spazio-ai/documenti', [GrantSpaceController::class, 'upload'])
            ->name('grant-programs.space.files.store');
        Route::delete('/bandi/{grantProgram}/spazio-ai/documenti/{file}', [GrantSpaceController::class, 'destroyFile'])
            ->name('grant-programs.space.files.destroy');
        Route::post('/bandi/{grantProgram}/spazio-ai/bozze', [GrantDraftController::class, 'store'])
            ->name('grant-programs.drafts.store');
        Route::put('/bandi/{grantProgram}/spazio-ai/bozze/{draft}', [GrantDraftController::class, 'update'])
            ->name('grant-programs.drafts.update');
        Route::put('/bandi/{grantProgram}/spazio-ai/bozze/{draft}/indice', [GrantDraftController::class, 'outline'])
            ->name('grant-programs.drafts.outline');
        Route::put('/bandi/{grantProgram}/spazio-ai/bozze/{draft}/sezioni/{section}', [GrantDraftController::class, 'section'])
            ->name('grant-programs.drafts.section');
        Route::post('/bandi/{grantProgram}/spazio-ai/bozze/{draft}/scrivi', [GrantDraftController::class, 'write'])
            ->name('grant-programs.drafts.write');
        Route::post('/bandi/{grantProgram}/spazio-ai/bozze/{draft}/versioni/{version}', [GrantDraftController::class, 'restore'])
            ->name('grant-programs.drafts.restore');
        Route::delete('/bandi/{grantProgram}/spazio-ai/bozze/{draft}', [GrantDraftController::class, 'destroy'])
            ->name('grant-programs.drafts.destroy');
    });

    Route::middleware('role:write')->post('/bandi/{grantProgram}/aziende/avvisa', [GrantFitController::class, 'notify'])
        ->name('grant-programs.fit.notify');

    Route::middleware('role:admin')->group(function () {
        Route::post('/bandi/{grantProgram}/contributo-medio', [GrantFitController::class, 'expectedAid'])
            ->name('grant-programs.expected-aid');
        Route::get('/bandi/{grantProgram}/modifica', [GrantProgramController::class, 'edit'])
            ->name('grant-programs.edit');
        Route::post('/bandi/{grantProgram}/fonti', [GrantSourceController::class, 'store'])
            ->name('grant-programs.sources.store');
        Route::post('/bandi/{grantProgram}/fonti/controlla', [GrantSourceController::class, 'check'])
            ->middleware('throttle:10,1')
            ->name('grant-programs.sources.check');
        Route::delete('/bandi/{grantProgram}/fonti/{source}', [GrantSourceController::class, 'destroy'])
            ->name('grant-programs.sources.destroy');
        Route::post('/bandi/{grantProgram}/fonti/{source}/letta', [GrantSourceController::class, 'read'])
            ->name('grant-programs.sources.read');
        Route::post('/bandi/{grantProgram}/fonti/{source}/conferma', [GrantSourceController::class, 'follow'])
            ->name('grant-programs.sources.follow');
        Route::post('/bandi/{grantProgram}/fonti/{source}/mantieni', [GrantSourceController::class, 'keep'])
            ->name('grant-programs.sources.keep');
        Route::post('/bandi/{grantProgram}/fonti/{source}/novita', [GrantSourceController::class, 'acknowledge'])
            ->name('grant-programs.sources.acknowledge');
        Route::post('/bandi/{grantProgram}/nuova-edizione', [GrantSourceController::class, 'edition'])
            ->name('grant-programs.editions.store');
        Route::put('/bandi/{grantProgram}', [GrantProgramController::class, 'update'])
            ->name('grant-programs.update');
        Route::delete('/bandi/{grantProgram}', [GrantProgramController::class, 'destroy'])
            ->name('grant-programs.destroy');
        Route::post('/bandi/{grantProgram}/modello-liberatoria', [GrantProgramController::class, 'uploadReleaseModel'])
            ->name('grant-programs.release-model.store');
        Route::delete('/bandi/{grantProgram}/modello-liberatoria', [GrantProgramController::class, 'removeReleaseModel'])
            ->name('grant-programs.release-model.destroy');

        // Le note proposte rispondendo a un cliente.
        Route::post('/bandi/{grantProgram}/note/{opinion}/aggiungi', [ExpenseOpinionController::class, 'addNote'])
            ->name('grant-programs.notes.add');
        Route::post('/bandi/{grantProgram}/note/{opinion}/scarta', [ExpenseOpinionController::class, 'discardNote'])
            ->name('grant-programs.notes.discard');

        // I dati letti dai documenti ufficiali.
        Route::post('/bandi/{grantProgram}/lettura', [GrantReadingController::class, 'start'])
            ->name('grant-programs.reading.start');
        Route::post('/bandi/{grantProgram}/documenti-ufficiali', [GrantReadingController::class, 'upload'])
            ->name('grant-programs.documents.store');
        Route::post('/bandi/{grantProgram}/documenti-ufficiali/{document}/drive', [GrantReadingController::class, 'copyToDrive'])
            ->name('grant-programs.documents.drive-copy');
        Route::post('/bandi/{grantProgram}/lettura/conferma', [GrantReadingController::class, 'confirm'])
            ->name('grant-programs.reading.confirm');
        Route::post('/bandi/{grantProgram}/lettura/conferma-chiari', [GrantReadingController::class, 'confirmClear'])
            ->name('grant-programs.reading.confirm-clear');
        Route::post('/bandi/{grantProgram}/lettura/correggi', [GrantReadingController::class, 'correct'])
            ->name('grant-programs.reading.correct');
        Route::post('/bandi/{grantProgram}/lettura/mantieni', [GrantReadingController::class, 'keep'])
            ->name('grant-programs.reading.keep');
    });

    /*
    |----------------------------------------------------------------------
    | Archivio documentale del cliente
    |----------------------------------------------------------------------
    | Il download NON e' un link statico: passa dal controller, che verifica
    | la policy e registra l'accesso. In archivio ci sono documenti d'identita'
    | e bilanci.
    |
    | Queste sono rotte INTERNE: solo staff. Il cliente non entra da qui, come
    | per ogni altra pagina interna: il suo accesso all'archivio passera'
    | dall'Area Cliente (fase 4), che chiamera' lo stesso service.
    | ClientDocumentPolicy e' gia' scritta per riconoscere l'utente cliente.
    */
    /*
    |----------------------------------------------------------------------
    | Deleghe, timbri e firme (§10, usi autorizzati il 27/11/2026)
    |----------------------------------------------------------------------
    | Tutto 404 a interruttore spento. L'uso di timbro e firma pretende il
    | permesso dedicato `signature.use`, una delega in vigore e la conferma.
    | Fuori da scopeBindings(): deleghe e archivio si controllano a mano.
    */
    Route::middleware('resource.access')->group(function () {
        Route::middleware('role:staff')->group(function () {
            Route::get('/clients/{client}/deleghe-firme', [ClientSignatureController::class, 'index'])
                ->name('clients.signatures.index');
            Route::get('/clients/{client}/deleghe-firme/archivio/{signatureAsset}/anteprima', [ClientSignatureController::class, 'preview'])
                ->name('clients.signatures.preview');
        });

        Route::middleware('role:write')->group(function () {
            Route::post('/clients/{client}/deleghe-firme/deleghe', [ClientSignatureController::class, 'storeDelegation'])
                ->name('clients.signatures.delegations.store');
            Route::post('/clients/{client}/deleghe-firme/deleghe/{delegation}/revoca', [ClientSignatureController::class, 'revokeDelegation'])
                ->name('clients.signatures.delegations.revoke');
            Route::post('/clients/{client}/deleghe-firme/archivio', [ClientSignatureController::class, 'storeAsset'])
                ->name('clients.signatures.assets.store');
            Route::post('/clients/{client}/deleghe-firme/archivio/{signatureAsset}/revoca', [ClientSignatureController::class, 'revokeAsset'])
                ->name('clients.signatures.assets.revoke');
            Route::post('/clients/{client}/deleghe-firme/applica', [ClientSignatureController::class, 'apply'])
                ->name('clients.signatures.apply');
        });
    });

    Route::post('/copie-drive/{driveCopy}/togli', [DriveRemovalController::class, 'store'])
        ->middleware('role:write')
        ->name('drive-copies.remove');

    Route::middleware('resource.access')->scopeBindings()->group(function () {
        Route::middleware('role:staff')->group(function () {
            Route::get('/clients/{client}/documenti', [ClientDocumentController::class, 'index'])
                ->name('clients.documents.index');
            Route::get('/clients/{client}/documenti/{clientDocument}/scarica', [ClientDocumentController::class, 'download'])
                ->name('clients.documents.download');
        });

        // Il viewer legge e scarica, ma non carica: e' sola lettura.
        Route::middleware('role:write')->group(function () {
            Route::post('/clients/{client}/documenti', [ClientDocumentController::class, 'store'])
                ->name('clients.documents.store');
        });

        Route::middleware('role:write')->group(function () {
            Route::post('/clients/{client}/documenti/{clientDocument}/verifica', [ClientDocumentController::class, 'verify'])
                ->name('clients.documents.verify');
            Route::post('/clients/{client}/documenti/{clientDocument}/rifiuta', [ClientDocumentController::class, 'reject'])
                ->name('clients.documents.reject');
            Route::post('/clients/{client}/documenti/{clientDocument}/copia-drive', [ClientDocumentController::class, 'copyToDrive'])
                ->name('clients.documents.drive-copy');
            Route::delete('/clients/{client}/documenti/{clientDocument}', [ClientDocumentController::class, 'destroy'])
                ->name('clients.documents.destroy');
        });

        /*
        |------------------------------------------------------------------
        | Onboarding del nuovo cliente
        |------------------------------------------------------------------
        | L'appuntamento ha due date: quella proposta dal cliente (dall'Area
        | Cliente, fase 4) e quella confermata dallo studio. Con un solo
        | campo una proposta sembrerebbe un appuntamento preso.
        */
        Route::middleware('role:staff')->group(function () {
            Route::get('/clients/{client}/avvio', [OnboardingController::class, 'show'])
                ->name('clients.onboarding.show');
        });

        Route::middleware('role:write')->group(function () {
            Route::post('/clients/{client}/avvio', [OnboardingController::class, 'start'])
                ->name('clients.onboarding.start');
            Route::post('/clients/{client}/avvio/{onboarding}/avanza', [OnboardingController::class, 'advance'])
                ->name('clients.onboarding.advance');
            Route::post('/clients/{client}/avvio/{onboarding}/appuntamento', [OnboardingController::class, 'confirmAppointment'])
                ->name('clients.onboarding.appointment');
            Route::post('/clients/{client}/avvio/{onboarding}/documenti', [OnboardingController::class, 'refreshDocuments'])
                ->name('clients.onboarding.documents');
        });

        /*
        |------------------------------------------------------------------
        | Bisogni e opportunita' di finanziamento
        |------------------------------------------------------------------
        | Il flusso ha un'approvazione umana obbligatoria: nessuna
        | opportunita' raggiunge il cliente senza che una persona l'abbia
        | approvata e abbia scritto il messaggio. Vedi OpportunityStatus.
        */
        Route::middleware('role:staff')->group(function () {
            Route::get('/clients/{client}/opportunita', [OpportunityController::class, 'index'])
                ->name('clients.opportunities.index');
        });

        Route::middleware('role:write')->group(function () {
            /*
            | Sincronizzazione Notion per questo cliente.
            |
            | Spenta per default: i dati di un'azienda non escono verso un
            | servizio esterno perche' qualcuno ha attivato un'integrazione,
            | ma perche' per quell'azienda si e' deciso di farlo.
            |
            | Spegnendola si archiviano le pagine gia' create: lasciarle la'
            | significherebbe che spegnere il consenso non fa niente di
            | visibile.
            */
            Route::post('/clients/{client}/notion', [IntegrationsController::class, 'toggleClient'])
                ->name('clients.notion.toggle');

            // I dati aziendali proposti dal cliente: si confermano qui.
            Route::post('/clients/{client}/dati-proposti/{profileProposal}', [ClientVisuraController::class, 'decide'])
                ->name('clients.profile-proposal.decide');

            Route::post('/clients/{client}/bisogni', [OpportunityController::class, 'storeNeed'])
                ->name('clients.needs.store');
            Route::put('/clients/{client}/bisogni/{need}', [OpportunityController::class, 'updateNeed'])
                ->name('clients.needs.update');
            Route::delete('/clients/{client}/bisogni/{need}', [OpportunityController::class, 'destroyNeed'])
                ->name('clients.needs.destroy');
            Route::post('/clients/{client}/bisogni/importa', [OpportunityController::class, 'importNeeds'])
                ->name('clients.needs.import');

            Route::post('/clients/{client}/opportunita/abbina', [OpportunityController::class, 'match'])
                ->name('clients.opportunities.match');
            Route::post('/clients/{client}/opportunita/{opportunity}/approva', [OpportunityController::class, 'approve'])
                ->name('clients.opportunities.approve');
            Route::post('/clients/{client}/opportunita/{opportunity}/scarta', [OpportunityController::class, 'discard'])
                ->name('clients.opportunities.discard');
            Route::post('/clients/{client}/opportunita/{opportunity}/invia', [OpportunityController::class, 'send'])
                ->name('clients.opportunities.send');
            Route::post('/clients/{client}/opportunita/{opportunity}/decisione', [OpportunityController::class, 'decide'])
                ->name('clients.opportunities.decide');
            Route::post('/clients/{client}/opportunita/{opportunity}/converti', [OpportunityController::class, 'convert'])
                ->name('clients.opportunities.convert');
        });

        /*
        |------------------------------------------------------------------
        | Scheda azienda: bilanci, dimensione d'impresa, registro aiuti
        |------------------------------------------------------------------
        | I due calcoli di questa pagina — dimensione d'impresa e plafond de
        | minimis — sono avvisi con un numero, non decisioni.
        */
        Route::middleware('role:staff')->group(function () {
            Route::get('/clients/{client}/scheda', [CompanyProfileController::class, 'show'])
                ->name('clients.profile.show');

            /*
            | Mandati professionali.
            |
            | In lettura per tutto lo staff: sapere a quali condizioni si
            | lavora su un cliente serve anche a chi non le puo' cambiare, e
            | nasconderlo produce domande al telefono.
            */
            Route::get('/clients/{client}/mandati', [MandateController::class, 'index'])
                ->name('clients.mandates.index');
            Route::get('/clients/{client}/mandati/{mandate}/pdf', [MandateController::class, 'pdf'])
                ->name('clients.mandates.pdf');
        });

        Route::middleware('role:write')->group(function () {
            Route::post('/clients/{client}/mandati', [MandateController::class, 'store'])
                ->name('clients.mandates.store');
            Route::post('/clients/{client}/mandati/{mandate}/invia', [MandateController::class, 'send'])
                ->name('clients.mandates.send');
            Route::post('/clients/{client}/mandati/{mandate}/firma', [MandateController::class, 'sign'])
                ->name('clients.mandates.sign');
            Route::delete('/clients/{client}/mandati/{mandate}', [MandateController::class, 'cancel'])
                ->name('clients.mandates.cancel');
        });

        Route::middleware('role:write')->group(function () {
            Route::post('/clients/{client}/scheda/bilanci', [CompanyProfileController::class, 'storeFinancial'])
                ->name('clients.profile.financials.store');
            Route::post('/clients/{client}/scheda/bilanci/{financial}/conferma', [CompanyProfileController::class, 'confirmFinancial'])
                ->name('clients.profile.financials.confirm');

            /*
            | Estrazione dei dati di bilancio da un documento in archivio.
            |
            | Dal documento gia' caricato e non da un file nuovo: il bilancio
            | serve anche ad altro, e caricarlo una seconda volta solo per
            | leggerlo creerebbe due copie di cui una scollegata.
            |
            | Un esercizio gia' confermato non viene sovrascritto.
            */
            /*
            | Il parametro si chiama `clientDocument` e non `document`.
            |
            | `scopeBindings()` cerca sul genitore una relazione chiamata
            | Str::plural(Str::camel($parametro)): con `document` cercherebbe
            | `documents()`, che su Client non esiste, e la rotta
            | risponderebbe 500 invece di 404. Con `clientDocument` trova
            | `clientDocuments()` - e da li' arriva gratis la garanzia che un
            | documento di un'altra azienda non si possa leggere.
            */
            Route::post('/clients/{client}/scheda/bilanci/estrai/{clientDocument}', [CompanyProfileController::class, 'extractFinancials'])
                ->name('clients.profile.financials.extract');
            Route::post('/clients/{client}/scheda/dimensione/conferma', [CompanyProfileController::class, 'confirmCompanySize'])
                ->name('clients.profile.size.confirm');
            Route::post('/clients/{client}/scheda/aiuti', [CompanyProfileController::class, 'storeStateAid'])
                ->name('clients.profile.aids.store');
            Route::delete('/clients/{client}/scheda/aiuti/{stateAid}', [CompanyProfileController::class, 'destroyStateAid'])
                ->name('clients.profile.aids.destroy');

            /*
            | Soggetti e partecipazioni.
            |
            | I nomi dei parametri non sono liberi: `scopeBindings()` cerca sul
            | genitore una relazione chiamata Str::plural(Str::camel($param)).
            | `{person}` trova `people()` e `{participation}` trova
            | `participations()` su Client - cosi' il soggetto di un'altra
            | azienda da' 404 prima di entrare nel controller. Un nome diverso
            | (`{clientPerson}`) cercherebbe `clientPeople()`, che non esiste,
            | e la rotta risponderebbe 500.
            */
            Route::post('/clients/{client}/scheda/soggetti', [ClientStructureController::class, 'storePerson'])
                ->name('clients.profile.people.store');
            Route::put('/clients/{client}/scheda/soggetti/{person}', [ClientStructureController::class, 'updatePerson'])
                ->name('clients.profile.people.update');
            Route::delete('/clients/{client}/scheda/soggetti/{person}', [ClientStructureController::class, 'destroyPerson'])
                ->name('clients.profile.people.destroy');

            /*
            | Richieste di documenti: il registro di cosa e' stato chiesto.
            |
            | La CHIUSURA non e' qui: avviene da sola quando il documento
            | entra in archivio. Una chiusura manuale resterebbe da fare per
            | sempre, e il registro mostrerebbe arretrati inesistenti.
            */
            Route::post('/clients/{client}/scheda/richieste', [DocumentRequestController::class, 'store'])
                ->name('clients.profile.requests.store');
            Route::post('/clients/{client}/scheda/richieste/{documentRequest}/chiudi', [DocumentRequestController::class, 'waive'])
                ->name('clients.profile.requests.waive');
            Route::delete('/clients/{client}/scheda/richieste/{documentRequest}', [DocumentRequestController::class, 'cancel'])
                ->name('clients.profile.requests.cancel');

            Route::post('/clients/{client}/scheda/partecipazioni', [ClientStructureController::class, 'storeParticipation'])
                ->name('clients.profile.participations.store');
            Route::delete('/clients/{client}/scheda/partecipazioni/{participation}', [ClientStructureController::class, 'destroyParticipation'])
                ->name('clients.profile.participations.destroy');
        });
    });

    /*
    |----------------------------------------------------------------------
    | Pratiche di finanza agevolata
    |----------------------------------------------------------------------
    | La pratica È una risorsa del cliente: tutte le rotte con
    | {grantApplication} passano da `resource.access`, come quelle con
    | {project} e {client}. RouteCoverageTest fallisce se una resta fuori.
    |
    | ATTENZIONE ALL'ORDINE: /pratiche/crea prima di /pratiche/{grantApplication}.
    */
    Route::middleware('role:write')->group(function () {
        Route::get('/pratiche/crea', [GrantApplicationController::class, 'create'])
            ->name('grant-applications.create');
        Route::get('/pratiche/da-collegare', [ProjectLinkController::class, 'index'])
            ->name('grant-applications.to-link');
        Route::post('/pratiche/da-collegare', [ProjectLinkController::class, 'store'])
            ->name('grant-applications.to-link.store');
        Route::post('/bandi/bozza', [GrantProgramController::class, 'storeDraft'])
            ->name('grant-programs.draft');
        Route::get('/bandi/{grantProgram}/voce', [GrantProgramController::class, 'option'])
            ->name('grant-programs.option');
        Route::post('/pratiche', [GrantApplicationController::class, 'store'])
            ->name('grant-applications.store');
    });

    // I file portati in blocco: in archivio entrano solo dopo la conferma.
    Route::middleware('role:write')->prefix('documenti-da-riconoscere')->name('document-intakes.')
        ->controller(DocumentIntakeController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('/{documentIntake}', 'show')->name('show');
            Route::post('/{documentIntake}/avvia', 'start')->name('start');
            Route::post('/{documentIntake}/file', 'upload')->name('upload');
            Route::get('/{documentIntake}/file/{file}', 'view')->name('view');
            Route::patch('/{documentIntake}/file/{file}', 'update')->name('update');
            Route::post('/{documentIntake}/assegna', 'assign')->name('assign');
            Route::post('/{documentIntake}/conferma', 'confirm')->name('confirm');
            Route::post('/{documentIntake}/scarta', 'discard')->name('discard');
            Route::post('/{documentIntake}/leggi', 'readWithAi')->name('read');
            Route::post('/{documentIntake}/file/{file}/leggi', 'readOneWithAi')->name('read-one');
            Route::delete('/{documentIntake}', 'destroy')->name('destroy');
        });

    Route::middleware('role:staff')->group(function () {
        /*
        | Preset dei filtri dell'elenco pratiche.
        |
        | Ammessi al viewer come gli altri preset: scrivono sul profilo di chi
        | li salva, non sui dati di un cliente, e non hanno un id di risorsa
        | nell'URL su cui ci sia qualcosa da autorizzare.
        */
        Route::post('/pratiche/filtri', [GrantApplicationController::class, 'savePreset'])
            ->name('grant-applications.preset.save');
        Route::get('/pratiche/filtri', [GrantApplicationController::class, 'applyPreset'])
            ->name('grant-applications.preset.apply');
        Route::delete('/pratiche/filtri', [GrantApplicationController::class, 'forgetPreset'])
            ->name('grant-applications.preset.forget');

        // L'avanzamento dell'import delle pratiche gia' gestite (§11.4).
        Route::get('/import-pratiche', [DossierImportController::class, 'overview'])
            ->name('grant-applications.imports.overview');
        Route::get('/pratiche', [GrantApplicationController::class, 'index'])
            ->name('grant-applications.index');
    });

    /*
    |----------------------------------------------------------------------
    | Dossier di rendicontazione
    |----------------------------------------------------------------------
    | Fuori da scopeBindings() di proposito: imputazioni, pagamenti ed
    | elementi d'integrazione non sono figli diretti della pratica, e lo
    | scoping automatico cercherebbe relazioni che non esistono. L'appartenenza
    | alla pratica la controlla il controller, oggetto per oggetto, con un 404.
    */
    Route::middleware('resource.access')->group(function () {
        Route::middleware('role:staff')->group(function () {
            Route::get('/pratiche/{grantApplication}/dossier', [ReportingDossierController::class, 'index'])
                ->name('grant-applications.dossier.index');
            Route::get('/pratiche/{grantApplication}/dossier/acquisti/{procurement}', [ReportingDossierController::class, 'show'])
                ->name('grant-applications.dossier.show');
            Route::get('/pratiche/{grantApplication}/dossier/riepilogo-ente', [ReportingDossierController::class, 'downloadSummary'])
                ->name('grant-applications.dossier.summary');
            Route::get('/pratiche/{grantApplication}/dossier/acquisti/{procurement}/liberatoria/facsimile', [SupplierReleaseController::class, 'facsimile'])
                ->name('grant-applications.dossier.release.facsimile');

            // Il simulatore non salva niente: basta poter vedere la pratica.
            Route::post('/pratiche/{grantApplication}/dossier/acquisti/simula', [DossierVariationController::class, 'simulatePurchase'])
                ->name('grant-applications.dossier.purchase.simulate');
            Route::post('/pratiche/{grantApplication}/dossier/variazioni/simula', [DossierVariationController::class, 'simulate'])
                ->name('grant-applications.dossier.variation.simulate');
        });

        Route::middleware('role:write')->group(function () {
            Route::post('/pratiche/{grantApplication}/dossier/acquisti', [ReportingDossierController::class, 'storeProcurement'])
                ->name('grant-applications.dossier.store');
            Route::post('/pratiche/{grantApplication}/dossier/acquisti/{procurement}/documenti', [ReportingDossierController::class, 'attachDocument'])
                ->name('grant-applications.dossier.attach');
            Route::delete('/pratiche/{grantApplication}/dossier/acquisti/{procurement}/documenti/{procurementDocument}', [ReportingDossierController::class, 'detachDocument'])
                ->name('grant-applications.dossier.detach');

            Route::post('/pratiche/{grantApplication}/dossier/imputazioni/{allocation}/conferma', [ReportingDossierController::class, 'confirmAllocation'])
                ->name('grant-applications.dossier.allocation.confirm');
            Route::post('/pratiche/{grantApplication}/dossier/righe/{expenseLine}/imputa', [ReportingDossierController::class, 'allocateLine'])
                ->name('grant-applications.dossier.line.allocate');

            Route::post('/pratiche/{grantApplication}/dossier/pagamenti/{expensePayment}/verifica', [ReportingDossierController::class, 'verifyPayment'])
                ->name('grant-applications.dossier.payment.verify');
            Route::post('/pratiche/{grantApplication}/dossier/pagamenti/{expensePayment}/rifiuta', [ReportingDossierController::class, 'rejectPayment'])
                ->name('grant-applications.dossier.payment.reject');

            Route::post('/pratiche/{grantApplication}/dossier/titoli/{requirement}/conferma', [ReportingDossierController::class, 'confirmTechnical'])
                ->name('grant-applications.dossier.technical.confirm');
            Route::post('/pratiche/{grantApplication}/dossier/titoli/{requirement}/stato', [ReportingDossierController::class, 'transitionTechnical'])
                ->name('grant-applications.dossier.technical.transition');

            Route::post('/pratiche/{grantApplication}/dossier/integrazioni/elementi/{item}/fornito', [ReportingDossierController::class, 'provideItem'])
                ->name('grant-applications.dossier.integration.provide');
            Route::post('/pratiche/{grantApplication}/dossier/integrazioni/elementi/{item}/scarta', [ReportingDossierController::class, 'dismissItem'])
                ->name('grant-applications.dossier.integration.dismiss');
            Route::post('/pratiche/{grantApplication}/dossier/integrazioni/{integrationRequest}/inviata', [ReportingDossierController::class, 'markIntegrationSent'])
                ->name('grant-applications.dossier.integration.sent');

            Route::post('/pratiche/{grantApplication}/dossier/integrazioni', [ReportingDossierController::class, 'storeIntegration'])
                ->name('grant-applications.dossier.integration.store');
            Route::post('/pratiche/{grantApplication}/dossier/integrazioni/{integrationRequest}/elementi', [ReportingDossierController::class, 'addIntegrationItem'])
                ->name('grant-applications.dossier.integration.item');
            Route::post('/pratiche/{grantApplication}/dossier/titoli/suggerisci', [ReportingDossierController::class, 'suggestTechnical'])
                ->name('grant-applications.dossier.technical.suggest');

            Route::post('/pratiche/{grantApplication}/dossier/variazioni', [DossierVariationController::class, 'store'])
                ->name('grant-applications.dossier.variation.store');
            Route::post('/pratiche/{grantApplication}/dossier/variazioni/{variation}/stato', [DossierVariationController::class, 'transition'])
                ->name('grant-applications.dossier.variation.transition');

            // Le pratiche già avviate altrove, registrate tutte insieme.
            Route::get('/import-pratiche/nuove', [PracticeRegistrationController::class, 'create'])
                ->name('grant-applications.imports.register');
            Route::get('/import-pratiche/modello', [PracticeRegistrationController::class, 'template'])
                ->name('grant-applications.imports.template');
            Route::post('/import-pratiche/foglio', [PracticeRegistrationController::class, 'read'])
                ->name('grant-applications.imports.sheet');
            Route::post('/import-pratiche', [PracticeRegistrationController::class, 'store'])
                ->name('grant-applications.imports.store');

            // Dalla domanda, dalla concessione e dalle fatture già in archivio.
            Route::post('/pratiche/{grantApplication}/dossier/import/dati/leggi', [DossierImportController::class, 'readFacts'])
                ->name('grant-applications.dossier.import.facts.read');
            Route::post('/pratiche/{grantApplication}/dossier/import/dati', [DossierImportController::class, 'applyFacts'])
                ->name('grant-applications.dossier.import.facts.apply');
            Route::post('/pratiche/{grantApplication}/dossier/import/fatture/{document}', [DossierImportController::class, 'registerInvoice'])
                ->whereNumber('document')->name('grant-applications.dossier.import.invoice');

            // Gli import di documenti: dal Drive si avviano da qui.
            Route::post('/pratiche/{grantApplication}/dossier/import/drive', [DossierImportController::class, 'fromDrive'])
                ->name('grant-applications.dossier.import.drive');
            Route::post('/pratiche/{grantApplication}/dossier/import/chiudi', [DossierImportController::class, 'complete'])
                ->name('grant-applications.dossier.import.complete');
            Route::post('/pratiche/{grantApplication}/dossier/import/leggi-domanda', [DossierImportController::class, 'readApplication'])
                ->name('grant-applications.dossier.import.read-application');
            Route::post('/pratiche/{grantApplication}/dossier/import/{importBatch}/conferma', [DossierImportController::class, 'confirm'])
                ->name('grant-applications.dossier.import.confirm');
            Route::post('/pratiche/{grantApplication}/dossier/import/{importBatch}/annulla', [DossierImportController::class, 'cancel'])
                ->name('grant-applications.dossier.import.cancel');

            // Il piano canoni del leasing, e l'ammissibilita' canone per canone.
            Route::post('/pratiche/{grantApplication}/dossier/acquisti/{procurement}/canoni', [LeasePlanController::class, 'store'])
                ->name('grant-applications.dossier.lease.store');
            Route::post('/pratiche/{grantApplication}/dossier/canoni/{leaseInstalment}/ammissibilita', [LeasePlanController::class, 'eligibility'])
                ->name('grant-applications.dossier.lease.eligibility');

            // La liberatoria del fornitore.
            Route::post('/pratiche/{grantApplication}/dossier/acquisti/{procurement}/liberatoria', [SupplierReleaseController::class, 'open'])
                ->name('grant-applications.dossier.release.open');
            Route::post('/pratiche/{grantApplication}/dossier/acquisti/{procurement}/liberatoria/invia', [SupplierReleaseController::class, 'send'])
                ->name('grant-applications.dossier.release.send');
            Route::post('/pratiche/{grantApplication}/dossier/acquisti/{procurement}/liberatoria/ricevuta', [SupplierReleaseController::class, 'receive'])
                ->name('grant-applications.dossier.release.receive');
            Route::post('/pratiche/{grantApplication}/dossier/acquisti/{procurement}/liberatoria/verifica', [SupplierReleaseController::class, 'verify'])
                ->name('grant-applications.dossier.release.verify');
            Route::post('/pratiche/{grantApplication}/dossier/acquisti/{procurement}/liberatoria/rifiuta', [SupplierReleaseController::class, 'reject'])
                ->name('grant-applications.dossier.release.reject');
        });
    });

    // scopeBindings(): {planVersion} deve appartenere alla pratica indicata
    // nell'URL. La relazione cercata e' GrantApplication::planVersions().
    Route::middleware('resource.access')->scopeBindings()->group(function () {
        Route::middleware('role:staff')->group(function () {
            Route::get('/pratiche/{grantApplication}', [GrantApplicationController::class, 'show'])
                ->name('grant-applications.show');
        });

        Route::middleware('role:staff')->group(function () {
            Route::get('/pratiche/{grantApplication}/piano', [InvestmentPlanController::class, 'index'])
                ->name('grant-applications.plan.index');
            Route::get('/pratiche/{grantApplication}/piano/confronto', [InvestmentPlanController::class, 'compare'])
                ->name('grant-applications.plan.compare');

            /*
            | Il piano su carta intestata, e il modello da far compilare.
            |
            | In lettura: produrre un documento non cambia niente, e il
            | visualizzatore deve poterlo mandare al cliente senza chiedere.
            */
            Route::get('/pratiche/{grantApplication}/piano/modello', [InvestmentPlanController::class, 'template'])
                ->name('grant-applications.plan.template');
            Route::get('/pratiche/{grantApplication}/piano/{planVersion}/pdf', [InvestmentPlanController::class, 'exportPdf'])
                ->name('grant-applications.plan.pdf');
        });

        /*
        |------------------------------------------------------------------
        | Rendicontazione: SAL e rendicontazione finale
        |------------------------------------------------------------------
        | ATTENZIONE ALL ORDINE: /rendicontazioni/{grantReport}/file/{index}
        | e piu specifica e va dichiarata prima delle rotte con il solo
        | {grantReport}.
        */
        Route::middleware('role:staff')->group(function () {
            Route::get('/pratiche/{grantApplication}/rendicontazioni', [GrantReportController::class, 'index'])
                ->name('grant-applications.reports.index');
            Route::get('/pratiche/{grantApplication}/rendicontazioni/{grantReport}', [GrantReportController::class, 'show'])
                ->name('grant-applications.reports.show');
            Route::get('/pratiche/{grantApplication}/rendicontazioni/{grantReport}/file/{index}', [GrantReportController::class, 'download'])
                ->whereNumber('index')
                ->name('grant-applications.reports.download');
        });

        Route::middleware('role:write')->group(function () {
            Route::post('/pratiche/{grantApplication}/rendicontazioni', [GrantReportController::class, 'store'])
                ->name('grant-applications.reports.store');
            Route::post('/pratiche/{grantApplication}/rendicontazioni/{grantReport}/genera', [GrantReportController::class, 'generate'])
                ->name('grant-applications.reports.generate');
            Route::post('/pratiche/{grantApplication}/rendicontazioni/{grantReport}/invia', [GrantReportController::class, 'submit'])
                ->name('grant-applications.reports.submit');
            Route::delete('/pratiche/{grantApplication}/rendicontazioni/{grantReport}', [GrantReportController::class, 'destroy'])
                ->name('grant-applications.reports.destroy');
        });

        Route::middleware('role:staff')->group(function () {
            Route::get('/pratiche/{grantApplication}/comunicazioni', [GrantCommunicationController::class, 'index'])
                ->name('grant-applications.communications.index');
            Route::get('/pratiche/{grantApplication}/comunicazioni/{communication}/allegati/{file}', [GrantCommunicationController::class, 'download'])
                ->whereNumber('file')
                ->name('grant-applications.communications.download');
            Route::get('/pratiche/{grantApplication}/spese', [ExpenseController::class, 'index'])
                ->name('grant-applications.expenses.index');
            Route::get('/pratiche/{grantApplication}/spese/{expense}/scarica', [ExpenseController::class, 'download'])
                ->name('grant-applications.expenses.download');
        });

        Route::middleware('role:write')->group(function () {
            Route::post('/pratiche/{grantApplication}/comunicazioni', [GrantCommunicationController::class, 'store'])
                ->name('grant-applications.communications.store');
            // POST e non PUT: con i file allegati PHP non legge il corpo di una PUT.
            Route::post('/pratiche/{grantApplication}/comunicazioni/{communication}', [GrantCommunicationController::class, 'update'])
                ->name('grant-applications.communications.update');
            Route::post('/pratiche/{grantApplication}/comunicazioni/{communication}/risposta', [GrantCommunicationController::class, 'replied'])
                ->name('grant-applications.communications.replied');
            Route::delete('/pratiche/{grantApplication}/comunicazioni/{communication}', [GrantCommunicationController::class, 'destroy'])
                ->name('grant-applications.communications.destroy');
            Route::delete('/pratiche/{grantApplication}/comunicazioni/{communication}/allegati/{file}', [GrantCommunicationController::class, 'destroyFile'])
                ->whereNumber('file')
                ->name('grant-applications.communications.files.destroy');

            Route::post('/pratiche/{grantApplication}/spese', [ExpenseController::class, 'store'])
                ->name('grant-applications.expenses.store');
            Route::post('/pratiche/{grantApplication}/spese/importa', [ExpenseController::class, 'importInvoice'])
                ->name('grant-applications.expenses.import');
            Route::post('/pratiche/{grantApplication}/spese/suggerimenti', [ExpenseController::class, 'refreshSuggestions'])
                ->name('grant-applications.expenses.suggestions');
            Route::put('/pratiche/{grantApplication}/spese/{expense}', [ExpenseController::class, 'update'])
                ->name('grant-applications.expenses.update');
            Route::post('/pratiche/{grantApplication}/spese/{expense}/conferma', [ExpenseController::class, 'confirm'])
                ->name('grant-applications.expenses.confirm');
            Route::post('/pratiche/{grantApplication}/spese/{expense}/scarta', [ExpenseController::class, 'discard'])
                ->name('grant-applications.expenses.discard');
            Route::post('/pratiche/{grantApplication}/spese/{expense}/suggerimento', [ExpenseController::class, 'acceptSuggestion'])
                ->name('grant-applications.expenses.accept-suggestion');
            Route::post('/pratiche/{grantApplication}/spese/{expense}/pagamenti', [ExpenseController::class, 'addPayment'])
                ->name('grant-applications.expenses.payments.store');
            Route::post('/pratiche/{grantApplication}/spese/{expense}/avvisa-codici', [ExpenseController::class, 'notifyCodes'])
                ->name('grant-applications.expenses.notify-codes');
            Route::post('/pratiche/{grantApplication}/spese/{expense}/copia-drive', [ExpenseController::class, 'copyToDrive'])
                ->name('grant-applications.expenses.drive-copy');
        });

        Route::middleware('role:write')->group(function () {
            Route::post('/pratiche/{grantApplication}/piano', [InvestmentPlanController::class, 'store'])
                ->name('grant-applications.plan.store');
            Route::post('/pratiche/{grantApplication}/fornitori', [InvestmentPlanController::class, 'storeSupplier'])
                ->name('grant-applications.suppliers.store');
            Route::put('/pratiche/{grantApplication}/piano/{planVersion}', [InvestmentPlanController::class, 'update'])
                ->name('grant-applications.plan.update');
            Route::post('/pratiche/{grantApplication}/piano/{planVersion}/conferma', [InvestmentPlanController::class, 'confirm'])
                ->name('grant-applications.plan.confirm');
            Route::delete('/pratiche/{grantApplication}/piano/{planVersion}', [InvestmentPlanController::class, 'destroy'])
                ->name('grant-applications.plan.destroy');

            /*
            | Chiede al cliente i documenti obbligatori che mancano.
            |
            | Legge i requisiti del bando e l'archivio: chiede solo quello che
            | non c'e'. Richiedere un documento gia' mandato e' il modo piu'
            | diretto per far smettere di rispondere.
            */
            Route::post('/pratiche/{grantApplication}/richiedi-documenti', [DocumentRequestController::class, 'requestMissing'])
                ->name('grant-applications.request-documents');

            // Collega la pratica al mandato che la copre: da qui in poi fa
            // riferimento a QUELLE condizioni, anche se il cliente ne firmera'
            // altri.
            Route::post('/pratiche/{grantApplication}/mandato', [MandateController::class, 'attach'])
                ->name('grant-applications.attach-mandate');

            /*
            | Istruttoria: le attivita' della pratica.
            |
            | `{workItem}` e non `{item}`: `scopeBindings()` cerca sul genitore
            | una relazione chiamata Str::plural(Str::camel($param)), e
            | `workItems()` esiste su GrantApplication. Con un nome diverso la
            | rotta risponderebbe 500 invece di 404, e l'attivita' di un'altra
            | pratica diventerebbe raggiungibile.
            */
            Route::post('/pratiche/{grantApplication}/attivita/genera', [WorkItemController::class, 'generate'])
                ->name('grant-applications.work-items.generate');
            Route::post('/pratiche/{grantApplication}/attivita', [WorkItemController::class, 'store'])
                ->name('grant-applications.work-items.store');
            Route::post('/pratiche/{grantApplication}/attivita/{workItem}/incarico', [WorkItemController::class, 'assign'])
                ->name('grant-applications.work-items.assign');
            Route::post('/pratiche/{grantApplication}/attivita/{workItem}/scadenza', [WorkItemController::class, 'reschedule'])
                ->name('grant-applications.work-items.reschedule');
            Route::post('/pratiche/{grantApplication}/attivita/{workItem}/stato', [WorkItemController::class, 'transition'])
                ->name('grant-applications.work-items.transition');
            Route::post('/pratiche/{grantApplication}/attivita/{workItem}/verifica', [WorkItemController::class, 'verify'])
                ->name('grant-applications.work-items.verify');

            // L'import crea una BOZZA: un foglio sbagliato non deve poter
            // sostituire il piano su cui si sta lavorando.
            Route::post('/pratiche/{grantApplication}/piano/importa/anteprima', [InvestmentPlanController::class, 'previewImport'])
                ->name('grant-applications.plan.import.preview');
            Route::post('/pratiche/{grantApplication}/piano/importa', [InvestmentPlanController::class, 'import'])
                ->name('grant-applications.plan.import');
        });

        Route::middleware('role:write')->group(function () {
            Route::get('/pratiche/{grantApplication}/modifica', [GrantApplicationController::class, 'edit'])
                ->name('grant-applications.edit');
            Route::get('/pratiche/{grantApplication}/cambio-bando', [GrantApplicationController::class, 'programChange'])
                ->name('grant-applications.program-change');
            Route::put('/pratiche/{grantApplication}', [GrantApplicationController::class, 'update'])
                ->name('grant-applications.update');
            Route::delete('/pratiche/{grantApplication}', [GrantApplicationController::class, 'destroy'])
                ->name('grant-applications.destroy');
            Route::post('/pratiche/{grantApplication}/stato', [GrantApplicationController::class, 'transition'])
                ->name('grant-applications.transition');
            Route::post('/pratiche/{grantApplication}/fasi', [GrantApplicationController::class, 'openPhase'])
                ->name('grant-applications.phases.store');
            Route::post('/pratiche/{grantApplication}/documenti/{document}/fase', [GrantApplicationController::class, 'reviewDocument'])
                ->whereNumber('document')
                ->name('grant-applications.documents.review');
            Route::post('/pratiche/{grantApplication}/blocchi/{grantRule}', [GrantApplicationController::class, 'overrideRule'])
                ->withoutScopedBindings()
                ->name('grant-applications.rule-overrides.store');
            Route::delete('/pratiche/{grantApplication}/blocchi/{override}', [GrantApplicationController::class, 'revokeRuleOverride'])
                ->withoutScopedBindings()
                ->name('grant-applications.rule-overrides.destroy');
            Route::post('/pratiche/{grantApplication}/documenti', [GrantApplicationDocumentController::class, 'store'])
                ->name('grant-applications.documents.store');
            Route::post('/pratiche/{grantApplication}/documenti/{document}/archivio', [GrantApplicationDocumentController::class, 'link'])
                ->whereNumber('document')
                ->name('grant-applications.documents.link');
            Route::post('/pratiche/{grantApplication}/documenti/{document}/non-richiesto', [GrantApplicationDocumentController::class, 'exclude'])
                ->whereNumber('document')
                ->name('grant-applications.documents.exclude');
            Route::delete('/pratiche/{grantApplication}/documenti/{document}/non-richiesto', [GrantApplicationDocumentController::class, 'readmit'])
                ->whereNumber('document')
                ->name('grant-applications.documents.readmit');
        });
    });

    /*
    |----------------------------------------------------------------------
    | Progetti: rotte senza {project}
    |----------------------------------------------------------------------
    */
    Route::get('/projects', [ProjectController::class, 'index'])
        ->middleware('role:staff')
        ->name('projects.index');
    Route::get('/projects/create', [ProjectController::class, 'create'])
        ->middleware('role:write')
        ->name('projects.create');
    Route::post('/projects', [ProjectController::class, 'store'])
        ->middleware('role:write')
        ->name('projects.store');
    Route::get('/drive/browse', [ProjectController::class, 'browseDrive'])
        ->middleware('role:write')
        ->name('drive.browse');

    Route::get('/google-workspace/connect', [GoogleWorkspaceController::class, 'connect'])
        ->middleware('role:write')
        ->name('google-workspace.connect');
    Route::get('/google-workspace/callback', [GoogleWorkspaceController::class, 'callback'])
        ->middleware('role:write')
        ->name('google-workspace.callback');
    Route::post('/google-workspace/disconnect', [GoogleWorkspaceController::class, 'disconnect'])
        ->middleware('role:write')
        ->name('google-workspace.disconnect');

    /*
    |======================================================================
    | Rotte con {project}: visibilità verificata da `resource.access`
    |======================================================================
    | scopeBindings() garantisce che i modelli figli ({actionPlan},
    | {techCensus}, {orgChart}, ...) appartengano davvero al progetto
    | indicato nell'URL.
    */
    Route::middleware('resource.access')->scopeBindings()->group(function () {

        /* ---------------- Lettura: tutto lo staff ---------------- */
        Route::middleware('role:staff')->group(function () {
            Route::get('/projects/{project}', [ProjectController::class, 'show'])
                ->name('projects.show');
            Route::get('/projects/{project}/actions-board', [ProjectController::class, 'actionsBoard'])
                ->name('projects.actions-board');
            Route::post('/projects/{project}/actions-board/preset', [ProjectController::class, 'saveActionsBoardPreset'])
                ->name('projects.actions-board.preset.save');
            Route::get('/projects/{project}/actions-board/preset', [ProjectController::class, 'applyActionsBoardPreset'])
                ->name('projects.actions-board.preset.apply');

            Route::get('/projects/{project}/ascolto', [SurveyController::class, 'show'])
                ->name('projects.ascolto');

            Route::get('/projects/{project}/tech-census', [TechCensusController::class, 'index'])
                ->name('projects.tech-census.index');
            Route::get('/projects/{project}/tech-census/{techCensus}/quote', [TechCensusController::class, 'downloadQuote'])
                ->name('projects.tech-census.quote.download');
            Route::get('/projects/{project}/tech-census/{techCensus}/quote/preview', [TechCensusController::class, 'previewQuote'])
                ->name('projects.tech-census.quote.preview');
            Route::get('/projects/{project}/tech-census/export-pdf', [TechCensusController::class, 'exportPdf'])
                ->middleware('throttle:60,1')
                ->name('projects.tech-census.export-pdf');

            Route::get('/projects/{project}/processes', [ProcessController::class, 'index'])
                ->name('projects.processes.index');
            Route::get('/projects/{project}/processes/org-chart/{orgChart}/preview', [ProcessController::class, 'previewOrgChart'])
                ->name('projects.processes.org-chart.preview');
            Route::get('/projects/{project}/processes/org-chart/{orgChart}/redrawn-preview', [ProcessController::class, 'previewRedrawnOrgChart'])
                ->name('projects.processes.org-chart.preview-redrawn');
            Route::get('/projects/{project}/processes/org-chart/{orgChart}/export-pdf', [ProcessController::class, 'exportGeneratedOrgChartPdf'])
                ->middleware('throttle:60,1')
                ->name('projects.processes.org-chart.export-pdf');
            Route::get('/projects/{project}/processes/org-chart/{orgChart}/export-xlsx', [ProcessController::class, 'exportGeneratedOrgChartXlsx'])
                ->middleware('throttle:60,1')
                ->name('projects.processes.org-chart.export-xlsx');
            Route::get('/projects/{project}/processes/export-word', [ProcessController::class, 'exportWord'])
                ->middleware('throttle:60,1')
                ->name('projects.processes.export-word');
            Route::get('/projects/{project}/processes/export-pdf', [ProcessController::class, 'exportPdf'])
                ->middleware('throttle:60,1')
                ->name('projects.processes.export-pdf');
            Route::get('/projects/{project}/processes/validation-export/pdf', [ProcessController::class, 'exportValidationPdf'])
                ->middleware('throttle:60,1')
                ->name('projects.processes.validation-export.pdf');
            Route::get('/projects/{project}/processes/validation-export/word', [ProcessController::class, 'exportValidationWord'])
                ->middleware('throttle:60,1')
                ->name('projects.processes.validation-export.word');
            Route::get('/projects/{project}/processes/validation-export/bundle', [ProcessController::class, 'exportValidationBundle'])
                ->middleware('throttle:60,1')
                ->name('projects.processes.validation-export.bundle');

            Route::get('/projects/{project}/interventions', [InterventionController::class, 'index'])
                ->name('projects.interventions.index');
            Route::post('/projects/{project}/interventions/export-pdf', [InterventionController::class, 'exportPdf'])
                ->middleware('throttle:60,1')
                ->name('projects.interventions.export-pdf');

            Route::get('/projects/{project}/compliance', [ComplianceController::class, 'index'])
                ->name('projects.compliance.index');
        });

        /* ---------------- Scrittura: admin ed editor ---------------- */
        Route::middleware('role:write')->group(function () {
            Route::get('/projects/{project}/edit', [ProjectController::class, 'edit'])
                ->name('projects.edit');
            Route::patch('/projects/{project}', [ProjectController::class, 'update'])
                ->name('projects.update');
            Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])
                ->name('projects.destroy');

            /*
            | Ore lavorate.
            |
            | La tabella esisteva e veniva solo letta per il totale ore in
            | dashboard: non c'era modo di registrarle. Serve per rendere
            | confrontabile `action_plans.planned_days` con il consuntivo —
            | senza ore registrate, «quante giornate avevamo pianificato e
            | quante ne abbiamo consumate» risponderebbe sempre zero.
            |
            | `{timeEntry}` sta sotto `scopeBindings()`: la registrazione deve
            | appartenere alla commessa dell'URL, e la relazione
            | Project::timeEntries() e' quella che lo garantisce.
            */
            Route::post('/projects/{project}/ore', [TimeEntryController::class, 'store'])
                ->name('projects.time-entries.store');
            Route::patch('/projects/{project}/ore/{timeEntry}', [TimeEntryController::class, 'update'])
                ->name('projects.time-entries.update');
            Route::delete('/projects/{project}/ore/{timeEntry}', [TimeEntryController::class, 'destroy'])
                ->name('projects.time-entries.destroy');

            Route::post('/projects/{project}/actions-board/actions', [ProjectController::class, 'storeAction'])
                ->name('projects.actions-board.actions.store');
            Route::patch('/projects/{project}/actions-board/actions/{actionPlan}', [ProjectController::class, 'updateAction'])
                ->name('projects.actions-board.actions.update');
            Route::delete('/projects/{project}/actions-board/actions/{actionPlan}', [ProjectController::class, 'destroyAction'])
                ->name('projects.actions-board.actions.destroy');
            Route::post('/projects/{project}/actions-board/actions/bulk-update', [ProjectController::class, 'bulkUpdateActions'])
                ->name('projects.actions-board.actions.bulk-update');

            Route::post('/projects/{project}/send-update-email', [ProjectController::class, 'sendUpdateEmail'])
                ->name('projects.send-update-email');

            Route::post('/projects/{project}/contract-plan/upload', [ProjectController::class, 'uploadContractPlan'])
                ->middleware('throttle:30,1')
                ->name('projects.contract-plan.upload');
            Route::delete('/projects/{project}/contract-plan/{contractUpload}', [ProjectController::class, 'deleteContractUpload'])
                ->name('projects.contract-plan.destroy');
            Route::post('/projects/{project}/contract-plan/{contractUpload}/suggestions', [ProjectController::class, 'generateContractSuggestions'])
                ->middleware('throttle:30,1')
                ->name('projects.contract-plan.suggestions');

            Route::post('/projects/{project}/grant-practice/analyze', [ProjectController::class, 'analyzeClosedPractice'])
                ->middleware('throttle:30,1')
                ->name('projects.grant-practice.analyze');
            Route::post('/projects/{project}/grant-checklists', [ProjectController::class, 'storeGrantChecklist'])
                ->name('projects.grant-checklists.store');
            Route::patch('/projects/{project}/grant-checklists/{checklist}', [ProjectController::class, 'updateGrantChecklist'])
                ->name('projects.grant-checklists.update');
            Route::delete('/projects/{project}/grant-checklists/{checklist}', [ProjectController::class, 'deleteGrantChecklist'])
                ->name('projects.grant-checklists.destroy');
            Route::post('/projects/{project}/grant-checklists/{checklist}/upload-drive', [ProjectController::class, 'uploadGrantChecklistFile'])
                ->name('projects.grant-checklists.upload-drive');

            Route::post('/projects/{project}/survey', [SurveyController::class, 'store'])
                ->name('projects.survey.store');
            Route::post('/projects/{project}/survey/assist', [SurveyController::class, 'assistCompilation'])
                ->middleware('throttle:30,1')
                ->name('projects.survey.assist');
            Route::post('/projects/{project}/survey/finalize', [SurveyController::class, 'finalize'])
                ->name('projects.survey.finalize');

            Route::post('/projects/{project}/tech-census', [TechCensusController::class, 'store'])
                ->name('projects.tech-census.store');
            Route::post('/projects/{project}/tech-census/{techCensus}', [TechCensusController::class, 'update'])
                ->name('projects.tech-census.update');

            Route::post('/projects/{project}/digital-channels', [DigitalChannelController::class, 'store'])
                ->name('projects.digital-channels.store');
            Route::post('/projects/{project}/digital-channels/{digitalChannel}', [DigitalChannelController::class, 'update'])
                ->name('projects.digital-channels.update');

            Route::post('/projects/{project}/processes', [ProcessController::class, 'store'])
                ->name('projects.processes.store');
            // Deve precedere /processes/{process}: altrimenti PATCH su
            // coding-convention finisce nel binding del modello e dà 404.
            Route::match(['post', 'patch'], '/projects/{project}/processes/coding-convention', [ProcessController::class, 'updateCodingConvention'])
                ->name('projects.processes.coding-convention.update');
            Route::patch('/projects/{project}/processes/{process}', [ProcessController::class, 'update'])
                ->name('projects.processes.update');
            Route::post('/projects/{project}/processes/org-chart', [ProcessController::class, 'uploadOrgChart'])
                ->name('projects.processes.org-chart.upload');
            Route::post('/projects/{project}/processes/org-chart/generate', [ProcessController::class, 'generateOrgChartFromData'])
                ->middleware('throttle:30,1')
                ->name('projects.processes.org-chart.generate');
            Route::post('/projects/{project}/processes/org-chart/generate-holding', [ProcessController::class, 'generateHoldingOrgChart'])
                ->middleware('throttle:30,1')
                ->name('projects.processes.org-chart.generate-holding');
            Route::post('/projects/{project}/processes/org-chart/{orgChart}/retry-redrawn', [ProcessController::class, 'retryRedrawnOrgChart'])
                ->middleware('throttle:30,1')
                ->name('projects.processes.org-chart.retry-redrawn');
            Route::delete('/projects/{project}/processes/org-chart/{orgChart}', [ProcessController::class, 'deleteOrgChart'])
                ->name('projects.processes.org-chart.delete');
            Route::patch('/projects/{project}/processes/org-chart/{orgChart}/redrawn', [ProcessController::class, 'updateRedrawnOrgChart'])
                ->name('projects.processes.org-chart.redrawn.update');
            Route::post('/projects/{project}/processes/org-chart/suggest-owner', [ProcessController::class, 'suggestOwnerFromOrgChart'])
                ->middleware('throttle:30,1')
                ->name('projects.processes.org-chart.suggest-owner');
            Route::post('/projects/{project}/processes/operators', [ProcessController::class, 'storeOperator'])
                ->name('projects.processes.operators.store');
            Route::patch('/projects/{project}/processes/operators/{operator}', [ProcessController::class, 'updateOperator'])
                ->name('projects.processes.operators.update');
            Route::delete('/projects/{project}/processes/operators/{operator}', [ProcessController::class, 'deleteOperator'])
                ->name('projects.processes.operators.delete');
            Route::post('/projects/{project}/processes/assist', [ProcessController::class, 'assistCompilation'])
                ->middleware('throttle:30,1')
                ->name('projects.processes.assist');

            Route::post('/projects/{project}/interventions/generate', [InterventionController::class, 'generate'])
                ->middleware('throttle:30,1')
                ->name('projects.interventions.generate');
            Route::post('/projects/{project}/interventions/import-master', [InterventionController::class, 'importMaster'])
                ->name('projects.interventions.import-master');
            Route::post('/projects/{project}/interventions', [InterventionController::class, 'store'])
                ->name('projects.interventions.store');
            Route::patch('/projects/{project}/interventions/{intervention}', [InterventionController::class, 'update'])
                ->name('projects.interventions.update');
            Route::delete('/projects/{project}/interventions/{intervention}', [InterventionController::class, 'destroy'])
                ->name('projects.interventions.destroy');
            Route::post('/projects/{project}/interventions/reorder', [InterventionController::class, 'reorder'])
                ->name('projects.interventions.reorder');

            Route::post('/projects/{project}/compliance', [ComplianceController::class, 'store'])
                ->name('projects.compliance.store');
            Route::post('/projects/{project}/compliance/auto-ingest-visura', [ComplianceController::class, 'autoIngestFromDrive'])
                ->middleware('throttle:30,1')
                ->name('projects.compliance.auto-ingest-visura');
        });
    });
});

require __DIR__.'/auth.php';
