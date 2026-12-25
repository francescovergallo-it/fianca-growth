<?php

namespace App\Http\Controllers;

use App\Enums\GrantProgramStatus;
use App\Jobs\CheckGrantProgramSources;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\GrantProgramSource;
use App\Models\User;
use App\Services\Grants\Sources\GrantSourceReview;
use App\Services\Grants\Sources\GrantSourceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Le fonti ufficiali di un bando: che cosa dicono, e che cosa farne.
 */
class GrantSourceController extends Controller
{
    public function __construct(private readonly GrantSourceService $sources) {}

    /** @return array<string, mixed> */
    public static function state(GrantProgram $program): array
    {
        $review = app(GrantSourceReview::class);
        $sources = $review->sources($program);
        $readers = User::query()->whereKey($sources->pluck('read_by')->filter()->all())->pluck('name', 'id');
        $summary = $review->summary($program);

        return [
            'conflict' => $summary['conflict'],
            'has_applications' => GrantApplication::query()->where('grant_program_id', $program->id)->exists(),
            'items' => $sources->map(fn (GrantProgramSource $source): array => [
                'id' => $source->id,
                'name' => $source->name,
                'role_label' => GrantProgramSource::ROLES[$source->role] ?? $source->role,
                'url' => $source->url,
                'is_manual' => $source->is_manual,
                'is_active' => $source->is_active,
                'status_label' => $source->read_status?->label(),
                'deadline' => $source->read_deadline?->format('d/m/Y') ?? ($source->read_exhaustion ? 'Fino a esaurimento delle risorse' : null),
                'excerpt' => $source->read_excerpt,
                'read_by' => $readers[$source->read_by] ?? null,
                'last_checked_at' => $source->last_checked_at?->toIso8601String(),
                'last_success_at' => $source->last_success_at?->toIso8601String(),
                'error' => $source->last_error,
                'token' => $source->readingToken(),
                'kept' => $source->isDismissed(),
                'proposal' => ($proposal = $review->proposal($program, $source)) === null ? null : [
                    'reopening' => $proposal['reopening'],
                    'differences' => $proposal['differences'],
                ],
                'text_changes' => $source->is_active ? ($source->text_changes ?? []) : [],
            ])->values()->all(),
            'roles' => GrantProgramSource::ROLES,
            'statuses' => array_diff_key(GrantProgramStatus::options(), [GrantProgramStatus::ToVerify->value => true]),
            'portals' => config('radar.portals', []),
            'previous_edition' => $program->previousEdition?->only(['id', 'name', 'edition']),
            'next_editions' => $program->nextEditions()->get(['id', 'name', 'edition'])->map->only(['id', 'name', 'edition'])->all(),
        ];
    }

    public function store(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', Rule::in(array_keys(GrantProgramSource::ROLES))],
            'url' => ['required', 'string', 'max:2048', 'url:http,https',
                Rule::unique('grant_program_sources', 'url')->where('grant_program_id', $grantProgram->id)],
            'is_manual' => ['boolean'],
        ], ['url.unique' => 'Questa pagina è già fra le fonti del bando.'], ['name' => 'nome', 'role' => 'tipo', 'url' => 'indirizzo']);

        $grantProgram->sources()->create($data + ['tenant_id' => $grantProgram->tenant_id]);

        return back()->with('success', ($data['is_manual'] ?? false)
            ? 'Fonte aggiunta: quando la guardi, scrivi qui che cosa dice.'
            : 'Fonte aggiunta. Si legge al prossimo controllo, oppure con «Controlla ora».');
    }

    public function check(GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        CheckGrantProgramSources::dispatch($grantProgram->id);

        return back()->with('success', 'Controllo avviato: fra poco vedi l\'esito qui sotto.');
    }

    public function destroy(GrantProgram $grantProgram, int $source): RedirectResponse
    {
        $row = $this->source($grantProgram, $source);
        $row->delete();
        $this->sources->syncAlerts($row);

        return back()->with('success', 'Fonte tolta. Quello che ha detto finora resta nello storico.');
    }

    public function read(Request $request, GrantProgram $grantProgram, int $source): RedirectResponse
    {
        $row = $this->source($grantProgram, $source);

        $data = $request->validate([
            'status' => ['nullable', 'required_without:deadline', Rule::enum(GrantProgramStatus::class)->except([GrantProgramStatus::ToVerify])],
            'deadline' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], ['status.required_without' => 'Scrivi almeno lo stato o la scadenza che hai letto.'], ['status' => 'stato', 'deadline' => 'scadenza', 'note' => 'nota']);

        $this->sources->readByHand($row, $request->user(), $data['status'] ?? null, $data['deadline'] ?? null, $data['note'] ?? null);

        return back()->with('success', 'Lettura registrata. Il bando non è cambiato.');
    }

    public function follow(Request $request, GrantProgram $grantProgram, int $source): RedirectResponse
    {
        $row = $this->source($grantProgram, $source);
        $only = $request->validate(['only' => ['nullable', 'array'], 'only.*' => [Rule::in(['status', 'deadline'])]])['only'] ?? null;
        $this->sources->follow($row, $request->user(), $this->token($request), $only);

        return back()->with('success', 'Bando aggiornato con i dati della fonte. Le pratiche non sono cambiate.');
    }

    public function keep(Request $request, GrantProgram $grantProgram, int $source): RedirectResponse
    {
        $row = $this->source($grantProgram, $source);
        $this->sources->keep($row, $this->token($request));

        return back()->with('success', 'Il bando resta com\'è. Ti avviso se la fonte dirà qualcosa di nuovo.');
    }

    public function acknowledge(GrantProgram $grantProgram, int $source): RedirectResponse
    {
        $this->sources->acknowledgeChanges($this->source($grantProgram, $source));

        return back()->with('success', 'Novità segnate come viste.');
    }

    public function edition(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);
        Gate::authorize('create', GrantProgram::class);

        $data = $request->validate(['edition' => ['required', 'string', 'max:100']], [], ['edition' => 'edizione']);
        $new = $this->sources->newEdition($grantProgram, $request->user(), $data['edition']);

        return redirect()->route('grant-programs.show', $new)->with('success', 'Nuova edizione creata, spenta e da validare. '
            .'È una copia: controlla regole, dotazione e requisiti sull\'avviso nuovo, che ora viene scaricato e letto. Le pratiche restano sull\'edizione di prima.'
            .($grantProgram->supplier_release_file_path === null ? '' : ' Il modello di liberatoria va ricaricato.'));
    }

    private function source(GrantProgram $program, int $id): GrantProgramSource
    {
        Gate::authorize('update', $program);

        return $program->sources()->findOrFail($id);
    }

    private function token(Request $request): string
    {
        return $request->validate(['token' => ['required', 'string', 'size:64']])['token'];
    }
}
