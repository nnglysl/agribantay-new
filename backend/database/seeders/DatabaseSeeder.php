<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Database\Seeders\Support\DemoSeederGuard;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DemoSeederGuard::run(function (): void {
            $this->call([
                UserSeeder::class,
                FarmSeeder::class,
                SensorReadingSeeder::class,
                ServiceRequestSeeder::class,
                InspectionSeeder::class,
                OverdueMaintenanceTestSeeder::class,
            ]);

            if (config('demo_seeding.include_additional')) {
                $this->call(AdditionalFarmSeeder::class);
            }
            if (config('demo_seeding.include_history')) {
                $this->call([TrendDemoSeeder::class, AlertHistoryBackfillSeeder::class]);
            }
        });
    }
}
