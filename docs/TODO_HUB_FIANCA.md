# TODO — Provisioning utenti dall'hub FIANCA

Stato: **l'accesso dall'hub è scritto (29/11/2026) e spento in produzione**:
vedi [HUB_IDENTITA.md](HUB_IDENTITA.md). Quello che segue descrive come
funziona con l'interruttore spento e com'era stato predisposto il codice.

> **L'altro innesto sull'hub è la fatturazione.** L'hub ha già il suo sistema
> fino all'emissione della fattura, e i mandati vanno fatturati con quello: la
> cucitura (`InvoicingGateway`, `fianca:billing-handoff`) e le quattro domande
> aperte stanno in [ISTRUTTORIA.md](ISTRUTTORIA.md) §3. I due innesti
> condividono un pezzo: `clients.external_ref`, l'identificativo del cliente
> nell'hub, serve a entrambi e non esiste ancora.

## Com'è oggi

La registrazione pubblica è disattivata (`config('fianca.registration_enabled')`,
default `false`: le rotte `register` non vengono nemmeno dichiarate e `/register`
risponde 404).

Gli utenti nascono in due modi, e **solo** in questi due:

1. **Staff** — l'admin li crea da `UserController` (pannello Utenti) **senza
   password**: dal 29/11/2026 l'utente riceve un link (broker
   `account_setup`, tabella `account_setup_tokens`, 72 ore) e la sceglie da
   solo. L'admin non imposta mai la password di qualcun altro: al massimo
   rimanda il link (`users.password-link`).
2. **Clienti** — ricevono un invito via email: link firmato
   (`URL::temporarySignedRoute`) con scadenza configurabile
   (`fianca.invitations.expires_hours`, default 72 ore) e monouso. In
   `user_invitations` finisce solo l'hash SHA-256 del token; il valore in
   chiaro esiste unicamente nel link.

Entrambe le vie passano da **un solo punto**:

    App\Services\Users\UserProvisioningService

- `createUser()` / `updateUser()` — creazione e modifica diretta
- `invite()` / `acceptInvitation()` / `revoke()` — ciclo dell'invito
- `syncAssignedClients()` — assegnazione dei clienti a editor e viewer

I controller non istanziano `User` e non chiamano `Hash::make()`: delegano
sempre al service.

## Cosa servirà per l'hub

Quando FIANCA avrà un hub con identità centralizzata, l'intervento previsto è:

1. Estrarre da `UserProvisioningService` un'interfaccia
   (`UserProvisioningContract`) con i metodi già presenti.
2. Aggiungere un'implementazione `HubUserProvisioningService` che, invece di
   creare la password localmente, risolva l'utente contro l'hub (SSO
   OpenID Connect / SAML, oppure provisioning SCIM).
3. Legare l'implementazione nel container in base a una nuova configurazione
   (es. `fianca.identity.provider` = `local` | `hub`).
4. Disattivare le rotte di invito quando il provider è `hub`, come già si fa
   con la registrazione.

Punti a cui fare attenzione nel passaggio:

- **Ruoli**: `users.role` è nullo per default e un utente senza ruolo non
  accede a nulla (`EnsureUserIsActivated`). Un provisioning esterno che crea
  utenti senza ruolo li lascia correttamente in attesa di abilitazione: è il
  comportamento desiderato, non un errore.
- **Assegnazioni clienti**: `client_user_assignments` resta locale. L'hub può
  dire *chi è* una persona, non *su quali clienti dello studio* lavora.
- **Multi-studio**: `fianca.tenancy_enforced` e la colonna `tenant_id` sono
  già pronti (vedi `App\Models\Concerns\BelongsToTenant`). L'identificativo
  esterno del cliente per l'hub è previsto come `clients.external_ref`
  (ancora da aggiungere, vedi Fase 3.11).
- **must_change_password**: con SSO non ha senso e va ignorato.

## Riferimenti nel codice

| Cosa | Dove |
|---|---|
| Flag registrazione | `config/fianca.php`, `routes/auth.php` |
| Service di provisioning | `app/Services/Users/UserProvisioningService.php` |
| Inviti (modello e tabella) | `app/Models/UserInvitation.php`, migration `2026_11_15_110000` |
| Accettazione invito | `app/Http/Controllers/Auth/InvitationAcceptanceController.php` |
| Gestione inviti (admin) | `app/Http/Controllers/UserInvitationController.php` |
| Cambio password obbligatorio | `app/Http/Middleware/ForcePasswordChange.php` |
| Utente senza ruolo | `app/Http/Middleware/EnsureUserIsActivated.php` |
