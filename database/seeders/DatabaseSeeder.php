<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed reference data required in every environment.
     *
     * No user accounts or credentials are seeded. A Super Admin account is
     * created through a dedicated command in the authentication phase.
     */
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);
    }
}
