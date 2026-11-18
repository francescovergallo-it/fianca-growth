<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'role' => UserRole::Editor,
            'client_id' => null,
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function superadmin(): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => UserRole::Superadmin,
        ]);
    }

    public function supervisor(): static
    {
        return $this->state(fn (array $attributes): array => [
            'role' => UserRole::Supervisor,
        ]);
    }

    public function admin(): static
    {
        return $this->state(fn () => [
            'role' => UserRole::Admin,
        ]);
    }

    public function editor(): static
    {
        return $this->state(fn () => [
            'role' => UserRole::Editor,
        ]);
    }

    public function viewer(): static
    {
        return $this->state(fn () => [
            'role' => UserRole::Viewer,
        ]);
    }

    public function clientUser(?int $clientId = null): static
    {
        return $this->state(fn () => [
            'role' => UserRole::Client,
            'client_id' => $clientId,
        ]);
    }

    /**
     * Utente creato ma non ancora abilitato: nessun ruolo, nessun accesso.
     */
    public function withoutRole(): static
    {
        return $this->state(fn () => [
            'role' => null,
            'client_id' => null,
        ]);
    }
}
