<?php

namespace Database\Seeders;

use Database\Seeders\Support\DemoFixtureData;
use Database\Seeders\Support\DemoSeederGuard;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        DemoSeederGuard::assertActive();
        foreach (['super_admin', 'admin', 'vet'] as $role) {
            DemoFixtureData::createUser($role, $role, $this->command);
        }
        foreach (range(1, 4) as $number) {
            DemoFixtureData::createUser('owner-'.$number, 'farm_owner', $this->command);
        }
    }
}
