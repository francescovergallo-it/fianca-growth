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

## Cosa NON è ancora per studio

Queste cose sono ancora **globali**, e con più studi vanno spostate
(fase successiva):

| Cosa | Dove sta oggi |
|---|---|
| Ragione sociale e carta intestata | `config/owner_company.php` |
| Cartella Google Drive e drive condiviso | `config/services.php` |
| Token Notion e database Notion | `config/services.php` |
| Chiavi AI (Gemini, Vertex) | `config/services.php` |
| Bot Telegram | `config/services.php` |
| Catalogo bandi, tipi di documento, plafond de minimis | tabelle senza `tenant_id` |

L'ultima riga è una scelta, non una dimenticanza: il catalogo dei bandi e i
massimali de minimis sono **gli stessi per tutti gli studi** — sono norme, non
dati di un cliente. Duplicarli per studio significherebbe mantenerli *n* volte
e avere studi che lavorano su versioni diverse della stessa regola.

---

## Come si verifica che tenga

| Test | Cosa presidia |
|---|---|
| `Security/TenantIsolationTest` | Lettura filtrata, 404 (non 403) sull'azienda di un altro studio, superadmin che attraversa, nessun filtro fuori da una richiesta, `runAs` che vincola **e** che si rilascia dopo un'eccezione, timbro dal genitore in contesto di job, utente cliente allineato alla sua azienda, studio sospeso che non entra |
| `Security/TenantIsolationTest::test_ogni_tabella_con_tenant_id_e_coperta_dal_trait` | Enumera i modelli e fallisce se una tabella ha `tenant_id` senza il trait. **È il test che conta nel tempo**: una tabella nuova senza isolamento non si nota, perché con un solo studio non cambia nulla |
| `Security/TenantIsolationTest::test_il_comando_di_controllo_trova_i_tenant_orfani` | Il `--check` trova le righe invisibili |
| `Security/RoleModelTest` | Filtro acceso e spento, timbro automatico |

La suite gira anche su **MariaDB** (`docs/MARIADB.md`), e qui è servito: la
chiave esterna su `users.tenant_id` ha fatto fallire un test che su SQLite
passava, perché creava un utente su uno studio che non esisteva.
