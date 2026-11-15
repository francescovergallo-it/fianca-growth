<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class NormativeReferenceSeeder extends Seeder
{
    public function run(): void
    {
        $jsonPath = storage_path('app/pan4a/normative/indice_norme.json');

        if (! file_exists($jsonPath)) {
            return;
        }

        $data = json_decode((string) file_get_contents($jsonPath), true);
        $norme = $data['norme'] ?? [];

        $rows = collect($norme)->map(function (array $norma): array {
            return [
                'code' => $norma['code'],
                'name' => $norma['name'] ?? $norma['code'],
                'description' => $norma['summary'] ?? null,
                'category' => $norma['category'] ?? 'altro',
                'applies_to_phases' => isset($norma['applies_to_phases']) ? json_encode($norma['applies_to_phases']) : null,
                'applicable_sectors' => isset($norma['applies_to_sectors']) ? json_encode($norma['applies_to_sectors']) : null,
                'applicable_sizes' => isset($norma['applies_to_sizes']) ? json_encode($norma['applies_to_sizes']) : null,
                'is_mandatory' => (bool) ($norma['mandatory'] ?? false),
            ];
        })->all();

        DB::table('normative_references')->upsert(
            $rows,
            ['code'],
            ['name', 'description', 'category', 'applies_to_phases', 'applicable_sectors', 'applicable_sizes', 'is_mandatory']
        );
    }
}
