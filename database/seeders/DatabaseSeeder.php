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
        ]);

        // Il bando di esempio NON entra nel seed di default: contiene
        // percentuali e soglie non verificate su fonte normativa, e in un
        // database reale sarebbe indistinguibile da un bando vero.
        // Si installa a richiesta:
        //   php artisan db:seed --class=Database\\Seeders\\MiniPiaExampleSeeder
    }
}
