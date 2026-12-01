<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Database\Seeders\Support\DemoSeederGuard;
use Database\Seeders\Support\DemoFixtureData;
use App\Models\SensorReading;

class SensorReadingSeeder extends Seeder
{
    public function run(): void
    {
        DemoSeederGuard::assertActive();
        $readings = [
            [
                'farm_id'            => 1,
                'ammonia'            => 9,
                'temperature'        => 29,
                'humidity'           => 61,
                'moisture'           => 45,
                'ammonia_status'     => 'Safe',
                'temperature_status' => 'Safe',
                'humidity_status'    => 'Safe',
                'moisture_status'    => 'Critical',
                'is_mock'            => true,
            ],
            [
                'farm_id'            => 2,
                'ammonia'            => 38,
                'temperature'        => 35,
                'humidity'           => 80,
                'moisture'           => 72,
                'ammonia_status'     => 'Critical',
                'temperature_status' => 'Warning',
                'humidity_status'    => 'Warning',
                'moisture_status'    => 'Critical',
                'is_mock'            => true,
            ],
            [
                'farm_id'            => 3,
                'ammonia'            => 22,
                'temperature'        => 31,
                'humidity'           => 68,
                'moisture'           => 55,
                'ammonia_status'     => 'Warning',
                'temperature_status' => 'Safe',
                'humidity_status'    => 'Safe',
                'moisture_status'    => 'Critical',
                'is_mock'            => true,
            ],
            [
                'farm_id'            => 4,
                'ammonia'            => 12,
                'temperature'        => 28,
                'humidity'           => 58,
                'moisture'           => 40,
                'ammonia_status'     => 'Safe',
                'temperature_status' => 'Safe',
                'humidity_status'    => 'Safe',
                'moisture_status'    => 'Critical',
                'is_mock'            => true,
            ],
        ];

        foreach ($readings as $reading) {
            $reading['farm_id'] = DemoFixtureData::farm($reading['farm_id'])->id;
            SensorReading::create($reading);
        }
    }
}