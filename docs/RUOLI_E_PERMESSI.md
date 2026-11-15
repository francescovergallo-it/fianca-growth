# Ruoli e permessi

## I quattro ruoli

| Ruolo | Visibilità | Cosa può fare |
|---|---|---|
| `admin` | **Tutti** i clienti | Tutto. Gestione utenti e ruoli, assegnazioni, Area Configurazioni, registro azioni, export massivi. |
| `editor` | Solo i clienti **assegnati** | Crea e modifica clienti, commesse e dati operativi sui clienti assegnati. Avvia elaborazioni AI. Export singoli e massivi. |
| `viewer` | Solo i clienti **assegnati** | Sola lettura. Export della singola commessa sì, export aggregati di dashboard **no**. |
| `client` | Solo la **propria** azienda | Soltanto l'Area Cliente (`/area-cliente`). Non entra in nessuna pagina interna. Non avvia mai elaborazioni AI. |
| *(nessun ruolo)* | Nessuna | Niente: resta sulla pagina "Account in attesa di abilitazione". |

Il default di `users.role` è **NULL**: un utente creato senza ruolo esplicito
non accede a nulla finché un admin non lo abilita. Non è una svista, è il
comportamento voluto (`App\Http\Middleware\EnsureUserIsActivated`).

### Sotto-ruolo cliente (predisposizione)

`users.client_sub_role` può valere `client_owner` o `client_member`. La
colonna esiste e le policy la prevedono, ma **in questa fase tutti gli utenti
cliente sono equivalenti**. L'invito dei colleghi da parte del
`client_owner` si attiverà con l'Area Cliente (Fase 4).

## Come si decide la visibilità

Un solo punto, usato da liste, dashboard, export e select dei form:

```php
Project::query()->visibleTo($request->user())
Client::query()->visibleTo($request->user())
```

| Ruolo | Risultato di `visibleClientIds()` |
|---|---|
| `admin` | `null` = nessun limite |
| `editor`, `viewer` | gli ID in `client_user_assignments` |
| `client` | `[users.client_id]` |
| senza ruolo | `[]` = nessuno |

## Matrice ruolo × azione

Legenda: ● consentito · ○ solo sui clienti assegnati · ✗ negato

| Azione | admin | editor | viewer | client |
|---|:--:|:--:|:--:|:--:|
| **Dashboard** | | | | |
| Vedere la dashboard | ● | ○ | ○ | ✗ |
| Salvare preset filtri | ● | ● | ● | ✗ |
| Export CSV/XLSX dashboard | ● | ● | ✗ | ✗ |
| **Clienti** | | | | |
| Elenco clienti | ● | ○ | ○ | ✗ |
| Scheda cliente | ● | ○ | ○ | ✗ |
| Creare cliente | ● | ● | ✗ | ✗ |
| Modificare / eliminare cliente | ● | ○ | ✗ | ✗ |
| Registrare il consenso AI | ● | ○ | ✗ | ✗ |
| **Commesse** | | | | |
| Elenco e scheda commessa | ● | ○ | ○ | ✗ |
| Creare / modificare / eliminare | ● | ○ | ✗ | ✗ |
| Board azioni (lettura) | ● | ○ | ○ | ✗ |
| Board azioni (modifica) | ● | ○ | ✗ | ✗ |
| Ascolto, censimento, processi, interventi, compliance (lettura) | ● | ○ | ○ | ✗ |
| Gli stessi in scrittura | ● | ○ | ✗ | ✗ |
| Export PDF/Word di una commessa | ● | ○ | ○ | ✗ |
| Inviare email al cliente | ● | ○ | ✗ | ✗ |
| Avviare elaborazioni AI | ● | ○ | ✗ | ✗ |
| **Area Cliente** | | | | |
| `/area-cliente` | ✗ | ✗ | ✗ | ● |
| **Amministrazione** | | | | |
| Gestione utenti e ruoli | ● | ✗ | ✗ | ✗ |
| Assegnare clienti a editor/viewer | ● | ✗ | ✗ | ✗ |
| Inviti (invio, rinvio, annullamento) | ● | ✗ | ✗ | ✗ |
| Area Configurazioni | ● | ✗ | ✗ | ✗ |
| Registro azioni | ● | ✗ | ✗ | ✗ |
| **Profilo** | | | | |
| Modificare il proprio profilo e password | ● | ● | ● | ● |

Nota sul viewer: l'export della singola commessa è ammesso, quello aggregato
di dashboard no. È una scelta del committente, codificata nelle due abilità
distinte `export` e `exportBulk` di `ProjectPolicy` e `ClientPolicy`.

## Dove sono scritti i permessi

| Livello | File | Ruolo |
|---|---|---|
| Ruoli e capacità | `app/Enums/UserRole.php` | Unica fonte di etichette, `canWrite()`, `isScopedToAssignments()` |
| Visibilità | `Project::visibleTo()`, `Client::visibleTo()` | Filtro delle query |
| Autorizzazione | `app/Policies/*` | Negazione di default; l'admin passa da `Gate::before` |
| Accesso alla risorsa nell'URL | `app/Http/Middleware/EnsureProjectAccess.php` (alias `resource.access`) | Su **tutte** le rotte con `{project}` o `{client}` |
| Lettura vs scrittura | `app/Http/Middleware/EnsureUserRole.php` (alias `role`) | Gruppi di rotte in `routes/web.php` |
| Validazione degli ID | `app/Http/Requests/Concerns/AuthorizesProjectWrite.php` | Un ID di cliente non visibile viene rifiutato in validazione |
| Utente non abilitato | `EnsureUserIsActivated` | Senza ruolo non si naviga |
| Cambio password obbligatorio | `ForcePasswordChange` | `must_change_password` |

Le policy **negano per default**: un'abilità non prevista è vietata, non
permessa. L'admin è abilitato in un unico punto (`Gate::before`).

## Aggiungere una rotta su una commessa

Va dentro il gruppo `resource.access` di `routes/web.php`, nel sotto-gruppo
giusto:

```php
Route::middleware('resource.access')->scopeBindings()->group(function () {
    Route::middleware('role:admin,editor,viewer')->group(function () {
        // lettura
    });

    Route::middleware('role:admin,editor')->group(function () {
        // scrittura
    });
});
```

Se la si mette fuori, **il test
`Tests\Feature\Security\RouteCoverageTest` fallisce**: enumera
`Route::getRoutes()` e verifica che ogni rotta con `{project}` o `{client}`
passi da `resource.access`.

`scopeBindings()` garantisce inoltre che i modelli figli appartengano davvero
alla commessa indicata nell'URL: un ID di un'altra commessa dà 404 prima di
entrare nel controller.

## Assegnare i clienti

Pagina **Utenti → Modifica**: per editor e viewer compare l'elenco dei
clienti con le caselle di assegnazione. Senza nessuna selezione l'utente non
vede alcun dato (ed è così che si disabilita di fatto un operatore senza
eliminarlo).

Due comportamenti da conoscere:

- **Un cliente creato da un editor gli viene assegnato subito**, altrimenti
  perderebbe l'accesso a quello che ha appena creato.
- **Cambiando ruolo le assegnazioni vengono rimosse** se il nuovo ruolo non
  le prevede (admin o client), per non lasciarle appese.

## Multi-tenant (predisposizione)

`fianca.tenancy_enforced` (default `false`) accende un global scope che filtra
per `tenant_id` su clienti, commesse, fasi, ore e interazioni AI. Va attivato
solo quando la piattaforma serve più studi. I test coprono entrambi gli stati
del flag.

## Come si verifica che tutto questo tenga

| Test | Cosa presidia |
|---|---|
| `Security/RouteCoverageTest` | Enumera tutte le rotte; isolamento fra due aziende per editor, viewer, utente cliente e utente senza ruolo; fallisce su una rotta nuova non protetta |
| `Security/RoleModelTest` | Enum dei ruoli, visibilità, utente senza ruolo, token Google non esposto, multi-tenant on/off |
| `Security/DashboardVisibilityTest` | Dashboard, export CSV, elenchi e select filtrati |
| `Security/UserProvisioningTest` | Assegnazioni, cambio ruolo, password forzata |
| `Security/UserInvitationTest` | Inviti monouso, scadenza, revoca, manomissione del link |
| `RoleAuthorizationTest` | Matrice ruolo × azione sui casi principali |
