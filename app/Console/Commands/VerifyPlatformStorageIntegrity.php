<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('app:verify-platform-storage-integrity')]
#[Description('Verifica file critici storage e configurazioni sensibili')]
class VerifyPlatformStorageIntegrity extends Command
{
    public function handle(): int
    {
        // I percorsi `storage/app/pan4a/*` restano invariati: rinominarli
        // sposterebbe file già presenti sulle installazioni in uso.
        $this->line(sprintf(
            'Controllo integrita storage/configurazione %s...',
            config('fianca.product.name')
        ));
        $errors = [];
        $warnings = [];

        $requiredFiles = [
            'Normative index' => storage_path('app/pan4a/normative/indice_norme.json'),
            'Brand config' => storage_path('app/pan4a/branding/brand.json'),
            'Google service account' => base_path((string) env('GOOGLE_DRIVE_SERVICE_ACCOUNT_CREDENTIALS', '')),
        ];

        foreach ($requiredFiles as $label => $path) {
            if ($path === '' || $path === base_path('')) {
                $errors[] = "{$label}: path non configurato";

                continue;
            }

            if (! file_exists($path)) {
                $errors[] = "{$label}: file mancante ({$path})";

                continue;
            }

            $this->info("OK - {$label}");
        }

        $serviceAccountPath = (string) env('GOOGLE_DRIVE_SERVICE_ACCOUNT_CREDENTIALS', '');
        if ($serviceAccountPath !== '' && ! Str::contains($serviceAccountPath, 'storage/app/private/google')) {
            $warnings[] = 'GOOGLE_DRIVE_SERVICE_ACCOUNT_CREDENTIALS non punta a storage/app/private/google';
        }

        $geminiApiKey = (string) env('GEMINI_API_KEY', '');
        if (trim($geminiApiKey) === '') {
            $warnings[] = 'GEMINI_API_KEY non configurata';
        }

        // Prima stava nella cartella sopra il progetto; dal 29/11/2026 quella
        // cartella e' il progetto stesso, e il file finirebbe in storage/.
        $legacySensitivePath = storage_path('app/pan4a/google-service-account.json.json');
        if (file_exists($legacySensitivePath)) {
            $errors[] = 'Trovata la vecchia credenziale sensibile (va spostata o cancellata): '.$legacySensitivePath;
        }

        if ($warnings !== []) {
            $this->newLine();
            $this->warn('WARNINGS:');
            foreach ($warnings as $warning) {
                $this->line('- '.$warning);
            }
        }

        if ($errors !== []) {
            $this->newLine();
            $this->error('ERRORI BLOCCANTI:');
            foreach ($errors as $error) {
                $this->line('- '.$error);
            }

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Verifica completata: configurazione coerente.');

        return self::SUCCESS;
    }
}
