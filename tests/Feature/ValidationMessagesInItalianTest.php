<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * I moduli senza messaggi scritti a mano rispondono comunque in italiano, con
 * il nome del campo e non con quello della colonna.
 */
class ValidationMessagesInItalianTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_client_form_answers_in_italian(): void
    {
        $this->actingAs($this->admin())
            ->post(route('clients.store'), [
                'company_size' => 'gigante',
                'vat_number' => str_repeat('1', 21),
                'pec' => 'non-una-pec',
                'sites_count' => 'due',
            ])
            ->assertSessionHasErrors([
                'company_name' => 'Il campo «ragione sociale» è obbligatorio.',
                'company_size' => 'Il valore scelto per «dimensione dell\'azienda» non è valido.',
                'vat_number' => 'Il numero massimo di caratteri del campo «partita IVA» è 20.',
                'pec' => 'Il campo «PEC» deve contenere un indirizzo email valido.',
                'sites_count' => 'Il campo «numero di sedi» deve essere un numero intero.',
            ]);
    }

    public function test_grant_form_names_nested_fields_and_saved_values_in_italian(): void
    {
        $this->actingAs($this->admin())
            ->post(route('grant-programs.store'), [
                'deadline_type' => 'fixed',
                'expense_categories' => [['code' => 'A']],
            ])
            ->assertSessionHasErrors([
                'window_closes_at' => 'Il campo «chiusura dello sportello» è obbligatorio quando «tipo di scadenza» è «Data certa».',
                'expense_categories.0.name' => 'Il campo «nome del capitolo di spesa» è obbligatorio.',
            ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }
}
