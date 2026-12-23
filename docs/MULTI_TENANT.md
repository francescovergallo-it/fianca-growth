# Multi-tenant: un'installazione, più studi

Serve a vendere la piattaforma a studi diversi tenendo i loro dati separati su
una sola installazione. Uno **studio** (tenant) raccoglie i propri utenti,
aziende, pratiche, documenti e spese; nessuno vede quelli di un altro, tranne
il superamministratore.

---

## Lo stato di partenza, e il bug che nascondeva

La colonna `tenant_id` esisteva già su **ventisette tabelle** e un global scope
dormiva dietro un flag spento. Sembrava fatto. Non lo era, per un motivo
preciso: il tenant dell'utente si **dedueva dall'azienda collegata**
(`users.client_id` → `clients.tenant_id`). Gli utenti dello staff non hanno
un'azienda collegata, quindi quel join restituiva null e **ogni operatore di
ogni studio risultava sul tenant `default`**.

Con il filtro spento non si vedeva. Accendendolo:

- lo staff del secondo studio non avrebbe visto **niente** — pagine vuote,
  senza spiegazione;
- lo staff del primo avrebbe visto **tutto**, compreso il secondo studio.

Oggi il tenant è una colonna su `users`, con chiave esterna verso `tenants`.

## Il filtro è acceso per default

`FIANCA_TENANCY_ENFORCED=true`. Con un solo studio il comportamento è identico
a prima — tutte le righe stanno sullo stesso tenant, quindi il filtro non
esclude nulla — e questo è esattamente il motivo per cui conviene tenerlo
acceso: **un isolamento che si accende il giorno in cui arriva il secondo
studio è un isolamento mai provato in produzione**.

Spegnerlo serve in un caso solo: capire se un dato che non si vede dipende dal
filtro. Non va lasciato spento.

---

## Due meccanismi, non uno

### 1. Il filtro in lettura

Un global scope sui modelli che usano `App\Models\Concerns\BelongsToTenant`.
Tre eccezioni, tutte volute:

| Chi | Cosa vede |
|---|---|
| **superadmin** | tutti gli studi |
| **fuori da una richiesta** (comandi, job) | tutti gli studi: nessun filtro |
| tutti gli altri | solo il proprio studio |

La seconda riga è la scelta meno ovvia. Il digest notturno, il ricalcolo degli
avvisi e il matcher delle opportunità devono attraversare tutti gli studi.
L'alternativa — filtrare sul tenant di default quando non c'è un utente — farebbe
**sparire in silenzio** i dati di tutti gli altri studi da ogni comando
pianificato, e un comando che gira senza errori su metà dei dati non si nota.

Il prezzo è che un job che *scrive* deve sapere di chi sono i dati. Ci pensano
il timbro dal genitore (sotto) e `TenantContext::runAs()`.

### 2. Il timbro in scrittura

Conta quanto il filtro: **un filtro corretto su righe timbrate male non isola
niente**. La riga dello studio 2 archiviata come `default` sparisce per il suo
proprietario e compare a chi non c'entra.

Da dove arriva il `tenant_id` di una riga nuova, in ordine:

1. passato a mano — vince sempre, ed è la via dei job che sanno di chi sono i
   dati;
2. **dal genitore**: `client_id`, `grant_application_id`, `project_id`,
   `assistant_conversation_id`, `user_id`;
3. il tenant della richiesta corrente;
4. il tenant di default.

Il punto 2 è quello che salva i job in coda, dove non c'è nessun utente
autenticato da cui dedurre lo studio: il documento di un cliente dello studio 2
resta dello studio 2 anche se lo crea il worker alle tre di notte. Senza, ogni
riga creata fuori da una richiesta web finirebbe su `default`, e il danno si
vedrebbe mesi dopo come «mancano dei documenti» — sul cliente di un altro
studio.

---

## `TenantContext`

Un **singleton**, e non è un dettaglio: tiene la risoluzione in cache e il
contesto forzato da `runAs()`. Con un binding normale ogni
`app(TenantContext::class)` restituirebbe un'istanza nuova, e il `runAs()`
impostato su una non sarebbe visto dal global scope che interroga un'altra —
le query dentro il blocco non sarebbero vincolate allo studio richiesto **pur
sembrando di esserlo**.

```php
app(TenantContext::class)->runAs('studio-rossi', function () {
    // qui dentro ogni query e ogni scrittura sono dello studio indicato,
    // superadmin compreso
});
```

Il ripristino è in un `finally`: un'eccezione dentro il blocco lascerebbe
altrimenti il contesto forzato acceso per tutto il resto del processo, e in un
worker di coda questo significa i job successivi scritti sullo studio
sbagliato.

Per leggere senza filtro, da un comando di manutenzione:

```php
Client::withoutTenancy()->get();
```

---

## Il superamministratore

Unico ruolo che attraversa gli studi, e per questo è assegnabile **solo da un
altro superadmin** (vedi `docs/RUOLI_E_PERMESSI.md`). Il primo si nomina da
riga di comando:

```bash
php artisan fianca:promote-superadmin capo@example.it
```

Nel pannello Utenti, al superadmin compare la colonna **Studio**: senza, due
«Mario Rossi» di due studi diversi sarebbero indistinguibili e la modifica
finirebbe sulla persona sbagliata.

---

## Gli studi

```bash
php artisan fianca:tenants                        # elenco, con utenti e aziende
php artisan fianca:tenants --create="Studio Rossi"
php artisan fianca:tenants --suspend=studio-rossi
php artisan fianca:tenants --activate=studio-rossi
php artisan fianca:tenants --check                # integrità
```

Da riga di comando e non da interfaccia perché creare uno studio è un atto
commerciale, non operativo, e finché sono pochi la pagina si aprirebbe una
volta l'anno.

### Sospendere invece di cancellare

`tenants.is_active = false` chiude l'accesso e **lascia i dati**. Sospendere un
abbonamento cancellando gli utenti distruggerebbe proprio la traccia di chi ha
fatto cosa, che un domani può servire a entrambe le parti.

`EnsureTenantIsActive` fa **logout** invece di mostrare un errore a ogni
pagina: una sessione aperta che rimbalza su ogni richiesta lascia l'utente a
chiedersi se è dentro o fuori. Il superadmin è escluso dal controllo,
altrimenti riattivare uno studio richiederebbe un accesso al database.

### Il controllo di integrità

La chiave esterna sta **solo su `users`**. Un vincolo su tutte e ventisette le
tabelle avrebbe migliorato l'integrità e reso la migrazione molto più rischiosa
da annullare; su `users` conta più che altrove, perché un utente con un tenant
inesistente non vedrebbe niente senza che il motivo compaia da nessuna parte.

Per le altre ventisei c'è `--check`: una riga con un `tenant_id` che non
corrisponde a nessuno studio **scompare senza errori** — il filtro non la trova
e nessuno la cerca. Vale la pena lanciarlo dopo ogni import massivo.

---

## La configurazione per studio

`app_settings` ha una colonna `tenant_id`. Una riga appartiene a uno studio,
oppure alla **piattaforma** — `'*'`, la riserva valida per tutti. Precedenza
dal più specifico: **studio → piattaforma → `.env`**.

`'*'` e non NULL, per una ragione che si vede solo su MariaDB: un indice unico
accetta più NULL, quindi `(NULL, 'mail.host')` potrebbe esistere in due copie e
il valore in vigore sarebbe deciso dal caso.

### Chi può cambiare cosa

| Scope | Gruppi | Chi li modifica |
|---|---|---|
| **studio** | Studio (ragione sociale, indirizzo, P.IVA, PEC, Drive condiviso), Posta elettronica, Notion | l'amministratore dello studio |
| **piattaforma** | Chiavi AI (Claude, Gemini), comportamento AI, regole di accesso | solo il superadmin |

Le chiavi AI restano di piattaforma perché **le paghiamo noi**: un consumo per
studio è una decisione commerciale, non una casella di configurazione.
**[CHIEDERE]** se un domani uno studio deve poter portare la propria chiave,
basta spostare il gruppo di scope — non cambia altro.

Lo scope si dichiara **per gruppo** in `SettingsRegistry::definitions()`, non
voce per voce: venti costruttori con `scope:` in mezzo agli altri argomenti
nasconderebbero la decisione che conta. Il default di `SettingDefinition` è
`SCOPE_PLATFORM`: un'impostazione nuova nasce riservata e se serve si apre. Il
contrario — nascere modificabile da ogni studio e accorgersene dopo — non si
nota, perché l'errore consiste nel fatto che qualcuno ha potuto cambiare
qualcosa.

Al salvataggio il controllo è **lato server**: una voce di piattaforma inviata
da un amministratore di studio riceve 403 e non viene scartata in silenzio. I
campi non vengono nemmeno disegnati per lui — nascosti, non in sola lettura:
una chiave API con un campo grigio accanto invita a chiedere perché non si
possa toccare.

### L'interruttore del multi-tenant non è più nel pannello

`access.tenancy_enforced` era modificabile dall'Area Configurazioni. Con
l'isolamento acceso quella casella è una porta: un amministratore — di uno
studio qualsiasi — la spegne e vede tutti gli altri. Ora si cambia solo da
`.env`, cioè da chi ha accesso al server.

### Nei comandi pianificati

Un comando notturno gira senza utente, quindi con la configurazione di
piattaforma. Per le integrazioni per studio è un guasto silenzioso: la
sincronizzazione dello studio B passerebbe dal token Notion di un altro, e le
pagine finirebbero nello spazio di lavoro sbagliato **senza che nessuna
chiamata fallisca**.

Per questo i comandi che dipendono da un'integrazione o inviano email girano
una volta **per ogni studio attivo**, con il trait
`App\Console\Commands\Concerns\RunsPerTenant`:

| Comando | Cosa userebbe sbagliato, senza |
|---|---|
| `fianca:import-notion`, `fianca:sync-notion` | il token Notion di un altro studio |
| `fianca:send-client-digest`, `fianca:send-alert-digest`, `fianca:send-plan-variance-digest` | il mittente SMTP di un altro studio |
| `fianca:sync-visure` | il Drive di un altro studio |

Dentro `TenantRuntime::forTenant()` cambiano due cose insieme: la
configurazione diventa quella dello studio, e il filtro sui dati si restringe
al suo. Il corpo del comando non ne sa niente — continua a interrogare i suoi
modelli e vede soltanto quelli giusti. Gli studi **sospesi** si saltano: non
devono ricevere email mentre l'accesso è chiuso.

L'esito è il peggiore fra quelli dei singoli studi: un errore sul token di uno
non lascia gli altri senza riepilogo, ma non viene nemmeno nascosto.

## Cosa resta globale, e perché

| Cosa | Dove sta | Perché |
|---|---|---|
| Chiavi AI (Claude, Gemini, Vertex) | piattaforma | le paghiamo noi |
| Bot Telegram | `config/services.php` | un bot solo, con i canali per utente |
| Tipi di documento, voci di spesa, plafond de minimis | tabelle senza `tenant_id` | **sono norme, non dati di un cliente** |
| Norme della pagina Conformità | `normative_references` con `tenant_id` `'*'` | le leggi e gli standard sono uguali per tutti |
| Avvisi del radar | `radar_items` | gli avvisi pubblici sono uguali per tutti |
| Credenziali del service account Google | file fuori dal repository | una sola identità della piattaforma; ogni studio condivide con lei il proprio Drive |

La terza riga è una scelta, non una dimenticanza: i massimali de minimis sono
gli stessi per tutti gli studi.

**Le norme aggiunte a mano** in Conformità restano allo studio che le scrive:
stessa tabella, con il suo `tenant_id`. Si leggono con
`NormativeReference::availableTo()`, passando lo studio della commessa. L'elenco
comune sta in `database/seeders/data/norme_conformita.json` e si carica con
`php artisan db:seed --class=NormativeReferenceSeeder --force`.

**Il catalogo dei bandi non è più qui** (decisione del 22/12/2026): ogni studio
ha il suo, con `grant_programs.tenant_id`. Capitoli, regole, requisiti,
ammissibilità e tolleranze di un bando non hanno uno studio proprio: si leggono
passando dal bando (`whereHas('program')`), che è filtrato. Per validare l'id di
un bando si usa `App\Rules\InOwnCatalogue`: `exists:grant_programs,id`
interroga la tabella e salta il filtro. I comandi notturni attraversano gli
studi: confrontano il cliente solo con i bandi del suo studio.

Lo stesso avviso del radar si può mettere a catalogo in ogni studio: fa fede
`grant_programs.radar_item_id`, non lo stato dell'avviso. **Resta comune lo
scarto**: un avviso scartato da uno studio sparisce dalla coda di tutti, con il
motivo scritto. Va separato prima di aprire l'accesso a un secondo studio.

---

## Come si verifica che tenga

| Test | Cosa presidia |
|---|---|
| `Security/TenantIsolationTest` | Lettura filtrata, 404 (non 403) sull'azienda di un altro studio, superadmin che attraversa, nessun filtro fuori da una richiesta, `runAs` che vincola **e** che si rilascia dopo un'eccezione, timbro dal genitore in contesto di job, utente cliente allineato alla sua azienda, studio sospeso che non entra |
| `Security/TenantIsolationTest::test_ogni_tabella_con_tenant_id_e_coperta_dal_trait` | Enumera i modelli e fallisce se una tabella ha `tenant_id` senza il trait. **È il test che conta nel tempo**: una tabella nuova senza isolamento non si nota, perché con un solo studio non cambia nulla |
| `Security/TenantIsolationTest::test_il_comando_di_controllo_trova_i_tenant_orfani` | Il `--check` trova le righe invisibili |
| `Security/RoleModelTest` | Filtro acceso e spento, timbro automatico |
| `Security/TenantSettingsTest` | Dove finisce una voce salvata, due studi con valori diversi, riserva di piattaforma, **la configurazione a runtime che segue lo studio e che torna indietro uscendo**, 403 sulle voci di piattaforma per un admin di studio, ripristino che non tocca la riserva comune |

La suite gira anche su **MariaDB** (`docs/MARIADB.md`), e qui è servito: la
chiave esterna su `users.tenant_id` ha fatto fallire un test che su SQLite
passava, perché creava un utente su uno studio che non esisteva.

## Il bug che il test con `forget()` non vedeva

Vale la pena scriverlo, perché è il tipo di errore che questo documento esiste
per prevenire.

`TenantContext` metteva in cache anche il risultato «nessun utente
autenticato». La configurazione per studio viene riversata **all'avvio
dell'applicazione**, cioè prima che la richiesta risolva l'autenticazione: a
quel punto non c'è nessun utente, e quel null finiva in cache. Per tutto il
resto della richiesta il tenant corrente restava null — e con tenant null il
filtro **non si applica**.

Risultato: isolamento spento su ogni richiesta web. I test non lo vedevano
perché azzeravano il contesto a mano (`forget()`) prima di autenticarsi, cioè
nell'ordine sbagliato rispetto alla realtà.

Ora «nessun utente» non si mette in cache, e c'è un test che riproduce
l'ordine vero: applica le impostazioni, **poi** autentica, e verifica che il
filtro regga.
