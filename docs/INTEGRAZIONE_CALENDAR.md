# Google Calendar: l'appuntamento di onboarding

> L'evento sul calendario dello studio, creato quando lo studio **conferma**
> un appuntamento di onboarding.

---

## 1. Il feed iCal non basta

Il link che si copia da Google Calendar è di questa forma:

```
https://calendar.google.com/calendar/ical/c_6395…e6350%40group.calendar.google.com/public/basic.ics
                                          └──────────────── id del calendario ────────────────┘
```

Quel `.../public/basic.ics` è un **feed in sola lettura**: serve a *vedere* gli
eventi in un altro programma, non a crearne. Per scrivere serve l'API Calendar,
e l'id del calendario — che dentro quell'URL c'è già (con `%40` al posto di
`@`).

Per questo `GOOGLE_CALENDAR_ID` accetta **entrambe le forme**: l'id ritagliato
o l'URL intero. Pretendere l'id estratto a mano produrrebbe soltanto
configurazioni sbagliate.

---

## 2. Due passaggi che non si possono fare da codice

### 2a. L'API va accesa nel progetto

**Console Google Cloud → API e servizi → Abilita API → Google Calendar API**,
sul progetto del service account.

Un progetto nuovo non ha nessuna API accesa, e un service account
perfettamente autorizzato sul calendario riceve **403** se il servizio è
spento: lo stesso codice di «permesso insufficiente». Con Drive è costato un
giro a vuoto il 19/11/2026, quindi i due casi hanno messaggi diversi e quello
dell'API spenta porta alla console invece che a Calendar.

Dopo l'accensione passa un paio di minuti prima che valga.

### 2b. Il service account va autorizzato sul calendario

In Google Calendar:

1. apri il calendario → **Impostazioni e condivisione**
2. **Condividi con persone specifiche** → aggiungi l'indirizzo del service
   account (campo `client_email` del file delle credenziali)
3. permesso **«Apportare modifiche agli eventi»** — non «Visualizzare tutti i
   dettagli»

Senza questo passaggio l'API risponde **«calendario non trovato»** anche con
l'id giusto. È l'errore che sembra un bug e non lo è, quindi il messaggio della
piattaforma lo dice per esteso invece di riportare «404».

Verifica:

```bash
php artisan tinker
>>> app(App\Services\Calendar\GoogleCalendarService::class)->testConnection();
```

---

## 3. Quando si crea l'evento

**Alla conferma dello studio, non alla proposta del cliente.**

L'appuntamento ha due date, di proposito: `appointment_proposed_at` la propone
il cliente, `appointment_at` la conferma lo studio. Creare l'evento sulla
proposta farebbe comparire sul calendario impegni che **nessuno ha accettato**.

| Azione | Calendario |
| --- | --- |
| il cliente propone una data | niente |
| lo studio conferma | evento creato, id salvato |
| lo studio riconferma a un'altra data | **lo stesso** evento aggiornato |

La riconferma aggiorna invece di creare: due eventi per lo stesso appuntamento
significano che qualcuno si presenta all'ora sbagliata.

### Cosa contiene l'evento

- **titolo**: `Onboarding — <Ragione sociale>`. Il nome dell'azienda nel titolo
  perché è quello che si vede nell'elenco della giornata senza aprire l'evento;
- **descrizione**: referente, telefono, la nota del cliente sulla proposta, e
  il **link alla scheda in FIANCA**. Il calendario non è il posto dove tenere i
  dettagli, è il posto da cui raggiungerli;
- **durata**: `GOOGLE_CALENDAR_APPOINTMENT_MINUTES`, 60 minuti per default. È
  configurabile perché una durata scritta nel codice occuperebbe il calendario
  in modo sbagliato per chiunque lavori con incontri di durata diversa dalla
  nostra.

---

## 4. Gli errori non si propagano

**Un appuntamento confermato in FIANCA resta confermato anche se l'evento non
si crea.** Il dato vero è a database; il calendario è una comodità. Far fallire
la conferma perché Google non risponde significherebbe perdere la cosa che
conta per la cosa che aiuta.

Quando l'evento non si crea, il motivo finisce nei log con il messaggio
tradotto. La conferma non lo mostra all'operatore: non c'è niente che possa
fare in quel momento, e un avviso su un'operazione riuscita insegna a ignorare
gli avvisi.

Senza calendario configurato l'onboarding funziona esattamente come prima. È lo
stato in cui la piattaforma si trova finché nessuno ha condiviso il calendario
col service account.

---

## 5. Nessuna impersonazione

Il service account scrive sul calendario **come sé stesso**, perché gli è stato
condiviso. Impersonare un utente richiederebbe la delega a livello di dominio e
legherebbe gli appuntamenti all'account di una persona — lo stesso problema che
il Drive condiviso risolve (vedi `GO_LIVE.md` §12).

---

## 6. Dove guardare nel codice

| File | Cosa |
| --- | --- |
| `app/Services/Calendar/GoogleCalendarService.php` | unico punto che parla col calendario; estrazione dell'id, costruzione dell'evento, messaggi |
| `app/Services/Grants/OnboardingService.php` | `confirmAppointment()`: crea l'evento e salva l'id |
| `config/services.php` → `google_calendar` | id, credenziali, durata |
| `tests/Feature/Grants/OnboardingCalendarTest.php` | 14 test, nessuna chiamata reale |

### Una nota sui test

Il client di Google usa **Guzzle direttamente**, quindi `Http::fake()` di
Laravel non lo intercetta. I test sostituiscono il client intero con uno che ha
il token già impostato (`usingGoogleClient()`), e intercettano l'HTTP con un
`MockHandler`: così si verifica davvero **cosa viene mandato** — titolo,
durata, link, e se si crea o si aggiorna.

Si sostituisce il client e non solo il trasporto perché l'autenticazione firma
un JWT con la chiave privata del service account: un test che volesse arrivare
all'HTTP dovrebbe generare una chiave RSA vera, e quella generazione dipende
dalla configurazione di OpenSSL della macchina. **Un test che passa o fallisce
secondo la macchina non prova niente.**

Non c'è un test sull'header `Authorization`: lo aggiunge l'SDK di Google con un
proprio middleware, e il token glielo passa il test — l'asserzione proverebbe
che la libreria funziona, non che il nostro codice sia corretto.
