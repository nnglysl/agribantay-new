<?php

namespace Database\Seeders;

use Database\Seeders\Support\DemoFixtureData;
use Database\Seeders\Support\DemoSeederGuard;
use Illuminate\Database\Seeder;

class AdditionalFarmSeeder extends Seeder
{
    public function run(): void
    {
        DemoSeederGuard::assertActive();
        // Optional extra scenarios within the same fresh, guarded demo session.
        $sizes = ['Medium', 'Small', 'Medium', 'Small', 'Medium', 'Small', 'Medium', 'Small', 'Medium', 'Small'];
        foreach ($sizes as $index => $size) {
            $number = $index + 5;
            DemoFixtureData::createUser('owner-'.$number, 'farm_owner', $this->command);
            DemoFixtureData::createFarm($number, $size, $number === 14 ? 'Deactivated' : 'Active');
        }
    }
}
