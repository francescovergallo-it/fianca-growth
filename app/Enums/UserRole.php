<?php

namespace App\Enums;

use InvalidArgumentException;

/**
 * I ruoli, e i gruppi che li raccolgono.
 *
 * I valori restano in inglese
 * ---------------------------
 * `editor` si chiama «Operatore» nell'interfaccia e `viewer`
 * «Visualizzatore»: il nome visibile cambia, il valore a database no. Non è
 * pigrizia — rinominare i valori avrebbe richiesto di riscrivere quaranta
 * stringhe `role:...` nelle rotte, e una stringa dimenticata in un gruppo di
 * scrittura apre una rotta a chi non deve scriverci. La stessa distinzione
 * (nomi inglesi nel codice, italiano in pagina) vale in tutto il progetto.
 *
 * I gruppi sono l'unica fonte di verità
 * -------------------------------------
 * Prima le rotte elencavano i ruoli a mano (`role:admin,editor,viewer`).
 * Aggiungere un ruolo voleva dire ritrovare tutte quelle liste, e quella
 * dimenticata non dà errore: nega l'accesso a chi dovrebbe averlo, oppure —
 * nel caso peggiore — lo concede a chi non dovrebbe. Ora le rotte dichiarano
 * il gruppo (`role:staff`, `role:write`, `role:admin`) e l'elenco vive qui.
 */
enum UserRole: string
{
    /** Noi. Vede tutti gli studi; gli altri ruoli vedono solo il proprio. */
    case Superadmin = 'superadmin';

    /** L'amministratore di uno studio: tutto, dentro il suo studio. */
    case Admin = 'admin';

    /** Verifica il lavoro prodotto. Vede l'intero portafoglio, non gestisce utenti. */
    case Supervisor = 'supervisor';

    /** «Operatore» in pagina. Lavora sui clienti che gli sono assegnati. */
    case Editor = 'editor';

    /** «Visualizzatore» in pagina. Sola lettura sui clienti assegnati. */
    case Viewer = 'viewer';

    case Client = 'client';

    // ------------------------------------------------------------------
    // I gruppi
    // ------------------------------------------------------------------

    /**
     * Interni allo studio: accedono alle pagine della piattaforma.
     *
     * @return array<int, self>
     */
    public static function staff(): array
    {
        return [self::Superadmin, self::Admin, self::Supervisor, self::Editor, self::Viewer];
    }

    /**
     * Chi può creare e modificare dati.
     *
     * Il supervisore ci sta dentro: deve poter correggere quello che verifica.
     * Un ruolo che segnala l'errore senza poterlo correggere costringe a
     * passare da un'altra persona per ogni virgola, e il controllo salta.
     *
     * @return array<int, self>
     */
    public static function writers(): array
    {
        return [self::Superadmin, self::Admin, self::Supervisor, self::Editor];
    }

    /**
     * Chi gestisce utenti, ruoli e configurazioni.
     *
     * @return array<int, self>
     */
    public static function administrators(): array
    {
        return [self::Superadmin, self::Admin];
    }

    /**
     * Chi vede l'intero portafoglio, senza passare dalle assegnazioni.
     *
     * @return array<int, self>
     */
    public static function fullPortfolio(): array
    {
        return [self::Superadmin, self::Admin, self::Supervisor];
    }

    /**
     * I ruoli di un gruppo, per nome, come valori.
     *
     * Usato dal middleware `role:`. Un nome di gruppo sconosciuto solleva
     * invece di negare in silenzio: una rotta protetta da un gruppo che non
     * esiste sarebbe inaccessibile a tutti, e il motivo non comparirebbe da
     * nessuna parte.
     *
     * @return array<int, string>
     */
    public static function group(string $name): array
    {
        $gruppo = match ($name) {
            'staff' => self::staff(),
            'write' => self::writers(),
            'admin' => self::administrators(),
            'client' => [self::Client],
            default => throw new InvalidArgumentException(sprintf(
                'Gruppo di ruoli «%s» inesistente. Ammessi: staff, write, admin, client. '
                .'I valori dei singoli ruoli non si usano nelle rotte: vedi UserRole.',
                $name
            )),
        };

        return array_map(fn (self $role): string => $role->value, $gruppo);
    }

    // ------------------------------------------------------------------
    // Assegnazione
    // ------------------------------------------------------------------

    /**
     * Valori assegnabili da chi ha il ruolo indicato.
     *
     * Il superadmin non è assegnabile da un amministratore di studio: è il
     * ruolo che vede tutti gli studi, e se un admin potesse darselo
     * l'isolamento fra studi sarebbe una cortesia, non una barriera.
     *
     * @return array<int, string>
     */
    public static function assignableValuesFor(?self $actor): array
    {
        $ruoli = array_filter(
            self::cases(),
            fn (self $role): bool => $role !== self::Superadmin || $actor === self::Superadmin
        );

        return array_values(array_map(fn (self $role): string => $role->value, $ruoli));
    }

    /**
     * Tutti i valori. Per le convalide che non dipendono da chi assegna.
     *
     * @return array<int, string>
     */
    public static function assignableValues(): array
    {
        return array_map(fn (self $role): string => $role->value, self::cases());
    }

    public function isAssignableBy(?self $actor): bool
    {
        return in_array($this->value, self::assignableValuesFor($actor), true);
    }

    // ------------------------------------------------------------------
    // Secondo fattore
    // ------------------------------------------------------------------

    /**
     * I ruoli per cui il secondo fattore e' OBBLIGATORIO: chi può scrivere.
     *
     * Scelta del committente, e la ragione sta nella differenza fra i due
     * gruppi — un visualizzatore compromesso espone dati, chi scrive li
     * modifica, e una modifica sbagliata su una pratica si scopre in sede di
     * controllo.
     *
     * Per visualizzatori e clienti resta facoltativo: si puo' attivare, non
     * e' imposto.
     *
     * @return array<int, self>
     */
    public static function requiringTwoFactor(): array
    {
        return self::writers();
    }

    public function requiresTwoFactor(): bool
    {
        return in_array($this, self::requiringTwoFactor(), true);
    }

    // ------------------------------------------------------------------
    // Etichette
    // ------------------------------------------------------------------

    public function label(): string
    {
        return match ($this) {
            self::Superadmin => 'Superamministratore',
            self::Admin => 'Amministratore studio',
            self::Supervisor => 'Supervisore',
            self::Editor => 'Operatore',
            self::Viewer => 'Visualizzatore',
            self::Client => 'Cliente',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Superadmin => 'Accesso a tutti gli studi, gestione degli studi e dei superamministratori. Riservato a chi gestisce la piattaforma.',
            self::Admin => 'Accesso completo dentro il proprio studio: tutti i clienti, utenti e configurazioni.',
            self::Supervisor => 'Vede e corregge l\'intero portafoglio dello studio, verifica il lavoro degli operatori. Non gestisce utenti ne\' configurazioni.',
            self::Editor => 'Crea e modifica clienti, progetti e pratiche sui soli clienti assegnati.',
            self::Viewer => 'Sola lettura sui clienti assegnati, senza export massivi.',
            self::Client => 'Accede soltanto all\'Area Cliente della propria azienda.',
        };
    }

    public function isStaff(): bool
    {
        return in_array($this, self::staff(), true);
    }

    /**
     * Può creare e modificare dati (sui clienti che gli sono visibili).
     */
    public function canWrite(): bool
    {
        return in_array($this, self::writers(), true);
    }

    /**
     * Gestisce utenti, ruoli e configurazioni.
     */
    public function canAdminister(): bool
    {
        return in_array($this, self::administrators(), true);
    }

    /**
     * La visibilità è limitata ai clienti elencati in client_user_assignments.
     */
    public function isScopedToAssignments(): bool
    {
        return $this === self::Editor || $this === self::Viewer;
    }

    /**
     * Vede tutto il portafoglio dello studio.
     */
    public function seesFullPortfolio(): bool
    {
        return in_array($this, self::fullPortfolio(), true);
    }
}
