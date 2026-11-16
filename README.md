# FIANCA Growth

Piattaforma per la consulenza direzionale: gestione del **Metodo 4A** (Analisi,
Assessment, Azione, Avanzamento) e della **finanza agevolata**, con area
riservata per i clienti dello studio.

FIANCA Growth è un modulo dell'**ecosistema FIANCA**, software di **Growth
Solution Technology**.

> Il nome del prodotto, la tagline e il titolare del software sono
> configurabili (`config/fianca.php`): non sono scritti nel codice. Lo stesso
> vale per lo studio che eroga il servizio (`config/owner_company.php`), che è
> un soggetto distinto dal titolare del software.

## Stack

| Componente | Scelta |
| --- | --- |
| Backend | Laravel 13 (PHP 8.3) |
| Frontend | Inertia.js + Vue 3 + Tailwind CSS |
| Auth | Laravel Breeze (registrazione pubblica disattivata) |
| Database | SQLite in locale |
| Code & queue | database driver |
| AI | Gemini tramite `AiGateway` (provider sostituibile) |
| Documenti | Google Drive (service account), PDF via DomPDF |

## Avvio in locale

```bash
composer install
npm install

cp .env.example .env
php artisan key:generate

php artisan migrate --seed
npm run build

php artisan serve
```

Il seeder crea l'account amministratore secondo `FIANCA_ADMIN_EMAIL`. Se
`FIANCA_ADMIN_PASSWORD` è vuoto, genera una password casuale e la stampa **una
sola volta** in console, con obbligo di cambio al primo accesso.

Per lo sviluppo con hot reload: `npm run dev` al posto di `npm run build`.

Coda (job AI e Google Drive): `php artisan queue:work`.

## Configurazione

Le impostazioni operative — SMTP, chiavi API di Gemini e Claude, parametri AI,
controllo accessi — si gestiscono dall'**Area Configurazioni** della
piattaforma (`/settings`, solo amministratore). I valori salvati lì restano
**cifrati a database** e hanno la precedenza sul file `.env`.

Precedenza: **database → `.env` → default del file di config**.

Vedi [docs/CONFIGURAZIONI.md](docs/CONFIGURAZIONI.md).

## Ruoli

`admin`, `manager`, `operator`, `viewer`, `client`. Le autorizzazioni sono
**deny-by-default**: ogni Policy nega salvo permesso esplicito, e il solo
`admin` passa da `Gate::before`.

Vedi [docs/RUOLI_E_PERMESSI.md](docs/RUOLI_E_PERMESSI.md).

## Sicurezza

- Nessuna registrazione pubblica: gli utenti dello staff si creano da pannello
  admin, i clienti tramite invito firmato a uso singolo.
- Ogni rotta che espone una risorsa per id passa dal middleware
  `resource.access`, con un test strutturale che impedisce di aggiungerne di
  nuove senza protezione.
- Verifica TLS mai disattivabile in produzione (vedi
  [docs/WINDOWS_TLS.md](docs/WINDOWS_TLS.md) per l'alternativa corretta su
  Windows: il CA bundle).
- Registro delle azioni sensibili consultabile da `/audit-logs`.

Vedi [docs/SICUREZZA.md](docs/SICUREZZA.md).

## Dati personali e AI

I contenuti inviati al modello passano da un redattore di PII: la
corrispondenza fra segnaposto e valori reali resta lato server. Il consenso al
trattamento AI è per cliente e **fail-closed** (assente = negato).

Vedi [docs/AI_E_DATI_PERSONALI.md](docs/AI_E_DATI_PERSONALI.md).

## Test

```bash
php artisan test
./vendor/bin/pint --test
./vendor/bin/phpstan analyse
```

## Documentazione

| Documento | Contenuto |
| --- | --- |
| [SICUREZZA.md](docs/SICUREZZA.md) | Modello di minaccia, autenticazione, isolamento dei clienti |
| [RUOLI_E_PERMESSI.md](docs/RUOLI_E_PERMESSI.md) | Matrice ruoli / azioni |
| [CONFIGURAZIONI.md](docs/CONFIGURAZIONI.md) | Area Configurazioni e precedenza dei valori |
| [AI_E_DATI_PERSONALI.md](docs/AI_E_DATI_PERSONALI.md) | Redazione PII, consenso, retention |
| [WINDOWS_TLS.md](docs/WINDOWS_TLS.md) | Verifica TLS corretta su Windows |
| [TODO_HUB_FIANCA.md](docs/TODO_HUB_FIANCA.md) | Punti aperti verso l'hub FIANCA |

## Licenza

Software proprietario di Growth Solution Technology. Tutti i diritti riservati.
Il framework Laravel su cui è costruito è distribuito con licenza
[MIT](https://opensource.org/licenses/MIT).
