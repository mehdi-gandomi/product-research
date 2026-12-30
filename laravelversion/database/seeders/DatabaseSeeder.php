<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Sample data is a local/demo convenience, never seeded in production.
        if (app()->environment(['local', 'testing'])) {
            $this->call(DemoShopSeeder::class);
        }
    }
}
