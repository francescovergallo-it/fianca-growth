<?php

namespace Database\Seeders;

use App\Models\NormativeReference;
use Illuminate\Database\Seeder;

/**
 * L'elenco comune delle norme per la pagina Conformità.
 *
 * Si può rilanciare: aggiorna le norme comuni e non tocca quelle aggiunte a
 * mano da uno studio, nemmeno se hanno lo stesso codice. Una norma tolta dal
 * file resta in tabella, perché una commessa potrebbe usarla.
 *
 *   php artisan db:seed --class=NormativeReferenceSeeder --force
 */
class NormativeReferenceSeeder extends Seeder
{
    public function run(): void
    {
        $data = json_decode(
            (string) file_get_contents(database_path('seeders/data/norme_conformita.json')),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        foreach ($data['norme'] as $norma) {
            NormativeReference::query()->updateOrCreate(
                ['tenant_id' => NormativeReference::PLATFORM, 'code' => $norma['code']],
                [
                    'name' => $norma['name'],
                    'description' => $norma['description'],
                    'category' => $norma['category'],
                    'applies_to' => $norma['applies_to'],
                    'is_mandatory' => $norma['mandatory'],
                    // Nessun filtro automatico: il settore del cliente è testo
                    // libero, e una parola diversa nasconderebbe la norma.
                    'applicable_sectors' => null,
                    'applicable_sizes' => null,
                ]
            );
        }
    }
}
