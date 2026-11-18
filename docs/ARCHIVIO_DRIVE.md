# L'archivio su Google Drive

> La struttura delle cartelle in cui la piattaforma mette i documenti, e le
> ragioni per cui è fatta così. Le ragioni contano più della struttura: un
> archivio si cambia finché è vuoto, e diventa molto costoso dopo.

---

## 1. Le quattro regole

Tutto il resto discende da queste.

**1. Il percorso si calcola, non si cerca.** Ogni nodo ha uno slug stabile e il
suo id di Drive salvato in `drive_folders`. Cercare una cartella per nome
funziona finché non esistono due cartelle con nomi simili — «Fatture» e
«Fatture 2025», una creata a mano — e da quel momento i documenti si dividono
fra le due senza che nessuno lo noti.

**2. Mai lo stato nel nome di una cartella.** Niente `In istruttoria/`,
`Ammessa/`, `Chiusa/`. Quando lo stato cambia bisognerebbe **spostare** i file,
e spostandoli su Drive **gli id cambiano**: l'archivio si romperebbe a ogni
avanzamento di pratica. Si raggruppa per **natura** del documento, che non
cambia mai. Lo stato sta in FIANCA, dove cambiarlo non costa niente.

**3. Quello che il cliente dà e quello che produciamo noi stanno separati.**
Mescolati, non si sa più quale versione del modulo è stata inoltrata all'ente.

**4. I documenti dell'azienda vivono una volta sola.** Visura, statuto e
bilanci stanno sull'**azienda**, non dentro ogni pratica: la piattaforma riusa
già lo stesso documento su più pratiche, e duplicarlo significherebbe avere due
visure di cui una scaduta. Nella pratica si mette una **scorciatoia** di Google
che punta allo stesso file.

---

## 2. La struttura

```
Drive condiviso
│
├── 00 Studio/                          ← non appartiene a un cliente
│   ├── Modulistica per misura/
│   │   └── <Bando>/                    ← qui si caricano i moduli ufficiali
│   ├── Modelli documenti/
│   └── Normativa e circolari/
│
└── Clienti/
    └── Rossi S.r.l. — 01234567890/
        │
        ├── 01 Anagrafica e societario/
        │   ├── Visure/
        │   ├── Atto costitutivo e statuto/
        │   ├── Organigramma e processi/
        │   └── Deleghe e procure/
        │
        ├── 02 Bilanci e fiscale/
        │   └── Dimensione d'impresa/
        │
        ├── 03 DURC e certificazioni/
        │
        ├── 04 Metodo 4A/
        │   └── <Commessa>/
        │       ├── 1 Ascolto/
        │       ├── 2 Analisi/
        │       ├── 3 Azioni/
        │       └── 4 Assistenza/
        │
        ├── 05 Pratiche/
        │   └── PRA-001 — Bando macchinari/
        │       ├── 1 Domanda/
        │       │   ├── Ricevuto dal cliente/
        │       │   └── Prodotto da FIANCA/
        │       ├── 2 Concessione/
        │       ├── 3 Spese/
        │       │   ├── Preventivi/
        │       │   ├── Fatture/
        │       │   └── Quietanze e pagamenti/
        │       ├── 4 Rendicontazione/
        │       │   ├── SAL/
        │       │   └── Finale/
        │       └── 5 Comunicazioni e varianti/
        │
        └── 99 Altro/
```

### Perché i prefissi numerici

L'ordine alfabetico italiano è casuale rispetto al lavoro: senza i numeri,
«Rendicontazione» compare prima di «Visure». I numeri impongono l'ordine in cui
le cose succedono.

### Perché le fasi del Metodo 4A sì e gli stati di pratica no

Sembra una contraddizione con la regola 2, e non lo è: le quattro A sono la
**natura** del documento, non il suo stato. Un verbale dell'Ascolto resta un
documento dell'Ascolto anche quando la commessa è in Assistenza. Una pratica
«in istruttoria», invece, domani è «ammessa».

### Perché il nome dell'azienda porta la partita IVA

`Rossi S.r.l. — 01234567890`. La ragione sociale si scrive in dieci modi e può
cambiare, la partita IVA no. Chi apre il Drive senza FIANCA deve riconoscere
l'azienda, e un `#47` non glielo dice. Senza partita IVA si cade sull'id, mai
sul solo nome: due aziende omonime porterebbero il provisioning della seconda
ad adottare la cartella della prima.

Rinominarla a mano su Drive **non rompe niente**: si conserva l'id, non il
nome.

### `Modulistica per misura` è un ingresso, non un archivio

È lo spazio dove si caricano i moduli ufficiali di ogni bando. Serve alla fase
successiva — la produzione dei moduli compilati per il singolo cliente, che
andranno in `1 Domanda/Prodotto da FIANCA`. Se questa cartella cambia
posizione, cambia anche quella fase.

---

## 3. I rami nascono quando servono

Decisione del committente. L'azienda nasce con `01`, `02`, `03` e `99`; il ramo
di una commessa nasce **con la commessa**, quello di una pratica **con la
pratica**.

Creare in anticipo cartelle per cose che potrebbero non esistere mai rende il
Drive illeggibile, ed è il motivo per cui si smette di usarlo: dieci cartelle
vuote per ogni azienda e nessuno trova più quella che conta.

| Quando | Cosa nasce |
| --- | --- |
| prima volta in assoluto | `00 Studio`, `Clienti` |
| nuova azienda | il suo ramo con `01`–`03` e `99` |
| nuova commessa | `04 Metodo 4A/<commessa>` con le quattro A |
| nuova pratica | `05 Pratiche/<codice> — <bando>` con i cinque rami |

L'accodamento avviene in coda (`ProvisionDriveFolders`): quindici cartelle sono
quindici chiamate a Google, e l'operatore non deve aspettarle per vedere la
scheda salvata. Se il job fallisce, **il record resta valido** e la struttura si
rifà con il comando, che è idempotente.

---

## 4. Il comando

```bash
# Prova a vuoto: NON scrive niente. È il default.
php artisan fianca:drive-provision
php artisan fianca:drive-provision --client=01234567890
php artisan fianca:drive-provision --client=12 --application=5

# Crea davvero
php artisan fianca:drive-provision --client=12 --apply

# Tutte le aziende, dopo averne provata una
php artisan fianca:drive-provision --all-clients --apply
```

**Non scrive per default**, di proposito: è l'unico comando della piattaforma
che scrive su un servizio esterno da cui non si torna indietro con un `down()`,
e una struttura sbagliata si corregge a mano cartella per cartella.

La prova a vuoto funziona **anche senza accesso a Drive**, perché la struttura è
un dato: si legge prima di aver aggiunto il service account al Drive condiviso,
cioè prima di poter sbagliare.

`--client` accetta l'id **o la partita IVA**: in un elenco di cinquanta clienti
nessuno ricorda gli id.

### Serve un Drive condiviso

Senza `GOOGLE_DRIVE_SHARED_DRIVE_ID` il comando si rifiuta di creare. Costruire
l'archivio nel Drive personale di una persona renderebbe il passaggio al Drive
condiviso **più** costoso, non meno: ci sarebbero anche le cartelle da spostare,
non solo i file. Vedi `GO_LIVE.md` §12.

---

## 5. Idempotenza e adozione

**Rieseguibile sempre.** Ogni nodo già registrato in `drive_folders` viene
riusato. Un provisioning che duplica è peggio di uno che non parte, perché i
documenti si dividono fra le due copie.

**Adotta ciò che trova.** Al primo giro il Drive può già contenere cartelle
create a mano. Se sotto il genitore esiste **esattamente una** cartella con quel
nome, si adotta invece di crearne una seconda.

**Davanti a due omonime si ferma.** Google Drive permette cartelle con lo stesso
nome nella stessa posizione, quindi il caso è reale. Scegliere la prima
significherebbe mettere i documenti in quella sbagliata una volta su due, e non
accorgersene: il comando lo dice e chiede di risolvere a mano.

Il vincolo unico su `(owner_type, owner_id, node)` lo garantisce anche a
database: due provisioning in parallelo sulla stessa azienda non registrano due
«01 Anagrafica». E i nodi dello studio hanno `owner_id = 0` invece di `NULL`
perché **un indice unico ammette più NULL**, in SQLite come in MariaDB: con una
chiave nullabile il vincolo non vincolerebbe proprio quelle righe.

---

## 6. Quando qualcosa si rompe

```bash
php artisan fianca:drive-check --full
```

Verifica ogni id salvato a database, comprese le cartelle dell'archivio.
Spostando i file su Google **gli id cambiano**, e le colonne continuano a
contenere quelli vecchi: senza questa verifica l'errore si manifesterebbe un
cliente alla volta, mesi dopo, come «l'archivio di quell'azienda non si apre» —
indistinguibile da un problema di permessi.

Non corregge da sé: indovinare quale file corrisponda a quale pratica è
esattamente il tipo di errore che nessuno verificherebbe.

---

## 7. Dove guardare nel codice

| File | Cosa |
| --- | --- |
| `app/Services/Drive/DriveFolderBlueprint.php` | la struttura, come **dato**: slug, nomi, genitori |
| `app/Services/Drive/DriveFolderProvisioner.php` | crea, adotta, pianifica; le scorciatoie |
| `app/Services/Drive/GoogleDriveContext.php` | Drive condiviso o personale, e le opzioni per l'API |
| `app/Services/Drive/GoogleDriveAudit.php` | i riferimenti salvati e la loro verifica |
| `app/Models/DriveFolder.php` | il registro: un id per (proprietario, nodo) |
| `app/Jobs/ProvisionDriveFolders.php` | l'accodamento alla creazione di azienda, commessa, pratica |
| `tests/Feature/Drive/DriveArchiveTest.php` | 24 test sulla struttura, tutti offline |

Fra i test ce ne sono due che non verificano un percorso ma una **regola**:
nessun nome di cartella contiene uno stato di pratica, e nessuna cartella di
pratica duplica un documento dell'azienda. Sono le due regole che, violate,
fanno danno mesi dopo — e sono anche le due che un giorno qualcuno sarebbe
tentato di violare «solo per questo caso».
