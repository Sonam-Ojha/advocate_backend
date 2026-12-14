<?php

namespace Database\Factories;

use App\Enums\ClientType;
use App\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Test data only (never seeded into a real database).
 *
 * @extends Factory<Client>
 */
class ClientFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => ClientType::Individual,
            'name' => fake()->name(),
            'phone' => '+9198'.fake()->unique()->numerify('########'),
            'email' => fake()->unique()->safeEmail(),
            'city' => fake()->city(),
            'preferred_locale' => 'en',
        ];
    }
}
