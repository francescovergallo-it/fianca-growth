<?php

namespace Database\Factories;

use App\Models\DocumentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentType>
 */
class DocumentTypeFactory extends Factory
{
    protected $model = DocumentType::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->lexify('tipo_?????'),
            'name' => fake()->words(2, true),
            'default_validity_days' => null,
            'is_base_document' => false,
            'requires_year' => false,
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    public function base(?int $validityDays = null): static
    {
        return $this->state(fn (): array => [
            'is_base_document' => true,
            'default_validity_days' => $validityDays,
        ]);
    }
}
