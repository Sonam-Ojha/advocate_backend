<?php

namespace Database\Factories;

use App\Enums\HearingStatus;
use App\Models\Hearing;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only (never seeded into a real database). Set organization_id
 * and case_id (or use HearingSchedule in tests that need reminders).
 *
 * @extends Factory<Hearing>
 */
class HearingFactory extends Factory
{
    protected $model = Hearing::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'hearing_date' => now('Asia/Kolkata')->addDays(10)->toDateString(),
            'court_name' => 'District Court',
            'purpose' => 'Arguments',
            'status' => HearingStatus::Scheduled,
        ];
    }
}
