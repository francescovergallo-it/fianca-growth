# Canale Telegram

> Un bot di **sola lettura** che risponde alle domande già coperte
> dall'assistente interno: a che punto è una pratica, quale documento manca,
> cosa scade.

La valutazione che ha portato a questa implementazione, con le alternative
scartate, è in [AGENTE_TELEGRAM.md](AGENTE_TELEGRAM.md).

---

## 1. Il punto della questione

Tutto l'isolamento della piattaforma poggia su `$user`: i dodici strumenti
dell'assistente filtrano su `visibleClientIds()`, e `BaseTool` verifica in
uscita che nessun `client_id` estraneo sia finito nel risultato.

Sul web `$user` arriva dalla sessione, protetta da password e secondo fattore
obbligatorio a ogni accesso. **Su Telegram non c'è sessione**: c'è un
`chat_id`, cioè un numero legato a una SIM, e i messaggi passano in chiaro per
i server di Telegram (le chat dei bot non sono cifrate end-to-end).

Un canale Telegram è quindi, nei fatti, un accesso **a un fattore solo e più
debole** di quello del sito. Senza tenerne conto, l'integrazione disfa il
lavoro del 2FA. Tutto ciò che segue deriva da qui.

---

## 2. Come nasce un collegamento

```
FIANCA Growth (sessione con 2FA)        Telegram
        │                                   │
        │ 1. genera codice monouso          │
        │    (8 caratteri, 10 minuti)       │
        │                                   │
        │ 2. ──── /collega CODICE ────────► │
        │                                   │
        │ 3. verifica, consuma,             │
        │    registra chat_id → user_id     │
        │                                   │
        └──── collegato per 90 giorni ──────┘
```

L'autorizzazione del canale **deriva** da un accesso forte invece di
sostituirlo. Mai «chi scrive al bot è chi dice di essere».

| Scelta | Perché |
| --- | --- |
| codice **hashato** a database | non serve poterlo rileggere, serve poterlo verificare — come i codici di recupero del 2FA |
| **monouso** | un codice riusabile, intercettato una volta, resterebbe una chiave valida a tempo indeterminato |
| **10 minuti** | il tempo di passare dallo schermo al telefono, non di finire in uno screenshot dimenticato |
| alfabeto senza `0/O`, `1/l` | si ridigita su un telefono: un'ambiguità produce tentativi falliti che sembrano un guasto |
| `chat_id` **unico** | due persone sullo stesso telefono non possono condividere un canale, o i dati di una uscirebbero verso l'altra |
| **riconferma a 90 giorni** | chiude i canali dimenticati: un telefono cambiato e non revocato resterebbe un accesso aperto a tempo indeterminato |

---

## 3. Chi può averlo

Tre condizioni, tutte necessarie, verificate **a ogni messaggio** e non solo
al collegamento:

1. ruolo **admin, editor o viewer** — mai un utente cliente;
2. **secondo fattore attivo**;
3. collegamento **confermato e non scaduto**.

**Perché mai gli utenti cliente.** Sarebbe una seconda porta sull'Area Cliente
con autenticazione più debole della prima, e l'Area Cliente è il perimetro su
cui ci sono più difese (allowlist nelle Resource, controllo di fuga a runtime).
Non si indebolisce da un lato.

**Perché il 2FA è un presupposto.** Senza, il canale varrebbe quanto la sola
password, e il secondo fattore diventerebbe aggirabile passando da Telegram.

**Perché si ricontrolla a ogni messaggio.** Un ruolo revocato o un secondo
fattore disattivato devono chiudere il canale **subito**, non alla prossima
riconferma.

---

## 4. Cosa può uscire

Decisione del committente (17/11/2026): **solo percentuali, mai euro.**

| Esce | Non esce |
| --- | --- |
| stato di una pratica, fase, giorni nello stato | importi in euro |
| **percentuali** (spesa rendicontata, avanzamento) | documenti e il loro contenuto |
| scadenze e giorni residui | dati personali di soci o dipendenti |
| nomi dei documenti **mancanti** (dal catalogo) | numeri di fattura, dati di bilancio |
| conteggi, ritardi, avvisi aperti | note interne delle pratiche |
| un link a FIANCA Growth | |

### Dove avviene la rimozione, e perché conta

**Sui dati, prima che il modello li veda** (`ChannelPolicy::scrub()`). Se il
modello non riceve il valore, non può scriverlo — qualunque formattazione gli
si chieda. Un filtro sul testo finale si aggirerebbe con «sessantamila» invece
di «60.000 €».

La pulizia guarda il **nome** della chiave, perché un numero non si distingue
da un altro guardandolo:

- le chiavi `*_amount` / `amounts` si rimuovono sempre;
- dentro i contenitori di denaro (`spend`, `amounts`, `expenses`, `invoices`,
  `costs`) si rimuovono i valori numerici — là `planned` e `spent` sono euro;
- tutto ciò che finisce in `_percent` / `_percentage` **resta**: è il motivo
  per cui il canale è utile;
- `planned_hours` **non** viene toccato. Le ore non sono euro, e la
  distinzione la fa il contenitore e non la parola — senza, il canale perderebbe
  il previsto/effettivo delle ore, che è una delle domande per cui esiste.

Resta un **controllo in uscita** come seconda rete: se la risposta contiene un
segno di valuta (`€`, `EUR`, `euro`), il modello l'ha inventato, e la risposta
viene sostituita con un rimando a FIANCA e il fatto registrato. Il controllo
cerca la valuta e non «un numero grande»: un id di pratica, un anno, un CAP e
una percentuale sono numeri, e bloccare quelli renderebbe il canale
inaffidabile in due messaggi.

La restrizione è in configurazione (`TELEGRAM_HIDE_AMOUNTS`): se la decisione
cambia, non serve toccare il codice.

---

## 5. Solo lettura

Nessun comando cambia uno stato, carica un documento o manda qualcosa a un
cliente. Un messaggio su Telegram non è un'autorizzazione sufficiente per
un'azione che lascia traccia fuori dalla piattaforma.

I comandi esistenti riguardano **il canale stesso**:

| Comando | Cosa fa |
| --- | --- |
| `/collega CODICE` | collega la chat (l'unico eseguibile da una chat non collegata) |
| `/aiuto` | esempi di domande e cosa non esce |
| `/stato` | stato del collegamento e quando riconfermare |
| `/nuovo` | ricomincia la conversazione |
| `/scollega` | chiude il canale |

Tutto il resto è una domanda in italiano. Un comando che non esiste **non
diventa una domanda**: `/fatture` interrogherebbe il modello su una parola
sola, consumando una chiamata per niente.

### La conversazione continua, ma non per sempre

Il bot ricorda le ultime **6 ore** della chat, perché «e su quella pratica?»
non significa niente da solo. Oltre, si ricomincia: una domanda fatta una
settimana dopo non ha niente a che vedere con la precedente, e trascinare quel
contesto peggiora la scelta dello strumento invece di aiutarla.

---

## 6. Il webhook

È l'unica rotta della piattaforma **senza sessione**, quindi l'unica dove
l'autenticazione va costruita a mano.

**Il segreto del webhook è il controllo che tiene in piedi tutto il resto.**
Telegram lo rimanda nell'header `X-Telegram-Bot-Api-Secret-Token` a ogni
chiamata, e il controller lo confronta a tempo costante. Senza, l'endpoint
sarebbe pubblico: chiunque conosca l'URL potrebbe simulare un messaggio
proveniente da un `chat_id` collegato, e l'autorizzazione si basa proprio su
quello.

Un segreto **non configurato** non vale «qualunque segreto»: la rotta risponde
403. Senza questo ramo, dimenticare la variabile in produzione aprirebbe
l'endpoint a tutti — e sembrerebbe funzionare.

La rotta è fuori dalla protezione CSRF (`bootstrap/app.php`): non c'è una
sessione da proteggere, la chiamata non arriva da un browser con un cookie, e
il segreto è un controllo più forte.

**Risponde sempre 200**, tranne sul segreto sbagliato. Su un errore Telegram
ritenta lo stesso aggiornamento con backoff, e una domanda rielaborata è una
chiamata al modello in più ogni volta.

---

## 7. I freni

| Freno | Valore | Perché |
| --- | --- | --- |
| domande al minuto per chat | 6 | una chat rubata non deve poter scaricare il portafoglio a forza di domande |
| domande al giorno per chat | 100 | — |
| tentativi di codice per chat | 5/ora | il bot non deve diventare un oracolo su cui provare codici |
| richieste AI al minuto per utente | da `AiGateway` | il limite che valeva già per il web |
| lunghezza della risposta | 3500 caratteri | Telegram taglia a 4096: si accorcia prima, su un capoverso intero |

---

## 8. Revoca

Tre strade, perché la situazione in cui serve è spesso quella in cui una non
basta:

| Chi | Dove |
| --- | --- |
| l'utente, dal sito | Assistente → Telegram → «Scollega» |
| l'utente, dalla chat | `/scollega` |
| l'admin, per un collega | pannello **Utenti**, colonna «Accessi» → «revoca» |
| chiunque abbia il server | `php artisan fianca:telegram --revoke=email@esempio.it` |

Il comando artisan esiste per lo stesso motivo di `fianca:disable-2fa`: **se
l'accesso è il problema, la soluzione non può richiedere l'accesso.**

Il collegamento si **elimina**, non si marca come revocato: una riga revocata
che resta a database è un `chat_id` autorizzato in attesa di un errore di
query. La storia resta nel registro degli accessi, che è il posto giusto.

---

## 9. Cosa resta in registro

| Azione | Quando |
| --- | --- |
| `telegram.code_issued` | qualcuno ha generato un codice |
| `telegram.link_confirmed` | un canale è stato aperto, e da quale telefono |
| `telegram.link_revoked` | un canale è stato chiuso, da chi e perché |
| `telegram.unknown_chat` | qualcuno ha scritto al bot senza essere collegato |

Le ultime tre sono marcate **sensibili per la sicurezza**: la prima dice che
esiste un nuovo modo di leggere i dati, la seconda è il fatto che si cerca dopo
un telefono perso, la terza è il tentativo da vedere.

Ogni **domanda** finisce in `ai_interactions` con il canale nell'etichetta
(`Assistente: risposta (Telegram)`). Un canale indistinguibile dal web sarebbe
un buco nero nel registro.

---

## 10. Messa in servizio

```bash
# 1. crea il bot con @BotFather su Telegram, prendi il token

# 2. nel .env di produzione
TELEGRAM_ENABLED=true
TELEGRAM_BOT_TOKEN=...
TELEGRAM_WEBHOOK_SECRET=...        # una stringa casuale lunga, generata a parte

# 3. prova il token
php artisan fianca:telegram --test

# 4. registra il webhook (richiede https: Telegram non accetta http)
php artisan fianca:telegram --set-webhook

# 5. dal sito: Assistente → Telegram → genera il codice
#    dal bot:  /collega CODICE

# in qualunque momento
php artisan fianca:telegram --list
```

Il webhook va **ri-registrato** dopo un cambio di dominio o di segreto: Telegram
conserva l'URL, non lo ricava.

In locale Telegram non raggiunge `localhost`: serve un tunnel https, oppure si
prova il giro completo dai test, che intercettano il livello HTTP e non fanno
nessuna chiamata reale.

---

## 11. Dove guardare nel codice

| File | Cosa |
| --- | --- |
| `config/telegram.php` | token, segreto, limiti, profilo di risposta |
| `app/Enums/AssistantChannel.php` | il canale come **decisione** su cosa può uscire, non come etichetta |
| `app/Services/Ai/Assistant/ChannelPolicy.php` | rimozione degli importi sui dati + controllo in uscita |
| `app/Services/Telegram/TelegramLinkService.php` | l'identità: codice monouso, verifica, revoca |
| `app/Services/Telegram/TelegramAgentService.php` | l'adattatore: da messaggio a risposta |
| `app/Services/Telegram/TelegramClient.php` | unico punto che parla con l'API |
| `app/Http/Controllers/TelegramWebhookController.php` | verifica del segreto |
| `app/Models/TelegramLink.php` | `isActive()`: l'unica definizione di «canale attivo» |
| `tests/Feature/Telegram/TelegramChannelTest.php` | 37 test su identità e perimetro |
| `tests/Feature/Telegram/TelegramAnswerPolicyTest.php` | 13 test su cosa esce |

---

## 12. Cosa non c'è, e perché

**Nessuna notifica dal bot.** Tecnicamente banale, ma il digest giornaliero è
già la scelta fatta per le notifiche, proprio per non insegnare a ignorare il
mittente. Un bot che scrive da solo diventa rumore nello stesso modo.

**Nessun text-to-SQL.** È una decisione aperta per l'assistente web (il
«livello 2» della specifica), e sul canale debole sarebbe peggio: è l'unico
punto in cui un prompt può influenzare una query, e qui il prompt arriva da un
canale la cui identità vale meno.

**Nessuna azione di scrittura.** Vedi §5.

**Gemini, non Anthropic.** Decisione del committente (17/11/2026): Telegram è
un canale nuovo sul motore esistente. Due provider attivi vorrebbero dire due
chiavi, due limiti e due comportamenti da conoscere quando qualcosa risponde
male; e la residenza dei dati in UE è un requisito su cui l'API Anthropic non
dà la stessa garanzia di un Vertex AI configurato in Europa. Il contratto
`AiProvider` resta pronto: aggiungere un provider è una classe, non una
riscrittura.
