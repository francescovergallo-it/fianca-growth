<?php

namespace App\Services\Sales;

use App\Enums\UserRole;
use App\Models\BillableItem;
use App\Models\Client;
use App\Models\Mandate;
use App\Models\User;
use RuntimeException;

/**
 * A chi è attribuito un fatturato: chi l'ha venduto, e a chi conta.
 *
 * Due dati distinti
 * -----------------
 * `sold_by` è chi ha portato l'affare, `credited_to` è la persona al cui
 * obiettivo quel fatturato va in conto. Spesso sono la stessa persona, e la
 * seconda si eredita dalla prima quando non è indicata — ma restano due
 * colonne, perché chi porta il cliente può essere diverso da chi fattura.
 *
 * L'eredità avviene alla CREAZIONE
 * --------------------------------
 * `resolveFor()` si chiama quando una voce nasce, e l'attribuzione resta
 * scritta su quella riga. Risolvere la catena in lettura avrebbe fatto
 * cambiare il fatturato dell'anno scorso il giorno in cui un cliente passa a
 * un altro collega: i numeri di un anno chiuso non si muovono.
 *
 * La catena è una sola, qui
 * -------------------------
 * cliente → mandato → voce, con l'ultimo che vince. Scritta in un posto solo
 * perché un secondo punto d'ingresso — l'import di uno storico, una voce
 * creata a mano — avrebbe applicato una catena leggermente diversa, e la
 * differenza si sarebbe vista solo mesi dopo in una statistica che non torna.
 */
class AttributionService
{
    /**
     * L'attribuzione da scrivere su una voce che sta nascendo.
     *
     * @return array{sold_by: int|null, credited_to: int|null}
     */
    public function resolveFor(?Mandate $mandate, ?Client $client = null): array
    {
        $client ??= $mandate?->client;

        $venditore = $this->firstId($mandate?->sold_by, $client?->sold_by);

        /*
         * `credited_to` cade su `sold_by` quando nessuno lo indica.
         *
         * È il caso normale — chi vende porta anche la produttività — e
         * lasciarlo vuoto avrebbe prodotto righe senza padrone che non
         * compaiono in nessun obiettivo: fatturato che esiste e non conta a
         * nessuno, cioè la differenza fra il conto economico e la somma delle
         * performance.
         */
        $produttivita = $this->firstId(
            $mandate?->credited_to,
            $client?->credited_to,
            $venditore
        );

        return [
            'sold_by' => $venditore,
            'credited_to' => $produttivita,
        ];
    }

    /**
     * Cambia l'attribuzione di una voce già emessa.
     *
     * Serve perché gli errori di attribuzione si scoprono guardando la pagina
     * delle performance, cioè dopo. Non tocca le altre voci dello stesso
     * mandato: correggerle tutte da qui vorrebbe dire muovere numeri che
     * qualcuno ha già letto.
     */
    public function reassign(BillableItem $item, ?User $soldBy, ?User $creditedTo, User $actor): BillableItem
    {
        $this->assertMayAttribute($actor);

        foreach ([$soldBy, $creditedTo] as $persona) {
            if ($persona !== null && $persona->isClientUser()) {
                throw new RuntimeException(
                    'Il fatturato si attribuisce a una persona dello studio, non a un utente cliente.'
                );
            }
        }

        $item->update([
            'sold_by' => $soldBy?->id,

            // Come alla creazione: se si indica solo chi ha venduto, la
            // produttività segue, altrimenti la riga resterebbe senza padrone.
            'credited_to' => $this->firstId($creditedTo?->id, $soldBy?->id),
        ]);

        return $item->refresh();
    }

    /**
     * Imposta l'attribuzione di riferimento su un cliente o su un mandato.
     *
     * Vale per quello che nascerà dopo, non per quello che c'è già: è la
     * stessa ragione per cui l'eredità avviene alla creazione.
     *
     * @param  Client|Mandate  $target
     */
    public function setDefault(object $target, ?User $soldBy, ?User $creditedTo, User $actor): void
    {
        $this->assertMayAttribute($actor);

        if (! $target instanceof Client && ! $target instanceof Mandate) {
            throw new RuntimeException('L\'attribuzione si imposta su un cliente o su un mandato.');
        }

        $target->update([
            'sold_by' => $soldBy?->id,
            'credited_to' => $this->firstId($creditedTo?->id, $soldBy?->id),
        ]);
    }

    /**
     * Chi può essere attribuito: le persone dello studio che scrivono.
     *
     * Un visualizzatore non vende e non ha obiettivi; un utente cliente non
     * è dello studio. Offrirli nell'elenco avrebbe prodotto attribuzioni che
     * non si possono interpretare.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function attributable(): array
    {
        return User::query()
            ->whereIn('role', UserRole::group('write'))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $user): array => ['value' => $user->id, 'label' => $user->name])
            ->all();
    }

    /**
     * Chi può cambiare un'attribuzione.
     *
     * Chi vede l'intero portafoglio, come per gli incassi: l'attribuzione
     * decide di chi è il fatturato, e lasciarla a chi ne beneficia è la stessa
     * situazione del pagamento confermato da chi ha fatto il lavoro.
     */
    public function mayAttribute(?User $user): bool
    {
        return $user?->role?->seesFullPortfolio() ?? false;
    }

    private function assertMayAttribute(User $actor): void
    {
        if (! $this->mayAttribute($actor)) {
            throw new RuntimeException(
                'L\'attribuzione del fatturato la decide chi vede l\'intero portafoglio: '
                .'supervisore o amministratore. Non la si attribuisce da sé.'
            );
        }
    }

    /**
     * Il primo valore valorizzato della catena, come id.
     *
     * Scritto come metodo invece che con una catena di `??` perché la catena
     * dell'attribuzione è la cosa che questo servizio esiste per tenere in un
     * posto solo: con gli operatori in riga, l'ordine si legge male e un
     * secondo punto d'ingresso lo riscriverebbe leggermente diverso.
     */
    private function firstId(mixed ...$valori): ?int
    {
        foreach ($valori as $valore) {
            if ($valore !== null && $valore !== '') {
                return (int) $valore;
            }
        }

        return null;
    }
}
