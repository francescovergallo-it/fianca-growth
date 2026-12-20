<?php

namespace App\Services\ClientArea;

use App\Enums\AuditAction;
use App\Enums\ClientAreaTextKind;
use App\Models\ClientAreaText;
use App\Models\ClientAreaTextAcceptance;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Testi dell'Area Cliente: versioni, pubblicazione, accettazioni.
 *
 * Quattro regole, e ognuna chiude un modo concreto di sbagliare.
 *
 * **Una versione pubblicata non si modifica.** Si pubblica una versione
 * nuova. Senza, l'accettazione registrata punta a un testo che nel frattempo
 * è stato riscritto, e non prova niente.
 *
 * **Informativa e consenso hanno una sola versione pubblicata alla volta.**
 * Pubblicarne una nuova ritira la precedente. Averne due pubblicate insieme
 * vorrebbe dire non sapere quale il cliente deve accettare.
 *
 * **Pubblicare l'informativa riapre la presa d'atto.** Le accettazioni sono
 * legate alla riga della versione, quindi una versione nuova è semplicemente
 * non ancora accettata da nessuno: non serve cancellare niente, ed è
 * esattamente il comportamento che serve quando il testo cambia in modo
 * sostanziale.
 *
 * **Nulla è pubblicato per default.** Finché il titolare non scrive la sua
 * informativa, il gate non esiste. Un testo segnaposto mostrato come
 * informativa sarebbe peggio di nessuna informativa.
 */
class ClientAreaTextService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Crea una bozza.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): ClientAreaText
    {
        $kind = ClientAreaTextKind::from((string) $data['kind']);
        $slug = $this->slugFor($data, $kind);

        return ClientAreaText::query()->create([
            'tenant_id' => $data['tenant_id'] ?? 'default',
            'kind' => $kind->value,
            'slug' => $slug,
            'version' => $this->nextVersion($kind, $slug),
            'title' => $data['title'],
            'body' => $data['body'],
            // Non è una scelta dell'operatore: dipende dal tipo. Lasciarla
            // modificabile permetterebbe di rendere obbligatorio il consenso
            // AI, che lo renderebbe invalido.
            'requires_acceptance' => $kind->needsDecision(),
            'published_at' => null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
    }

    /**
     * Modifica una bozza.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(ClientAreaText $text, array $data, User $actor): ClientAreaText
    {
        if (! $text->isEditable()) {
            throw new RuntimeException(
                'Questa versione è già pubblicata e non si modifica: '
                .'crea una versione nuova. Il testo accettato dai clienti deve restare dimostrabile.'
            );
        }

        $text->update([
            'title' => $data['title'] ?? $text->title,
            'body' => $data['body'] ?? $text->body,
            'sort_order' => (int) ($data['sort_order'] ?? $text->sort_order),
            'updated_by' => $actor->id,
        ]);

        return $text->refresh();
    }

    /**
     * Crea una versione nuova a partire da una pubblicata.
     */
    public function newVersionFrom(ClientAreaText $text, User $actor): ClientAreaText
    {
        return ClientAreaText::query()->create([
            'tenant_id' => $text->tenant_id,
            'kind' => $text->kind->value,
            'slug' => $text->slug,
            'version' => $this->nextVersion($text->kind, $text->slug),
            'title' => $text->title,
            'body' => $text->body,
            'requires_acceptance' => $text->requires_acceptance,
            'published_at' => null,
            'sort_order' => $text->sort_order,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
    }

    /**
     * Pubblica una versione.
     */
    public function publish(ClientAreaText $text, User $actor): ClientAreaText
    {
        if (trim($text->body) === '') {
            throw new RuntimeException('Non si pubblica un testo vuoto.');
        }

        return DB::transaction(function () use ($text, $actor): ClientAreaText {
            if (! $text->kind->allowsMultiplePublished()) {
                /*
                 * Ritira le altre versioni dello stesso documento.
                 *
                 * Non le cancella: restano a database con `published_at` a
                 * null, e le accettazioni che le riguardano restano valide
                 * per quella versione. È proprio quello che serve per
                 * dimostrare, fra due anni, cosa aveva accettato chi.
                 */
                ClientAreaText::query()
                    ->ofKind($text->kind)
                    ->where('slug', $text->slug)
                    ->whereKeyNot($text->id)
                    ->published()
                    ->update(['published_at' => null]);
            }

            $text->update([
                'published_at' => Carbon::now(),
                'updated_by' => $actor->id,
            ]);

            $this->audit->log(
                action: AuditAction::ClientAreaTextPublished,
                subject: $text,
                meta: [
                    'kind' => $text->kind->value,
                    'slug' => $text->slug,
                    'version' => $text->version,
                ],
                actor: $actor,
            );

            return $text->refresh();
        });
    }

    /**
     * Ritira una versione pubblicata.
     *
     * Serve a correggere un errore di pubblicazione. Non cancella le
     * accettazioni già raccolte: quelle riguardano un testo che è stato
     * davvero mostrato a qualcuno.
     */
    public function unpublish(ClientAreaText $text, User $actor): ClientAreaText
    {
        $text->update(['published_at' => null, 'updated_by' => $actor->id]);

        return $text->refresh();
    }

    /**
     * La versione corrente di un documento, se pubblicata.
     */
    public function currentVersion(ClientAreaTextKind $kind): ?ClientAreaText
    {
        return ClientAreaText::query()
            ->ofKind($kind)
            ->published()
            ->orderByDesc('published_at')
            ->first();
    }

    /**
     * Le sezioni pubblicate della guida, in ordine.
     *
     * @return Collection<int, ClientAreaText>
     */
    public function publishedGuide(): Collection
    {
        return ClientAreaText::query()
            ->ofKind(ClientAreaTextKind::Guida)
            ->published()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * L'informativa che questo utente deve ancora prendere in carico.
     *
     * Restituisce null quando non c'è nulla da fare: nessuna informativa
     * pubblicata, oppure già accettata. Il middleware si fida di questo
     * metodo, quindi il caso «non c'è niente» deve essere quello naturale.
     */
    public function pendingPrivacyFor(User $user): ?ClientAreaText
    {
        $current = $this->currentVersion(ClientAreaTextKind::Privacy);

        if ($current === null) {
            return null;
        }

        $decided = ClientAreaTextAcceptance::query()
            ->where('client_area_text_id', $current->id)
            ->where('user_id', $user->id)
            ->where('client_id', $user->client_id)
            ->exists();

        return $decided ? null : $current;
    }

    /**
     * Registra la decisione di una persona su un testo.
     *
     * Idempotente su testo, utente e azienda: cambiare idea aggiorna la
     * riga. Una cronologia di ogni ripensamento sarebbe un registro del
     * comportamento di una persona fisica, e non ci serve.
     */
    public function recordDecision(
        ClientAreaText $text,
        User $user,
        bool $accepted,
    ): ClientAreaTextAcceptance {
        if ($user->client_id === null) {
            throw new RuntimeException('Solo un utente cliente registra una decisione.');
        }

        if (! $text->isPublished()) {
            // Una decisione su una bozza non significa nulla: la bozza può
            // ancora cambiare.
            throw new RuntimeException('Questo testo non è pubblicato.');
        }

        $acceptance = ClientAreaTextAcceptance::query()->updateOrCreate(
            [
                'client_area_text_id' => $text->id,
                'user_id' => $user->id,
                'client_id' => $user->client_id,
            ],
            [
                'tenant_id' => $text->tenant_id,
                'decision' => $accepted
                    ? ClientAreaTextAcceptance::ACCEPTED
                    : ClientAreaTextAcceptance::DECLINED,
                'decided_at' => Carbon::now(),
            ]
        );

        $this->audit->log(
            action: $accepted
                ? AuditAction::ClientAreaTextAccepted
                : AuditAction::ClientAreaTextDeclined,
            subject: $acceptance,
            meta: [
                'kind' => $text->kind->value,
                'version' => $text->version,
                'decision' => $acceptance->decision,
            ],
            actor: $user,
            clientId: $user->client_id,
        );

        return $acceptance;
    }

    /**
     * La decisione di un utente su un testo, se c'è.
     */
    public function decisionFor(ClientAreaText $text, User $user): ?ClientAreaTextAcceptance
    {
        return ClientAreaTextAcceptance::query()
            ->where('client_area_text_id', $text->id)
            ->where('user_id', $user->id)
            ->where('client_id', $user->client_id)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function slugFor(array $data, ClientAreaTextKind $kind): string
    {
        if (filled($data['slug'] ?? null)) {
            return Str::slug((string) $data['slug']);
        }

        // Informativa e consenso hanno uno slug fisso: sono un documento
        // solo, che evolve per versioni.
        if (! $kind->allowsMultiplePublished()) {
            return $kind->value;
        }

        return Str::slug((string) $data['title']);
    }

    /**
     * La versione successiva per quello slug.
     *
     * Progressivo numerico e non data: «v3» si cita in una PEC, «2026-11-16»
     * si confonde con la data di pubblicazione.
     */
    private function nextVersion(ClientAreaTextKind $kind, string $slug): string
    {
        $versions = ClientAreaText::query()
            ->ofKind($kind)
            ->where('slug', $slug)
            ->pluck('version')
            ->map(fn (string $version): int => (int) $version)
            ->all();

        return (string) ($versions === [] ? 1 : max($versions) + 1);
    }
}
