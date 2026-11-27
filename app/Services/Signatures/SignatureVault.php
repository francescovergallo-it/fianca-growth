<?php

namespace App\Services\Signatures;

use App\Enums\AuditAction;
use App\Models\Client;
use App\Models\SignatureAsset;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * L'archivio cifrato di timbri e firme grafiche dei clienti.
 *
 * Le regole del parere, tutte qui perché è l'unica porta:
 *
 * - il file si scrive CIFRATO (Crypt, con la chiave dell'applicazione): chi
 *   copia la cartella del disco copia byte illeggibili;
 * - non c'è nessun metodo che restituisca un indirizzo: l'immagine esce solo
 *   decifrata in memoria, verso il generatore di un modulo o verso
 *   l'anteprima per chi ha il permesso dedicato, e ogni lettura si registra;
 * - nessun metodo verso l'AI, e nessun campo per PIN, OTP o credenziali: la
 *   firma digitale non passa di qui;
 * - un tipo ha un solo esemplare attivo: caricarne uno nuovo revoca il vecchio,
 *   che resta (gli usi passati devono restare ricostruibili).
 */
class SignatureVault
{
    private const MIME_AMMESSI = ['image/png', 'image/jpeg'];

    private const MAX_BYTE = 2 * 1024 * 1024;

    public function __construct(private readonly AuditLogger $audit) {}

    public function enabled(): bool
    {
        return (bool) config('fianca.signature_module_enabled', false);
    }

    public function store(Client $cliente, string $tipo, UploadedFile $file, User $attore, string $via): SignatureAsset
    {
        if (! $this->enabled()) {
            throw new RuntimeException('La gestione di timbri e firme non è attiva.');
        }

        if (! array_key_exists($tipo, SignatureAsset::KINDS)) {
            throw new RuntimeException('Tipo non riconosciuto: si caricano solo timbro o firma.');
        }

        $percorso = $file->getRealPath() ?: $file->getPathname();
        $contenuto = (string) file_get_contents($percorso);

        // Il tipo REALE del file, non quello dichiarato.
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($contenuto);

        if (! in_array($mime, self::MIME_AMMESSI, true)) {
            throw new RuntimeException('Serve un\'immagine PNG o JPEG del timbro o della firma.');
        }

        if (strlen($contenuto) === 0 || strlen($contenuto) > self::MAX_BYTE) {
            throw new RuntimeException('L\'immagine deve pesare al massimo 2 MB.');
        }

        $disco = (string) config('finanza.documents.disk', 'local');
        $destinazione = sprintf('private/signatures/%d/%s.enc', $cliente->id, Str::ulid());

        // Cifrato prima di toccare il disco: in chiaro non esiste mai su file.
        Storage::disk($disco)->put($destinazione, Crypt::encryptString(base64_encode($contenuto)));

        return DB::transaction(function () use ($cliente, $tipo, $mime, $contenuto, $disco, $destinazione, $attore, $via): SignatureAsset {
            SignatureAsset::query()
                ->where('client_id', $cliente->id)
                ->where('kind', $tipo)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => Carbon::now(),
                    'revoked_by' => $attore->id,
                    'revoke_reason' => 'Sostituito da un caricamento più recente.',
                ]);

            $asset = SignatureAsset::query()->create([
                'tenant_id' => $cliente->tenant_id ?? 'default',
                'client_id' => $cliente->id,
                'kind' => $tipo,
                'disk' => $disco,
                'path' => $destinazione,
                'mime_type' => $mime,
                'size_bytes' => strlen($contenuto),
                'plain_sha256' => hash('sha256', $contenuto),
                'uploaded_via' => $via,
                'uploaded_by' => $attore->id,
            ]);

            $this->audit->log(AuditAction::SignatureAssetStored, $asset, [
                'kind' => $tipo,
                'via' => $via,
            ], $attore, $cliente->id);

            return $asset;
        });
    }

    /**
     * L'immagine decifrata, come data URI, per il generatore di un modulo o
     * per l'anteprima di chi ha il permesso. Ogni lettura si registra.
     */
    public function dataUri(SignatureAsset $asset, User $attore, string $perche): string
    {
        if (! $asset->isActive()) {
            throw new RuntimeException('Questo timbro o firma è stato revocato: non si usa più.');
        }

        $cifrato = Storage::disk($asset->disk)->get($asset->path);

        if (! is_string($cifrato) || $cifrato === '') {
            throw new RuntimeException('Il file di timbro o firma non si trova nell\'archivio.');
        }

        $base64 = Crypt::decryptString($cifrato);

        // L'impronta deve tornare: un file sostituito sul disco non si usa.
        if (! hash_equals($asset->plain_sha256, hash('sha256', (string) base64_decode($base64, true)))) {
            throw new RuntimeException('Il file di timbro o firma non corrisponde a quello caricato: non si usa.');
        }

        $this->audit->log(AuditAction::SignatureAssetViewed, $asset, ['purpose' => $perche], $attore, $asset->client_id);

        return 'data:'.$asset->mime_type.';base64,'.$base64;
    }

    public function revoke(SignatureAsset $asset, User $attore, string $motivo): SignatureAsset
    {
        if (! $asset->isActive()) {
            return $asset;
        }

        $asset->update([
            'revoked_at' => Carbon::now(),
            'revoked_by' => $attore->id,
            'revoke_reason' => trim($motivo) === '' ? 'Revocato.' : $motivo,
        ]);

        $this->audit->log(AuditAction::SignatureAssetRevoked, $asset, ['reason' => $motivo], $attore, $asset->client_id);

        return $asset->refresh();
    }
}
