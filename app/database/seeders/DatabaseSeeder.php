<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** La production démarre vide : le premier propriétaire se crée avec « php artisan domainpilot:user owner ». */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (config('domainpilot.demo')) {
            $this->call(DemoSeeder::class);
        }
    }
}
