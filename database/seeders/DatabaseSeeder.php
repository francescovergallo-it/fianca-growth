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
        ]);

        // Il bando di esempio NON entra nel seed di default: contiene
        // percentuali e soglie non verificate su fonte normativa, e in un
        // database reale sarebbe indistinguibile da un bando vero.
        // Si installa a richiesta:
        //   php artisan db:seed --class=Database\\Seeders\\MiniPiaExampleSeeder
    }
}
