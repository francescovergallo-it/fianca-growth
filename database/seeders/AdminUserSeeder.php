<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Account amministratore iniziale.
 *
 * Regole:
 * - l'email arriva da FIANCA_ADMIN_EMAIL, non è scritta nel codice;
 * - se la password non è configurata viene generata casuale e stampata una
 *   sola volta in console, con obbligo di cambio al primo accesso;
 * - un admin già esistente non viene mai sovrascritto nella password.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = (string) config('fianca.admin.email');

        if ($email === '') {
            $this->command?->error(
                'FIANCA_ADMIN_EMAIL non è impostata: nessun amministratore creato. '
                .'Aggiungila a .env e rilancia il seeder.'
            );

            return;
        }

        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null) {
            // Non si tocca la password di un account già attivo: prima
            // `updateOrCreate` la riscriveva a ogni esecuzione del seeder.
            $existing->forceFill([
                'role' => UserRole::Admin,
                'client_id' => null,
            ])->save();

            $this->command?->info("Amministratore già presente ({$email}): password invariata.");

            return;
        }

        $configuredPassword = (string) (config('fianca.admin.password') ?? '');
        $generated = $configuredPassword === '';
        $password = $generated ? Str::password(32) : $configuredPassword;

        User::create([
            'name' => (string) config('fianca.admin.name', 'Amministratore'),
            'email' => $email,
            'password' => Hash::make($password),
            'role' => UserRole::Admin,
            'client_id' => null,
            // Con password generata il cambio al primo accesso è obbligatorio.
            'must_change_password' => $generated,
        ]);

        if (! $generated) {
            $this->command?->info("Amministratore creato ({$email}) con la password configurata in .env.");

            return;
        }

        $this->command?->warn('Amministratore creato: '.$email);
        $this->command?->warn('Password generata (mostrata una sola volta, va cambiata al primo accesso):');
        $this->command?->line('    '.$password);
    }
}
