# La prova degli abbinamenti su una pratica reale

> Decima fase del brief sulla rendicontazione (§11). È una **procedura**, non
> una funzione: va eseguita su una pratica MiniPIA vera e il risultato va
> riportato a Francesco **prima** dell'import massivo.

## Perché prima dell'import massivo

Le pratiche già gestite sono decine. Importarle tutte e poi scoprire che il
riconoscimento dei tipi sbaglia un documento su tre significa ripulire
l'archivio — e un archivio ripulito a mano resta con dentro quello che nessuno
ha ricontrollato.

Una pratica sola, guardata riga per riga, dice in mezza giornata quello che
l'import massivo direbbe in tre settimane.

## Dove si fa

**Non nel database di sviluppo**, che contiene dati fittizi: un documento reale
in mezzo a quelli finti si confonde, e alla fine della prova nessuno sa più
quali cancellare.

Serve un database dedicato:

```bash
# Un .env separato con il suo database, oppure le variabili in linea:
DB_DATABASE=fianca_prova php artisan migrate --seed --force
```

**I dati reali non vanno nei commit.** Non nei seeder, non nelle fixture, non
negli allegati di una issue. Se serve condividere un esito, si condividono i
**numeri** e i nomi dei tipi, non i file.

## I cinque passi

### 1. Scelta della pratica

Una pratica MiniPIA **già rendicontata o in rendicontazione**: una pratica
appena aperta non ha i documenti che servono a provare gli abbinamenti.

Meglio una con qualche complicazione vera: un acquisto con acconto e saldo, una
fattura con più categorie, un leasing, una variazione. Una pratica semplice
passa la prova e non dice niente.

### 2. Import della domanda e del piano

```bash
php artisan fianca:taxonomy-sheet check --file=censimento.xlsx   # prima il censimento
```

Il censimento (`docs/TASSONOMIA_SPESE.md`) va compilato **prima**: senza, la
classificazione non si appoggia a niente e ogni riga finisce in «Altro».

Poi il piano investimenti, dalla domanda: dal foglio (`InvestmentPlanImporter`)
oppure **letto con l'AI** dalla scheda Import del dossier, passo «Piano» (§11.1).
La lettura parte solo con la conferma di chi la lancia **e** il consenso AI
dell'impresa; le voci diventano una **bozza** (il piano vigente non cambia), i
titoli tecnici citati diventano **suggerimenti**, il cronoprogramma si scrive
nella motivazione della bozza come proposta — le date della pratica non si
toccano. Una voce con un capitolo che il bando non ha, o con un importo
illeggibile, non entra: si dichiara, e si aggiunge a mano. La bozza diventa la
versione «presentata» solo dopo la conferma di una persona.

### 3. Import dei documenti

```bash
# dalla cartella locale in cui il personale ha copiato i file del NAS
php artisan fianca:import-folder <id-pratica> "C:/prova/pratica-X" --dry-run
php artisan fianca:import-folder <id-pratica> "C:/prova/pratica-X" --actor=<id>

# dal Drive condiviso, con l'id della cartella
php artisan fianca:import-folder <id-pratica> --drive=<id-cartella> --dry-run
php artisan fianca:import-folder <id-pratica> --drive=<id-cartella> --actor=<id>
```

Dal Drive l'import si avvia anche dalla pagina: **Dossier di spesa → Import**,
incollando il link della cartella. Gira in coda, perché una cartella con decine
di file scadrebbe a metà in una richiesta web; l'import si registra all'inizio,
quindi anche un job interrotto lascia una riga da confermare o annullare. Dalla
stessa scheda si conferma o si annulla qualunque import, anche quelli lanciati
dal comando.

Due limiti del Drive, dichiarati nel resoconto quando si incontrano: al massimo
**100 elementi per cartella** (il limite della navigazione esistente: una
cartella più grande va divisa) e **6 livelli** di sottocartelle. Un file che non
si scarica conta come saltato, con il motivo: «importati 40» su 45 senza dire
degli altri 5 sarebbe un archivio incompleto con l'aria di uno completo.

**Sempre `--dry-run` prima.** Stampa che tipo riconoscerebbe per ogni file: su
una cartella di centinaia di file, scoprire che il riconoscimento sbaglia
*dopo* averli importati significa ripulire l'archivio.

Il NAS **non si collega** alla piattaforma: il personale copia i file in una
cartella locale, e da lì si importa. Collegarlo vorrebbe dire credenziali di
rete dentro l'applicazione e un import che legge una cartella che qualcuno sta
riorganizzando.

### 4. Esecuzione degli abbinamenti

Dalla coda «da abbinare»: ogni riga di fattura si classifica e si imputa a una
voce di piano. **Niente si conferma da sé** — è il punto della fase 4.

Per ogni acquisto, la vista affiancata progetto ↔ contratto ↔ fatture ↔
pagamenti dice dove sono gli scostamenti.

### 5. Il report

È la parte che serve a Francesco. Va scritto, non raccontato:

| Da misurare | Perché |
|---|---|
| **tipi riconosciuti dal nome**, per tipo | se il riconoscimento sbaglia sistematicamente su un tipo, si aggiunge una parola chiave e si rifà. Se sbaglia su tutto, il riconoscimento dal nome non serve e va detto |
| **abbinamenti corretti / errati / non riconosciuti** | la percentuale di proposte accettate senza modifiche è il numero che dice se la classificazione assistita vale la pena |
| **alert generati**, e quanti erano veri | un sistema che genera dieci avvisi di cui due veri insegna a ignorarli: è un difetto, non un dettaglio |
| **tempi**: import, abbinamento, verifica | se abbinare una pratica costa più che farlo a mano, la funzione non serve |
| **i casi che il sistema non ha saputo trattare** | sono quelli che valgono: ognuno è una decisione da prendere o un pezzo da scrivere |

### Che cosa fare del report

Si presenta a Francesco **prima** dell'import massivo. Se la prova trova
problemi, l'import massivo aspetta: importare su un riconoscimento che sbaglia
produce un archivio che sembra pieno e non è usabile.

## Quello che la prova non può dire

**Se la classificazione assistita regge nel tempo.** Una pratica è un campione
di uno: la pagina delle statistiche (fase 4) misura la percentuale di proposte
accettate, e quella percentuale **non si pubblica sotto le 20 proposte** —
«il 100% accettate» su due casi è vero e non significa niente.

**Se i tipi di documento del catalogo bastano.** L'elenco è dichiarato non
esaustivo nel registro di validazione: la prova dirà quali mancano, e
aggiungerli è normale.

**Se le tolleranze sono giuste.** Dove non c'è una riga di tolleranza ogni
scostamento è rilevante, quindi la prova produrrà scostamenti su differenze che
lo studio considera irrilevanti. È voluto: serve a far decidere le soglie su
casi veri, invece di inventarle prima.

---

## L'import massivo, dopo

**Il percorso guidato.** Ogni pratica ha, nella scheda Import del dossier, il
percorso domanda → piano → documenti → verifica; la pagina **Import delle
pratiche** (`/import-pratiche`) mostra l'avanzamento di tutte. I passi si
calcolano dai dati — «piano» è fatto quando c'è un piano confermato, «verifica»
quando ci sono acquisti e nessuna riga da abbinare — e non si spuntano: una
spunta potrebbe dire «fatto» su un passo che non lo è. Si salva solo la
**chiusura**, con nome e data; si chiude solo a passi tutti fatti, e la
chiusura conferma insieme gli import ancora da confermare.

Quando il censimento è compilato e la prova è validata:

1. una pratica alla volta — domanda, piano, documenti, verifica;
2. **chi ha importato e quando** resta registrato: ogni import è una riga di
   `import_batches` (autore, cartella, file importati e saltati), e ogni
   documento porta l'id del suo import;
3. l'import di una pratica si **annulla prima della conferma finale**:

```bash
php artisan fianca:import-batch <id>                          # che cosa c'è, e che cosa è già usato
php artisan fianca:import-batch <id> confirm --actor=<id>     # definitivo
php artisan fianca:import-batch <id> cancel  --actor=<id> --note="cartella sbagliata"
```

### L'annullamento è tutto o niente

Se anche un solo documento dell'import è già **usato** — allegato a un
acquisto, collegato a un requisito della pratica, prova di un pagamento, usato
in un'integrazione o in un titolo tecnico — l'annullamento **non tocca niente**
e dice quale documento e dove. Si stacca prima, oppure si conferma l'import.

Un annullamento parziale lascerebbe in archivio una parte dei documenti con
l'aria di un archivio pulito, e chi l'ha lanciato ci crederebbe.

Le tabelle che possono «usare» un documento **non sono scritte a mano**: si
leggono dallo schema, ogni foreign key verso `client_documents`. Un elenco
scritto a mano invecchierebbe alla prima tabella nuova, e l'annullamento
cancellerebbe un documento in uso senza accorgersene.

L'eliminazione è reversibile (i documenti restano nel cestino) e passa dal
servizio documenti, uno per uno: ognuno ha il suo audit, e se un documento
importato aveva sostituito una versione precedente, quella torna corrente.

Dopo la conferma non si annulla più: i documenti a quel punto sono lavoro di
qualcuno, e si tolgono dall'archivio uno per uno.

## Come si verifica

`tests/Feature/Grants/ImportFolderTest.php` (26 test) e `DossierImportPageTest.php` (7 test).

| Proprietà | Perché è lei a essere difesa |
|---|---|
| i tipi si riconoscono dal nome, su **parola intera** | «ordine» dentro «straordinario» non è una conferma d'ordine, e un riconoscimento falso in un import massivo passa inosservato |
| quello che non si riconosce entra come «Altro» **e si dichiara** | un documento con il tipo sbagliato è peggio di uno senza tipo, perché il secondo si vede |
| le estensioni estranee e i lock di Office si saltano | una cartella da NAS contiene file di sistema e miniature |
| **senza autore l'import non parte** | «chi l'ha messo qui» deve avere una risposta |
| la prova a vuoto non scrive niente | scoprire gli errori dopo significa ripulire l'archivio |
| **nessun documento viene abbinato** a un acquisto | un import che abbina da sé riempie i dossier di documenti plausibili e sbagliati |
| non si inventa la data del documento | dedurla dalla data di modifica darebbe scadenze calcolate su quando qualcuno ha copiato il file |
| un file rifiutato **non ferma** l'import | su centinaia di file, fermarsi al primo significa ricominciare ogni volta |
| l'origine resta scritta sul documento | fra un anno «da dove viene» ha una risposta |
| l'import si registra con autore e conteggi, la prova a vuoto no | «chi l'ha messo qui» ha una risposta interrogabile, non una nota |
| l'annullamento toglie **tutti** i documenti dell'import, in modo reversibile | un annullamento che lascia indietro qualcosa si usa credendo che pulisca |
| **un documento già usato blocca tutto l'annullamento** | annullarne solo una parte lascerebbe un archivio che sembra pulito |
| dopo la conferma non si annulla | i documenti sono diventati lavoro di qualcuno |
| conferma e annullamento vogliono un nome | «chi l'ha annullato» è la prima domanda quando un documento manca |
