<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Documents\LetterheadService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Installa il logo di uno studio per la carta intestata.
 *
 * Convenzione invece di configurazione: il file va in
 * `storage/app/branding/<studio>.png` e viene trovato da solo. Un campo nelle
 * impostazioni con il percorso sarebbe una cosa in più da sbagliare, e il
 * giorno in cui il file si sposta resterebbe a puntare nel vuoto.
 *
 * Da riga di comando perché è un'operazione che si fa una volta per studio,
 * quando lo si attiva: una pagina di caricamento aperta una volta l'anno costa
 * più di quello che rende.
 */
#[Signature('fianca:studio-logo
    {file? : Percorso del file PNG, JPG o SVG}
    {--tenant= : Studio a cui assegnarlo (default: quello predefinito)}
    {--show : Mostra soltanto quale logo e\' in uso}')]
#[Description('Installa il logo di uno studio, usato nella carta intestata dei documenti')]
class StudioLogo extends Command
{
    public function handle(LetterheadService $letterhead): int
    {
        $tenantId = (string) ($this->option('tenant') ?: config('fianca.default_tenant', 'default'));

        if ($this->option('show')) {
            return $this->show($letterhead, $tenantId);
        }

        $origine = (string) $this->argument('file');

        if ($origine === '') {
            $this->error('Indica il file del logo, oppure usa --show per vedere quello in uso.');

            return self::FAILURE;
        }

        if (! is_file($origine)) {
            $this->error("File non trovato: {$origine}");

            return self::FAILURE;
        }

        $estensione = mb_strtolower(pathinfo($origine, PATHINFO_EXTENSION));

        if (! in_array($estensione, ['png', 'jpg', 'jpeg', 'svg'], true)) {
            $this->error('Formati ammessi: PNG, JPG, SVG. Un PDF o un DOCX non si incorporano in un documento.');

            return self::FAILURE;
        }

        if (! $this->tenantExists($tenantId)) {
            $this->error("Nessuno studio con identificatore «{$tenantId}». Vedi: php artisan fianca:tenants");

            return self::FAILURE;
        }

        /*
         * Si rimuovono le altre estensioni dello stesso studio.
         *
         * Senza, caricando un PNG dopo un SVG resterebbero entrambi, e a
         * vincere sarebbe quello che viene prima nell'ordine di ricerca —
         * cioè il vecchio, con il nuovo lì accanto che non compare mai.
         */
        foreach (['png', 'jpg', 'jpeg', 'svg'] as $vecchia) {
            Storage::disk('local')->delete($letterhead->logoPathFor($tenantId, $vecchia));
        }

        $destinazione = $letterhead->logoPathFor($tenantId, $estensione);

        Storage::disk('local')->put($destinazione, (string) file_get_contents($origine));

        $this->info(sprintf(
            'Logo installato per lo studio «%s» (%s).',
            $tenantId,
            $this->humanSize((int) filesize($origine))
        ));

        $this->line('Comparirà in testa ai documenti generati per quello studio.');

        return self::SUCCESS;
    }

    private function show(LetterheadService $letterhead, string $tenantId): int
    {
        $trovato = null;

        foreach (['png', 'jpg', 'jpeg', 'svg'] as $estensione) {
            $path = $letterhead->logoPathFor($tenantId, $estensione);

            if (Storage::disk('local')->exists($path)) {
                $trovato = $path;

                break;
            }
        }

        if ($trovato === null) {
            $this->warn(sprintf('Lo studio «%s» non ha un logo proprio.', $tenantId));
            $this->line('I documenti usano il logo generale della piattaforma, se esiste.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Studio «%s»: %s', $tenantId, $trovato));

        return self::SUCCESS;
    }

    private function tenantExists(string $tenantId): bool
    {
        // Senza la tabella (installazione appena migrata) non si blocca nulla.
        if (! Storage::disk('local')->exists('.')) {
            return true;
        }

        return Tenant::query()->whereKey($tenantId)->exists()
            || $tenantId === (string) config('fianca.default_tenant', 'default');
    }

    private function humanSize(int $bytes): string
    {
        return $bytes > 1024 * 1024
            ? round($bytes / 1024 / 1024, 1).' MB'
            : round($bytes / 1024).' KB';
    }
}
