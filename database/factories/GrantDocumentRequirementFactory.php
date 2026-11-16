<?php

namespace Database\Factories;

use App\Enums\GrantPhase;
use App\Models\DocumentType;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GrantDocumentRequirement>
 */
class GrantDocumentRequirementFactory extends Factory
{
    protected $model = GrantDocumentRequirement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'grant_program_id' => GrantProgram::factory(),
            'document_type_id' => DocumentType::factory(),
            'phase' => GrantPhase::Application,
            'is_mandatory' => true,
            'scope' => GrantDocumentRequirement::SCOPE_SPECIFIC,
            'sort_order' => 0,
            'is_active' => true,
        ];
    }
}
