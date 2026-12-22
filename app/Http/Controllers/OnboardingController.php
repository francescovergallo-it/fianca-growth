<?php

namespace App\Http\Controllers;

use App\Enums\OnboardingStatus;
use App\Models\Client;
use App\Models\ClientOnboarding;
use App\Rules\FourDigitYear;
use App\Services\Grants\OnboardingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Percorso di avvio di un nuovo cliente.
 *
 * La pagina mostra accanto allo stato interno il testo che legge il cliente:
 * «analisi_iniziale» non dice niente a un imprenditore, e vedere i due
 * affiancati è l'unico modo per accorgersi se il secondo è scritto male.
 */
class OnboardingController extends Controller
{
    public function __construct(private readonly OnboardingService $onboarding) {}

    public function show(Request $request, Client $client): Response
    {
        Gate::authorize('view', $client);

        $onboarding = ClientOnboarding::query()
            ->where('client_id', $client->id)
            ->with(['documents.documentType', 'documents.clientDocument', 'owner'])
            ->first();

        return Inertia::render('Clients/Onboarding/Show', [
            'client' => [
                'id' => $client->id,
                'company_name' => $client->company_name,
            ],
            'onboarding' => $onboarding === null ? null : array_merge(
                ['id' => $onboarding->id],
                $this->onboarding->summary($onboarding)
            ),
            'statusOptions' => OnboardingStatus::options(),
            // I testi per il cliente si mostrano allo staff: è l'unico modo
            // per accorgersi se uno dice qualcosa di sbagliato.
            'clientTexts' => collect(OnboardingStatus::cases())
                ->mapWithKeys(fn (OnboardingStatus $status): array => [
                    $status->value => [
                        'label' => $status->clientLabel(),
                        'description' => $status->clientDescription(),
                    ],
                ])->all(),
            'can' => ['manage' => Gate::allows('update', $client)],
        ]);
    }

    public function start(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $this->onboarding->start($client, $request->user());

        return back()->with(
            'success',
            'Percorso di avvio aperto, con la checklist dei documenti base. '
            .'Quelli già in archivio sono stati collegati.'
        );
    }

    public function advance(Request $request, Client $client, ClientOnboarding $onboarding): RedirectResponse
    {
        Gate::authorize('update', $client);

        abort_unless((int) $onboarding->client_id === (int) $client->id, 404);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(OnboardingStatus::class)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->onboarding->advance(
                $onboarding,
                OnboardingStatus::from($validated['status']),
                $request->user(),
                $validated['note'] ?? null
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Percorso aggiornato.');
    }

    /**
     * Lo studio conferma l'appuntamento.
     *
     * La data può essere diversa da quella proposta dal cliente: capita, e il
     * cliente vede quella confermata.
     */
    public function confirmAppointment(
        Request $request,
        Client $client,
        ClientOnboarding $onboarding
    ): RedirectResponse {
        Gate::authorize('update', $client);

        abort_unless((int) $onboarding->client_id === (int) $client->id, 404);

        $validated = $request->validate([
            'appointment_at' => ['nullable', 'date', new FourDigitYear],
        ]);

        try {
            $this->onboarding->confirmAppointment(
                $onboarding,
                $request->user(),
                isset($validated['appointment_at'])
                    ? Carbon::parse($validated['appointment_at'])
                    : null
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Appuntamento confermato.');
    }

    /**
     * Rilegge l'archivio e aggiorna la checklist.
     */
    public function refreshDocuments(Client $client, ClientOnboarding $onboarding): RedirectResponse
    {
        Gate::authorize('update', $client);

        abort_unless((int) $onboarding->client_id === (int) $client->id, 404);

        $updated = $this->onboarding->refreshDocuments($onboarding);

        return back()->with(
            'success',
            $updated > 0
                ? sprintf('Checklist aggiornata su %d documenti.', $updated)
                : 'Checklist già allineata all\'archivio.'
        );
    }
}
