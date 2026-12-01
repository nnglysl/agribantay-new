<?php

namespace Database\Seeders;

use Database\Seeders\Support\DemoFixtureData;
use Database\Seeders\Support\DemoSeederGuard;
use Illuminate\Database\Seeder;

class FarmSeeder extends Seeder
{
    public function run(): void
    {
        DemoSeederGuard::assertActive();
        foreach (range(1, 4) as $number) {
            DemoFixtureData::createFarm($number, $number <= 2 ? 'Medium' : 'Small',
                $number === 4 ? 'Deactivated' : 'Active');
        }
    }
}
