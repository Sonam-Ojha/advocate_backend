<?php

namespace Database\Factories;

use App\Enums\CaseCategory;
use App\Enums\CasePriority;
use App\Enums\CaseStatus;
use App\Models\LegalCase;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only (never seeded into a real database).
 *
 * @extends Factory<LegalCase>
 */
class LegalCaseFactory extends Factory
{
    protected $model = LegalCase::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->lastName().' v. '.fake()->lastName(),
            'case_number' => 'CS '.fake()->numberBetween(1, 999).'/'.fake()->numberBetween(2018, 2026),
            'category' => CaseCategory::Civil,
            'status' => CaseStatus::Active,
            'priority' => CasePriority::Normal,
            'court_name' => 'District Court',
        ];
    }
}
