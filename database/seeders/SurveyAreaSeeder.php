<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SurveyAreaSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('survey_areas')->upsert([
            ['code' => 'direzione', 'name' => 'Direzione', 'description' => 'Governance, assetti, controllo e pianificazione', 'sort_order' => 1],
            ['code' => 'marketing', 'name' => 'Marketing e Digitale', 'description' => 'Strategia, canali e strumenti digitali', 'sort_order' => 2],
            ['code' => 'tecnologie', 'name' => 'Tecnologie e Sicurezza', 'description' => 'Infrastruttura IT, integrazioni, sicurezza e GDPR', 'sort_order' => 3],
            ['code' => 'etico_umano', 'name' => 'Etico e Umano', 'description' => 'Clima, valori, formazione e responsabilita sociale', 'sort_order' => 4],
        ], ['code'], ['name', 'description', 'sort_order']);
    }
}
