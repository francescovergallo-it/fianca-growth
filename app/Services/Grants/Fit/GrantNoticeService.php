<?php

namespace App\Services\Grants\Fit;

use App\Enums\FitOutcome;
use App\Enums\GrantProgramStatus;
use App\Enums\OpportunityStatus;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantOpportunity;
use App\Models\GrantProgram;
use App\Models\User;
use App\Services\Grants\OpportunityService;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Segnalare un bando a più aziende, scelte dai risultati di aderenza.
 *
 * Ogni avviso è un'opportunità come quelle mandate una per volta: il cliente
 * la vede nella sua area e risponde. Qui si decide solo a chi si può mandare.
 */
class GrantNoticeService
{
    /** Parole che prometterebbero quello che decide l'ente. */
    private const PROMISES = '/(contribut\w+|finanziament\w+|agevolazion\w+|ammission\w+)\s+((?!non\b)\w+\s+)?(garantit|assicurat|sicur|cert[oa]\b)|garantiam|vi garant|avete diritto|siete (già |stati )?ammess|otterrete|riceverete (il|un) (contribut|finanziament)/iu';

    public function __construct(
        private readonly OpportunityService $opportunities,
        private readonly ClientNotifier $notifier,
        private readonly GrantNews $news,
    ) {}

    /** Perché da questo bando non si avvisa nessuno, o null se si può. */
    public function blocked(GrantProgram $program): ?string
    {
        return match (true) {
            ! $program->is_active => 'Il bando è spento: attivalo dalla sua scheda prima di avvisare le aziende.',
            in_array($program->effectiveStatus(), [GrantProgramStatus::Closed, GrantProgramStatus::Suspended], true) => 'Il bando è '.mb_strtolower($program->effectiveStatus()->label()).': non si segnala.',
            default => null,
        };
    }

    public function promises(string $message): bool
    {
        return preg_match(self::PROMISES, $message) === 1;
    }

    /**
     * La bozza: la rilegge e la cambia chi invia.
     */
    public function draft(GrantProgram $program): string
    {
        $entity = filled($program->funding_entity) ? " ({$program->funding_entity})" : '';

        return implode("\n\n", array_filter([
            "Buongiorno,\nvi segnaliamo il bando «{$program->name}»{$entity}, che potrebbe interessarvi.",
            filled($program->description) ? mb_strimwidth(trim((string) $program->description), 0, 500, '…') : null,
            // Una scadenza incerta non si scrive al cliente.
            $program->needsDeadlineCheck() ? null : 'Scadenza: '.lcfirst($program->deadlineText()).'.',
            'Se volete approfondirlo, rispondete «Mi interessa»: verifichiamo insieme se avete i requisiti.',
        ]));
    }

    /**
     * Per ogni azienda: si può avvisare, e se no perché.
     *
     * @param  Collection<int, Client>  $clients
     * @param  array<int, FitOutcome>  $outcomes  per id di azienda
     * @return array<int, array{selectable: bool, reason: string|null, news: array{id: int, text: string}|null}>
     */
    public function recipients(GrantProgram $program, Collection $clients, array $outcomes): array
    {
        $ids = $clients->pluck('id')->all();
        $program->loadMissing('windowChanges');

        $sent = GrantOpportunity::query()->where('grant_program_id', $program->id)->whereIn('client_id', $ids)->get()->keyBy('client_id');
        $practices = GrantApplication::query()->where('grant_program_id', $program->id)->whereIn('client_id', $ids)->pluck('client_id')->flip();
        $audience = $this->notifier->grantAudience($ids);

        $states = [];

        foreach ($clients as $client) {
            $opportunity = $sent->get($client->id);
            $news = $opportunity === null ? null : $this->news->since($program, $opportunity->sent_at);
            [$people, $listening] = $audience[$client->id] ?? [0, 0];

            $reason = match (true) {
                ($outcomes[$client->id] ?? FitOutcome::ToVerify) === FitOutcome::Incompatible => 'Non ha i requisiti.',
                ! Gate::allows('update', $client) => 'Non puoi scrivere a questa azienda.',
                $practices->has($client->id) => 'Ha già una pratica su questo bando.',
                $opportunity?->status === OpportunityStatus::Accettata => 'Ha già risposto che le interessa.',
                $opportunity?->status === OpportunityStatus::Scartata => 'Scartata dallo studio: '.$opportunity->discard_reason,
                $opportunity?->sent_at !== null && $news === null => 'Già avvisata il '.$opportunity->sent_at->format('d/m/Y').'.',
                $people === 0 => 'Nessuno entra nell\'area cliente.',
                $listening === 0 => 'Ha disattivato gli avvisi sui bandi.',
                default => null,
            };

            $states[$client->id] = ['selectable' => $reason === null, 'reason' => $reason, 'news' => $news];
        }

        return $states;
    }

    /**
     * Un'azienda. Chi chiama ha già controllato che si possa.
     *
     * Il blocco sulla riga tiene fuori il doppio clic: il secondo trova
     * l'avviso già mandato.
     *
     * @param  array<int, array<string, mixed>>  $reasons
     */
    public function send(GrantProgram $program, Client $client, User $actor, string $message, bool $email, array $reasons): bool
    {
        return DB::transaction(function () use ($program, $client, $actor, $message, $email, $reasons): bool {
            Client::query()->whereKey($client->id)->lockForUpdate()->first();

            $opportunity = GrantOpportunity::query()->firstOrCreate(
                ['client_id' => $client->id, 'grant_program_id' => $program->id],
                ['tenant_id' => $client->tenant_id, 'score' => 0, 'reasons' => $reasons, 'status' => OpportunityStatus::PropostaSistema, 'created_by' => $actor->id],
            );

            $news = $this->news->since($program, $opportunity->sent_at);

            if (($opportunity->sent_at !== null && $news === null)
                || in_array($opportunity->status, [OpportunityStatus::Accettata, OpportunityStatus::Scartata], true)) {
                return false;
            }

            if ($opportunity->status === OpportunityStatus::InviataCliente) {
                $this->opportunities->resend($opportunity, $actor, $message, $email, $news);

                return true;
            }

            if ($opportunity->status !== OpportunityStatus::ApprovataStaff) {
                $opportunity = $this->opportunities->approve($opportunity, $actor);
            }

            $this->opportunities->sendToClient($opportunity, $actor, $message, $email, $news);

            return true;
        });
    }
}
