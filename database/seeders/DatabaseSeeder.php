<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            AdminUserSeeder::class,
            SurveyAreaSeeder::class,
            SurveyQuestionSeeder::class,
            NormativeReferenceSeeder::class,
            DocumentTypeSeeder::class,

            // I modelli di attività dell'istruttoria entrano nel seed di
            // default - al contrario del bando di esempio qui sotto - perché
            // non contengono niente di normativo: sono sei attività comuni a
            // quasi ogni pratica, con pesi e giorni da calibrare. Sbagliati
            // non producono conseguenze, producono scadenze da correggere;
            // assenti, la generazione delle attività non parte affatto.
            WorkItemTemplateSeeder::class,

            /*
             * La STRUTTURA della tassonomia delle spese e i tipi di titolo
             * abilitativo entrano nel seed di default.
             *
             * Come i modelli di attivita', e per lo stesso motivo: non
             * contengono niente di normativo. La tassonomia ha otto categorie
             * e una o due sottocategorie d'esempio, tutte «da validare», e il
             * censimento vero lo compila la consulente; i tipi di titolo sono
             * sigle con la loro spiegazione, e i giorni tipici sono
             * dichiarati come indicazioni.
             *
             * Assenti, pero', la classificazione delle spese non si appoggia
             * a niente e i suggerimenti dei titoli non partono: un catalogo
             * vuoto non e' prudenza, e' una funzione che non si accende.
             */
            ExpenseTaxonomySeeder::class,
            TechnicalRequirementTypeSeeder::class,
        ]);

        // Il bando di esempio NON entra nel seed di default: contiene
        // percentuali e soglie non verificate su fonte normativa, e in un
        // database reale sarebbe indistinguibile da un bando vero.
        // Si installa a richiesta:
        //   php artisan db:seed --class=Database\\Seeders\\MiniPiaExampleSeeder
    }
}
