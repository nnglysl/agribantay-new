<?php

namespace Tests\Feature;

use App\Models\{Farm, Sensor, SensorReading, User};
use App\Services\{CurrentMonitoringService, MonitoringAssessmentService, PoultryHouseService};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Tests\Support\PhaseOneDatabase;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class FarmMapRetrievalTest extends TestCase
{
    public static function foundationStates(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('foundationStates')]
    public function test_all_308_pins_keep_the_same_assessments_for_both_roles_with_one_foundation_check(bool $available): void
    {
        config(['database.connections.map_retrieval' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::setDefaultConnection('map_retrieval');
        PhaseOneDatabase::create();
        Http::preventStrayRequests();
        Schema::table('farms', function (Blueprint $table) {
            $table->decimal('latitude', 12, 8)->nullable();
            $table->decimal('longitude', 12, 8)->nullable();
        });
        Schema::create('poultry_house_initializations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('farm_id');
        });
        Schema::create('poultry_houses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('farm_id');
            $table->unsignedInteger('house_number');
        });
        $actor = User::create(['first_name' => 'Synthetic', 'last_name' => 'Staff',
            'mobile_number' => '09000000000', 'role' => 'admin', 'status' => 'active']);
        $farms = [];
        for ($index = 0; $index < 308; $index++) {
            $farms[] = ['user_id' => $actor->id, 'farm_name' => 'Synthetic '.$index,
                'latitude' => 13.85, 'longitude' => 121.09];
        }
        DB::table('farms')->insert($farms);
        foreach (['Safe', 'Critical'] as $index => $condition) {
            Sensor::create(['farm_id' => $index + 1, 'label' => 'Fixture '.$condition,
                'device_key' => 'synthetic-'.$condition, 'status' => 'Active', 'last_seen_at' => now()]);
        }
        $this->partialMock(CurrentMonitoringService::class, function ($mock) {
            $mock->shouldReceive('latest')->andReturnUsing(fn ($sensor) => (new SensorReading([
                'id' => $sensor->id, 'farm_id' => $sensor->farm_id, 'sensor_id' => $sensor->id,
                'ammonia' => 4, 'ammonia_status' => 'Safe', 'moisture' => 80,
                'moisture_status' => $sensor->farm_id === 2 ? 'Critical' : 'Safe',
            ]))->forceFill(['created_at' => now()]));
        });
        $checks = 0;
        $this->partialMock(PoultryHouseService::class, function ($mock) use (&$checks, $available) {
            $mock->shouldReceive('installed')->andReturnUsing(function () use (&$checks, $available) {
                $checks++;
                return $available;
            });
        });
        // Reproduce the previous endpoint's actual retrieval and assessment flow.
        $expected = Farm::whereNotNull('latitude')->whereNotNull('longitude')
            ->with(['sensors', 'latestReading', 'sensorReadings' => fn ($query) => $query->latest()->limit(1)])
            ->get()->map(function ($farm) {
                $assessment = app(MonitoringAssessmentService::class)->displayFarm($farm);
                return ['id' => $farm->id, 'farm_name' => $farm->farm_name, 'owner_name' => $farm->owner_name,
                    'barangay' => $farm->barangay, 'latitude' => $farm->latitude, 'longitude' => $farm->longitude,
                    'current_status' => $assessment['condition'], 'monitoring_assessment' => $assessment];
            })->all();
        $this->assertSame(308, $checks);
        $this->assertSame('Pending Setup', $expected[0]['current_status']);
        $this->assertSame('Critical', $expected[1]['current_status']);
        $this->assertSame('Pending Setup', $expected[2]['current_status']);
        foreach (['admin', 'super_admin'] as $role) {
            $actor->forceFill(['role' => $role])->save();
            $checks = 0;
            $before = DB::table('notifications')->count();
            $response = $this->actingAs($actor, 'sanctum')->getJson('/api/admin/farms-map')->assertOk();
            $this->assertSame($expected, $response->json('data'));
            $this->assertSame(1, $checks);
            $this->assertSame($before, DB::table('notifications')->count());
        }
        // A standalone assessment still performs a fresh readiness check.
        $checks = 0;
        app(MonitoringAssessmentService::class)->displayFarm(Farm::firstOrFail());
        $this->assertSame(1, $checks);
    }
}
