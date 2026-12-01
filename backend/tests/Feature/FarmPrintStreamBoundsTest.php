<?php

namespace Tests\Feature;

use App\Models\{Farm, User};
use App\Services\FarmPrintService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class FarmPrintStreamBoundsTest extends TestCase
{
    public function test_counts_and_high_watermarks_use_the_same_farm_and_date_range(): void
    {
        config(['database.connections.print_bounds' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::setDefaultConnection('print_bounds');
        Schema::create('sensor_readings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('farm_id');
            $table->timestamp('created_at');
        });
        DB::table('sensor_readings')->insert([
            ['farm_id' => 5, 'created_at' => '2026-11-01 16:00:00'],
            ['farm_id' => 5, 'created_at' => '2026-11-02 15:59:59'],
            ['farm_id' => 5, 'created_at' => '2026-11-02 16:00:00'],
            ['farm_id' => 8, 'created_at' => '2026-11-02 03:00:00'],
        ]);
        $farm = (new Farm)->forceFill(['id' => 5, 'farm_name' => 'Fixture'])->setRelation('user', null);
        $actor = (new User)->forceFill(['id' => 1, 'role' => 'admin']);
        $filter = ['sections' => ['readings'], 'date_mode' => 'custom', 'from' => '2026-11-02', 'to' => '2026-11-02'];
        $service = app(FarmPrintService::class);
        DB::enableQueryLog();
        $manifest = $service->prepare($farm, $actor, $filter);
        $this->assertSame(['total' => 2, 'max_id' => 2], $manifest['streams']['readings']);
        $this->assertCount(1, DB::getQueryLog());
        $filter['from'] = $filter['to'] = '2026-11-10';
        $this->assertSame(['total' => 0, 'max_id' => 0], $service->prepare($farm, $actor, $filter)['streams']['readings']);
    }
}
