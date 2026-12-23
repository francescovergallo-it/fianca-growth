<?php

namespace App\Services\Drive;

use App\Jobs\RemoveFileFromDrive;
use App\Models\Client;
use App\Models\ClientDocument;
use App\Models\DriveCopy;
use App\Models\Expense;
use App\Models\GrantApplication;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Toglie dal Drive le copie dei file eliminati in Growth.
 *
 * Solo le copie fatte da Growth: un file arrivato dal Drive è l'originale di
 * qualcun altro. La copia va nel cestino del Drive, non si elimina per sempre:
 * basta un ruolo più basso, e un errore si rimedia.
 */
class DriveCopyRemover
{
    public function __construct(
        private readonly DriveCopyService $copies,
        private readonly DriveFolderProvisioner $folders,
        private readonly GoogleDriveUploader $uploader,
    ) {}

    /**
     * Allinea le copie a un'eliminazione o a un ripristino. Non solleva mai:
     * l'eliminazione in Growth non dipende dal Drive.
     */
    public function sync(ClientDocument|Expense|Client|GrantApplication $model): void
    {
        try {
            $this->copiesOf($model)->lazyById(100)->each(function (DriveCopy $copy): void {
                if ($copy->isOrphan()) {
                    $this->withdraw($copy);

                    return;
                }

                $source = $copy->sourceWithTrashed();

                if ($source !== null && $copy->isBeingRemoved()) {
                    $this->copies->request($source);
                }
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Mette in coda la rimozione. Falso se non c'è niente da togliere.
     */
    public function withdraw(DriveCopy $copy): bool
    {
        if (in_array($copy->status, [DriveCopy::FROM_DRIVE, DriveCopy::REMOVED], true)) {
            return false;
        }

        $copy->fill(['status' => DriveCopy::REMOVING, 'error' => null]);
        $copy->updated_at = Carbon::now();
        $copy->save();

        RemoveFileFromDrive::dispatch($copy->id)->afterCommit();

        return true;
    }

    /**
     * Toglie il file. Va chiamata nello studio della copia.
     *
     * @throws RuntimeException con un motivo leggibile
     * @throws LockTimeoutException se lo stesso contenuto sta salendo adesso
     */
    public function remove(DriveCopy $copy): void
    {
        // Ripristinato nel frattempo: la copia serve ancora.
        if ($copy->status !== DriveCopy::REMOVING) {
            return;
        }

        // L'impronta si scrive prima dell'invio: senza, non è mai partito niente.
        if ($copy->content_hash === null && $copy->drive_file_id === null) {
            $this->markRemoved($copy);

            return;
        }

        $problem = $this->folders->readinessProblem();

        if ($problem !== null) {
            throw new RuntimeException($problem);
        }

        Cache::lock($copy->contentLockKey(), 120)->block(15, function () use ($copy): void {
            // La ricerca viene prima: se il Drive non è raggiungibile fallisce
            // qui, e un «non trovato» sul file vuol dire davvero che non c'è.
            $found = $copy->content_hash !== null ? $this->uploader->findByHash($copy->content_hash) : [];
            $ids = array_values(array_unique(array_filter([$copy->drive_file_id, ...$found])));
            $used = $this->stillUsed($copy, $ids);
            $missing = false;

            foreach (array_diff($ids, $used->pluck('drive_file_id')->all()) as $id) {
                $missing = ! $this->uploader->trash($id) || $missing;
            }

            $this->handOver($copy, $used);
            $this->markRemoved($copy, $missing ? 'Sul Drive non c\'era già più.' : null);
        });
    }

    /**
     * Le rimozioni non riuscite, da mostrare a chi può riprovare.
     *
     * @param  callable(Client): bool  $canSee
     * @return array<int, array{id: int, title: string, client: string, error: string|null}>
     */
    public function problems(callable $canSee, ?Client $client = null): array
    {
        $query = $client === null ? DriveCopy::query() : $this->copiesOf($client);

        return $query->where('status', DriveCopy::NOT_REMOVED)->latest('updated_at')->limit(50)->get()
            ->map(function (DriveCopy $copy) use ($canSee): ?array {
                $owner = $copy->clientWithTrashed();

                if ($owner === null || ! $canSee($owner)) {
                    return null;
                }

                $source = $copy->sourceWithTrashed();

                return [
                    'id' => $copy->id,
                    'title' => $source instanceof ClientDocument
                        ? (string) ($source->title ?: $source->original_filename)
                        : (string) ($source?->original_filename ?: 'Fattura'),
                    'client' => $owner->company_name,
                    'error' => $copy->error,
                ];
            })->filter()->values()->all();
    }

    /**
     * Le copie che riguardano il modello, comprese quelle di file già eliminati.
     *
     * @return Builder<DriveCopy>
     */
    private function copiesOf(ClientDocument|Expense|Client|GrantApplication $model): Builder
    {
        $applications = GrantApplication::query()->withoutGlobalScopes()->select('id');
        $expenses = Expense::query()->withoutGlobalScopes()->select('id');
        $documents = ClientDocument::query()->withoutGlobalScopes()->select('id');

        match (true) {
            $model instanceof ClientDocument => [$documents->whereKey($model->id), $expenses->whereRaw('1 = 0')],
            $model instanceof Expense => [$documents->whereRaw('1 = 0'), $expenses->whereKey($model->id)],
            $model instanceof GrantApplication => [
                $documents->whereRaw('1 = 0'),
                $expenses->where('grant_application_id', $model->id),
            ],
            default => [
                $documents->where('client_id', $model->id),
                $expenses->whereIn('grant_application_id', $applications->where('client_id', $model->id)),
            ],
        };

        // Un file eliminato per sempre non ha più la sua riga: si cerca per id.
        $direct = $model instanceof ClientDocument || $model instanceof Expense;

        return DriveCopy::query()->withoutGlobalScopes()->where(fn (Builder $query) => $direct
            ? $query->where('source_type', $model->getMorphClass())->where('source_id', $model->id)
            : $query
                ->where(fn (Builder $inner) => $inner
                    ->where('source_type', (new ClientDocument)->getMorphClass())->whereIn('source_id', $documents))
                ->orWhere(fn (Builder $inner) => $inner
                    ->where('source_type', (new Expense)->getMorphClass())->whereIn('source_id', $expenses)));
    }

    /**
     * Le altre copie, di file ancora in Growth, che usano gli stessi file.
     *
     * @param  array<int, string>  $ids
     * @return Collection<int, DriveCopy>
     */
    private function stillUsed(DriveCopy $copy, array $ids): Collection
    {
        return DriveCopy::query()->withoutGlobalScopes()
            ->whereIn('drive_file_id', $ids)
            ->whereKeyNot($copy->id)
            ->whereIn('status', [DriveCopy::COPIED, DriveCopy::FROM_DRIVE])
            ->get()
            ->reject(fn (DriveCopy $other): bool => $other->isOrphan())
            ->values();
    }

    /**
     * Una nostra copia può essere stata scelta dal Drive per un altro
     * documento: passa a lui, così quando si elimina anche quello va via.
     *
     * @param  Collection<int, DriveCopy>  $used
     */
    private function handOver(DriveCopy $copy, Collection $used): void
    {
        $heirs = $used->where('drive_file_id', $copy->drive_file_id);

        if ($copy->drive_file_id !== null && $heirs->isNotEmpty() && ! $heirs->contains('status', DriveCopy::COPIED)) {
            $heirs->first()->update([
                'status' => DriveCopy::COPIED,
                'content_hash' => $copy->content_hash,
                'copied_at' => $copy->copied_at,
            ]);
        }
    }

    private function markRemoved(DriveCopy $copy, ?string $note = null): void
    {
        // Solo se nel frattempo non è stato ripristinato.
        DriveCopy::query()->withoutGlobalScopes()
            ->whereKey($copy->id)
            ->where('status', DriveCopy::REMOVING)
            ->update(['status' => DriveCopy::REMOVED, 'error' => $note, 'drive_file_id' => null]);
    }
}
