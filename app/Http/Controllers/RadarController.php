<?php

namespace App\Http\Controllers;

use App\Enums\GrantDeadlineType;
use App\Exceptions\DuplicateGrantProgramException;
use App\Jobs\RadarCollectJob;
use App\Models\Client;
use App\Models\RadarFollow;
use App\Models\RadarItem;
use App\Models\RadarRun;
use App\Models\RadarSourceHealth;
use App\Models\User;
use App\Services\Grants\Fit\EligibilityCheck;
use App\Services\Grants\Fit\GrantRequirements;
use App\Services\Grants\GrantArea;
use App\Services\Radar\RadarEnricher;
use App\Services\Radar\RadarPromotionService;
use App\Services\Radar\RadarRunner;
use App\Services\Radar\RadarScoring;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * La coda del radar bandi: gli avvisi trovati sulle fonti pubbliche, da
 * guardare e da portare nel catalogo o scartare.
 */
class RadarController extends Controller
{
    /** @var Collection<int, Client>|null */
    private ?Collection $clients = null;

    private const REASON_NEEDED = 'Scrivi perché lo scarti: in riunione qualcuno lo chiederà.';

    public function __construct(
        private readonly RadarPromotionService $promotion,
        private readonly EligibilityCheck $eligibility,
        private readonly GrantArea $area,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', RadarItem::class);

        $view = (string) $request->query('view', 'coda');
        $category = (string) $request->query('category', '');
        $search = trim((string) $request->query('search', ''));
        $toCheck = $request->boolean('deadline_to_check');
        $stage = array_key_exists((string) $request->query('stage'), RadarFollow::STAGES) ? (string) $request->query('stage') : '';

        $scope = array_key_exists((string) $request->query('scope'), GrantArea::SCOPES) ? (string) $request->query('scope') : '';
        $region = in_array($request->query('region'), GrantArea::regions(), true) ? (string) $request->query('region') : '';

        $query = RadarItem::query()
            // Chi è già stato scelto per la riunione è uscito dalla coda.
            ->when($view === 'coda', fn ($q) => $q->open()->whereDoesntHave('follow'))
            ->when($view === 'riunione', fn ($q) => $q->whereDoesntHave('cataloguedProgram')
                ->whereHas('follow', fn ($f) => $f->when($stage !== '', fn ($s) => $s->where('stage', $stage), fn ($s) => $s->where('stage', '!=', RadarFollow::DISCARDED))))
            ->when($view === 'promossi', fn ($q) => $q->whereHas('cataloguedProgram'))
            ->when($view === 'scartati', fn ($q) => $q->where('status', RadarItem::STATUS_DISCARDED)->whereDoesntHave('cataloguedProgram'))
            ->when($view === 'scaduti', fn ($q) => $q->where('status', RadarItem::STATUS_EXPIRED)->whereDoesntHave('cataloguedProgram'))
            ->with(['cataloguedProgram', 'follow.decider:id,name'])
            ->when($category !== '', fn ($q) => $q->where('category', $category))
            ->when($toCheck, fn ($q) => $q->deadlineToCheck())
            ->when($search !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where('title', 'like', "%{$search}%")
                ->orWhere('source_name', 'like', "%{$search}%")));

        $areas = $this->area->filter(
            (clone $query)->without(['cataloguedProgram', 'follow'])->get(['id', 'source_key', 'level', 'title', 'sheet'])
                ->mapWithKeys(fn (RadarItem $item): array => [$item->id => $this->area->ofRadarItem($item)]),
            $scope, $region
        );

        $items = $query
            ->when($scope !== '' || $region !== '', fn ($q) => $q->whereIntegerInRaw('id', $areas['ids']))
            // In coda prima ciò che è cambiato o nuovo, poi il punteggio.
            ->orderByRaw("case status when 'aggiornato' then 0 when 'nuovo' then 1 else 2 end")
            ->orderByDesc('score')
            ->orderBy('deadline_on')
            ->paginate(25)
            ->withQueryString()
            // Il confronto con le aziende solo in riunione: è lì che serve per scegliere.
            ->through(fn (RadarItem $item): array => $this->row($item) + ['fit' => $view === 'riunione' ? $this->fit($item, $request->user()) : null]);

        $user = $request->user();

        return Inertia::render('Radar/Index', [
            'items' => $items,
            'filters' => ['view' => $view, 'category' => $category, 'search' => $search, 'deadline_to_check' => $toCheck, 'stage' => $stage, 'scope' => $scope, 'region' => $region],
            'areas' => ['labels' => GrantArea::SCOPES, 'scopes' => (object) $areas['scopes'], 'regions' => (object) $areas['regions']],
            'stages' => RadarFollow::STAGES,
            'stageCounts' => (object) RadarFollow::query()
                ->whereHas('radarItem', fn ($q) => $q->whereDoesntHave('cataloguedProgram'))
                ->selectRaw('stage, count(*) as n')->groupBy('stage')->pluck('n', 'stage')->all(),
            'categories' => collect(RadarScoring::CATEGORIES)
                ->mapWithKeys(fn (array $c): array => [$c[0] => $c[1]])
                ->put('altro', 'Altre misure'),
            'counts' => [
                'coda' => RadarItem::query()->open()->whereDoesntHave('follow')->count(),
                'nuovi' => RadarItem::query()->whereIn('status', [RadarItem::STATUS_NEW, RadarItem::STATUS_UPDATED])->count(),
                'da_verificare' => RadarItem::query()->open()->deadlineToCheck()->count(),
                'in_scadenza' => RadarItem::query()->open()
                    ->whereNotNull('deadline_on')
                    ->whereBetween('deadline_on', [now()->toDateString(), now()->addDays(30)->toDateString()])
                    ->count(),
            ],
            'lastRun' => ($run = RadarRun::query()->whereNotNull('finished_at')->latest('started_at')->first()) === null ? null : [
                'started_at' => $run->started_at->toDateTimeString(),
                'sources_ok' => $run->sources_ok,
                'sources_failed' => $run->sources_failed,
                'new_items' => $run->new_items,
                'updated_items' => $run->updated_items,
            ],
            'runningSince' => RadarRun::current()?->started_at->toDateTimeString(),
            'sources' => $this->sources(),
            'can' => [
                'review' => $user !== null && $user->isStaff() && $user->canWrite(),
                'promote' => $user !== null && $user->canAdminister(),
            ],
        ]);
    }

    public function show(RadarItem $radarItem): Response
    {
        Gate::authorize('view', $radarItem);

        // Aprirla vuol dire averla vista: esce dai «nuovi».
        if (Gate::allows('review', $radarItem)) {
            $this->promotion->markSeen($radarItem);
        }

        return Inertia::render('Radar/Show', [
            'item' => $this->row($radarItem->fresh(['cataloguedProgram', 'reviewer', 'follow.decider']) ?? $radarItem) + [
                'summary' => $radarItem->summary,
                'body_excerpt' => $radarItem->body !== null ? mb_substr($radarItem->body, 0, 3000) : null,
                'score_detail' => $radarItem->score_detail,
                'sheet' => $radarItem->sheet,
                'sheet_generated_at' => $radarItem->sheet_generated_at?->toDateTimeString(),
                'discard_reason' => $radarItem->discard_reason,
                'reviewer' => $radarItem->reviewer?->name,
                'reviewed_at' => $radarItem->reviewed_at?->toDateTimeString(),
                'first_seen_at' => $radarItem->first_seen_at?->toDateTimeString(),
                'last_changed_at' => $radarItem->last_changed_at?->toDateTimeString(),
            ],
            'stages' => RadarFollow::STAGES,
            'fit' => $this->fit($radarItem, request()->user()),
            'draft' => $radarItem->statusHere() === RadarItem::STATUS_PROMOTED ? null : $this->promotion->draft($radarItem),
            'can' => [
                'review' => Gate::allows('review', $radarItem),
                'promote' => Gate::allows('promote', $radarItem),
            ],
        ]);
    }

    public function promote(Request $request, RadarItem $radarItem): RedirectResponse
    {
        Gate::authorize('promote', $radarItem);

        try {
            $program = $this->promotion->promote($radarItem, $request->user(), $request->boolean('confirm_duplicate'));
        } catch (DuplicateGrantProgramException $e) {
            return back()->with('duplicates', $e->duplicates);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('grant-programs.edit', $program)
            ->with('success', 'Bozza creata nel catalogo, da validare e spenta: completala leggendo l\'Avviso, poi attivala.');
    }

    /**
     * «Fai il giro adesso»: lo stesso giro delle 06:40, in coda.
     *
     * Solo chi amministra: ogni giro interroga trenta siti della PA e paga
     * le schede del modello.
     */
    public function run(Request $request): RedirectResponse
    {
        Gate::authorize('promote', new RadarItem);

        if (RadarRun::current() !== null || ! Cache::lock(RadarRunner::LOCK)->get(fn (): bool => true)) {
            return back()->with('error', 'Un giro del radar è già in corso: aspetta che finisca, la pagina si aggiorna da sola.');
        }

        dispatch((new RadarCollectJob($request->user()?->id))->conAiDiChiLoChiede());

        return back()->with('success', 'Giro del radar avviato. Dura qualche minuto: gli avvisi nuovi compaiono qui quando ha finito.');
    }

    /**
     * Le scelte sulla coda, più avvisi alla volta: portarli nel catalogo
     * (admin) o scartarli (chi scrive). Ogni avviso va per conto suo: uno
     * che non si può portare non blocca gli altri, e il messaggio dice quali.
     */
    public function bulk(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:promote,discard'],
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
            'reason' => ['required_if:action,discard', 'nullable', 'string', 'max:1000'],
        ], ['reason.required_if' => self::REASON_NEEDED]);

        $items = RadarItem::query()->whereIn('id', $data['ids'])->get();
        $done = 0;
        $skipped = [];

        foreach ($items as $item) {
            $ability = $data['action'] === 'promote' ? 'promote' : 'review';
            Gate::authorize($ability, $item);

            try {
                $data['action'] === 'promote'
                    ? $this->promotion->promote($item, $request->user())
                    : $this->promotion->discard($item, $request->user(), $data['reason'] ?? null);
                $done++;
            } catch (RuntimeException $e) {
                $skipped[] = '«'.mb_strimwidth($item->title, 0, 60, '…').'»: '.$e->getMessage();
            }
        }

        $message = $data['action'] === 'promote'
            ? ($done === 1 ? '1 avviso portato nel catalogo' : "{$done} avvisi portati nel catalogo").', come bozze da validare e spente: completale e attivale dalla scheda del bando.'
            : ($done === 1 ? '1 avviso scartato.' : "{$done} avvisi scartati.");

        return back()
            ->with('success', $message)
            ->with('error', $skipped === [] ? null : 'Non fatti: '.implode(' · ', $skipped));
    }

    public function discard(Request $request, RadarItem $radarItem): RedirectResponse
    {
        Gate::authorize('review', $radarItem);

        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], ['reason.required' => self::REASON_NEEDED]);

        try {
            $this->promotion->discard($radarItem, $request->user(), $data['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('radar.index')->with('success', 'Avviso scartato.');
    }

    public function restore(Request $request, RadarItem $radarItem): RedirectResponse
    {
        Gate::authorize('review', $radarItem);

        try {
            $this->promotion->restore($radarItem, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Avviso rimesso in coda.');
    }

    /** «Segui»: conserva l'avviso, e dice a che punto è per la riunione. */
    public function follow(Request $request, RadarItem $radarItem): RedirectResponse
    {
        Gate::authorize('review', $radarItem);

        $data = $request->validate([
            // Lo scarto ha la sua strada, con il motivo obbligatorio.
            'stage' => ['required', 'in:'.implode(',', array_diff(array_keys(RadarFollow::STAGES), [RadarFollow::DISCARDED]))],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->promotion->follow($radarItem, $data['stage'], $data['note'] ?? null, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Avviso seguito: lo trovi in «Per la riunione», alla voce «'.RadarFollow::STAGES[$data['stage']].'».');
    }

    public function unfollow(RadarItem $radarItem): RedirectResponse
    {
        Gate::authorize('review', $radarItem);

        $this->promotion->unfollow($radarItem);

        return back()->with('success', 'Non lo segui più: l\'avviso torna fra quelli da guardare.');
    }

    /**
     * Quante aziende dello studio potrebbero partecipare. Nullo se della
     * pagina non si è ancora letto nessun requisito.
     *
     * @return array<string, int>|null
     */
    private function fit(RadarItem $item, User $user): ?array
    {
        $requirements = $item->cataloguedProgram !== null
            ? GrantRequirements::fromProgram($item->cataloguedProgram)
            : GrantRequirements::fromRadar($item);

        // Le stesse aziende per tutte le righe della pagina.
        return $requirements === null ? null : $this->eligibility->count($this->clients ??= $this->eligibility->clientsFor($user), $requirements);
    }

    /**
     * La scheda chiesta a mano, per una voce sotto la soglia automatica.
     */
    public function enrich(Request $request, RadarItem $radarItem, RadarEnricher $enricher): RedirectResponse
    {
        Gate::authorize('review', $radarItem);

        $sheet = $enricher->sheet($radarItem, $request->user());

        return isset($sheet['errore'])
            ? back()->with('error', 'Scheda non generata: '.$sheet['errore'].'.')
            : back()->with('success', 'Scheda generata. È estratta dal testo della pagina: verificala sull\'Avviso.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(RadarItem $item): array
    {
        return [
            'id' => $item->id,
            'title' => $item->title,
            'url' => $item->url,
            'source_name' => $item->source_name,
            'level' => $item->level,
            'area' => $this->area->label($this->area->ofRadarItem($item)),
            'published_on' => $item->published_on?->toDateString(),
            'deadline_on' => $item->deadline_on?->toDateString(),
            'days_to_deadline' => $item->daysToDeadline(),
            'until_exhausted' => $item->deadline_type === GrantDeadlineType::UntilExhausted,
            'needs_deadline_check' => $item->needsDeadlineCheck(),
            'themes' => array_map(fn (string $t): string => RadarScoring::THEME_LABELS[$t] ?? $t, (array) $item->themes),
            'category' => RadarScoring::categoryLabel($item->category),
            'score' => $item->score,
            'notice_status' => $item->notice_status,
            'status' => $item->statusHere(),
            'budget' => is_array($item->sheet) && is_scalar($item->sheet['dotazione_finanziaria'] ?? null) ? (string) $item->sheet['dotazione_finanziaria'] : null,
            'follow' => $item->follow === null ? null : [
                'stage' => $item->follow->stage,
                'label' => RadarFollow::STAGES[$item->follow->stage] ?? $item->follow->stage,
                'note' => $item->follow->note,
                'by' => $item->follow->decider?->name,
                'at' => $item->follow->updated_at?->toDateString(),
            ],
            'has_sheet' => $item->sheet_generated_at !== null && ! isset($item->sheet['errore']),
            'grant_program_id' => $item->cataloguedProgram?->id,
            'grant_program_name' => $item->cataloguedProgram?->name,
        ];
    }

    /**
     * Lo stato delle fonti: una fonte che fallisce tre volte di fila va
     * guardata, il sito è probabilmente cambiato.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sources(): array
    {
        $health = RadarSourceHealth::query()->get()->keyBy('source_key');

        return collect((array) config('radar.sources', []))
            ->map(function (array $source, string $key) use ($health): array {
                // Una fonte appena aggiunta non ha ancora fatto un giro.
                $h = $health->get($key);

                return [
                    'key' => $key,
                    'name' => $source['name'] ?? $key,
                    'level' => $source['level'] ?? null,
                    'type' => $source['type'] ?? null,
                    'active' => (bool) ($source['active'] ?? true),
                    'last_success_at' => $h?->last_success_at?->toDateTimeString(),
                    'last_error_at' => $h?->last_error_at?->toDateTimeString(),
                    'message' => $h?->message,
                    'failures' => (int) ($h->consecutive_failures ?? 0),
                ];
            })
            ->values()
            ->all();
    }
}
