<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SurveyQuestionSeeder extends Seeder
{
    public function run(): void
    {
        $areas = DB::table('survey_areas')->pluck('id', 'code');

        $questions = [
            ['area_code' => 'direzione', 'code' => 'DIR_001', 'question_text' => 'L\'azienda ha ruoli, responsabilita` e process owner formalizzati e aggiornati?', 'question_type' => 'yes_no_partial', 'is_critical' => true, 'sort_order' => 1, 'normative_ref' => 'UNI EN ISO 9001:2015'],
            ['area_code' => 'direzione', 'code' => 'DIR_002', 'question_text' => 'Sono definiti obiettivi misurabili con KPI e riesami periodici di direzione?', 'question_type' => 'scale_1_5', 'is_critical' => true, 'sort_order' => 2, 'normative_ref' => 'UNI EN ISO 9001:2015'],
            ['area_code' => 'direzione', 'code' => 'DIR_003', 'question_text' => 'Esiste un controllo di gestione con budget/consuntivi e indicatori di rischio?', 'question_type' => 'scale_1_5', 'is_critical' => true, 'sort_order' => 3, 'normative_ref' => 'ART. 2086 C.C.'],
            ['area_code' => 'marketing', 'code' => 'MKT_001', 'question_text' => 'La strategia marketing e` documentata e collegata agli obiettivi commerciali?', 'question_type' => 'yes_no_partial', 'is_critical' => true, 'sort_order' => 1, 'normative_ref' => 'UNI EN ISO 9001:2015'],
            ['area_code' => 'marketing', 'code' => 'MKT_002', 'question_text' => 'Lead, campagne e customer journey sono tracciati in CRM in modo strutturato?', 'question_type' => 'scale_1_5', 'is_critical' => true, 'sort_order' => 2, 'normative_ref' => 'UNI EN ISO 9001:2015'],
            ['area_code' => 'marketing', 'code' => 'MKT_003', 'question_text' => 'L\'azienda usa AI in marketing con regole, controllo qualita` e supervisione umana?', 'question_type' => 'yes_no_partial', 'is_critical' => true, 'sort_order' => 3, 'normative_ref' => 'ISO/IEC 42001:2023'],
            ['area_code' => 'tecnologie', 'code' => 'TEC_001', 'question_text' => 'Sono presenti policy di sicurezza IT, gestione accessi e backup testati?', 'question_type' => 'yes_no_partial', 'is_critical' => true, 'sort_order' => 1, 'normative_ref' => 'ISO/IEC 27001:2022'],
            ['area_code' => 'tecnologie', 'code' => 'TEC_002', 'question_text' => 'E\' presente un registro trattamenti GDPR aggiornato con basi giuridiche chiare?', 'question_type' => 'yes_no_partial', 'is_critical' => true, 'sort_order' => 2, 'normative_ref' => 'GDPR (UE 2016/679)'],
            ['area_code' => 'tecnologie', 'code' => 'TEC_003', 'question_text' => 'Sono gestite integrazioni dati e log operativi per audit e tracciabilita`?', 'question_type' => 'scale_1_5', 'is_critical' => true, 'sort_order' => 3, 'normative_ref' => 'UNI EN ISO 19011:2018'],
            ['area_code' => 'etico_umano', 'code' => 'ETI_001', 'question_text' => 'Sono previsti piani formativi periodici su processi, sicurezza, privacy e AI?', 'question_type' => 'scale_1_5', 'is_critical' => true, 'sort_order' => 1, 'normative_ref' => 'UNI EN ISO 9001:2015'],
            ['area_code' => 'etico_umano', 'code' => 'ETI_002', 'question_text' => 'Esistono codice etico, canale segnalazioni e gestione non conformita`?', 'question_type' => 'yes_no_partial', 'is_critical' => true, 'sort_order' => 2, 'normative_ref' => 'D.Lgs. 231/2001'],
            ['area_code' => 'etico_umano', 'code' => 'ETI_003', 'question_text' => 'Il cambiamento digitale e organizzativo e` accompagnato da piano di adozione?', 'question_type' => 'scale_1_5', 'is_critical' => true, 'sort_order' => 3, 'normative_ref' => 'ISO 56002:2019'],
        ];

        $rows = collect($questions)
            ->filter(fn (array $question): bool => isset($areas[$question['area_code']]))
            ->map(function (array $question) use ($areas): array {
                return [
                    'area_id' => $areas[$question['area_code']],
                    'code' => $question['code'],
                    'question_text' => $question['question_text'],
                    'question_type' => $question['question_type'],
                    'options' => null,
                    'normative_ref' => $question['normative_ref'],
                    'help_text' => null,
                    'is_critical' => $question['is_critical'],
                    'sort_order' => $question['sort_order'],
                ];
            })
            ->values()
            ->all();

        DB::table('survey_questions')->upsert(
            $rows,
            ['code'],
            ['area_id', 'question_text', 'question_type', 'options', 'normative_ref', 'help_text', 'is_critical', 'sort_order']
        );
    }
}
