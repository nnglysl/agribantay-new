<?php

namespace Tests\Feature;

use App\Models\{AlertHistory, Farm, Inspection, SensorReading, ServiceRequest, User};
use Database\Seeders\{AdditionalFarmSeeder, AlertHistoryBackfillSeeder, DatabaseSeeder, FarmSeeder, InspectionSeeder, SensorReadingSeeder, ServiceRequestSeeder, TrendDemoSeeder, UserSeeder};
use Database\Seeders\Support\{DemoFixtureData, DemoSeederGuard};
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Hash, Http, Schema};
use Tests\TestCase;

/** Literal schema in a new memory connection; no migrations or operational data. */
class DemoSeederSafetyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.security_demo' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ], 'demo_seeding.enabled' => true, 'demo_seeding.prompt_passwords' => false,
            'demo_seeding.include_additional' => false, 'demo_seeding.include_history' => false,
            'cache.default' => 'array', 'session.driver' => 'array', 'hashing.bcrypt.rounds' => 4]);
        DB::setDefaultConnection('security_demo');
        DB::purge('security_demo');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            foreach (['first_name', 'last_name', 'role', 'status'] as $field) $t->string($field);
            $t->string('email')->nullable()->unique(); $t->string('mobile_number')->nullable()->unique();
            $t->string('password'); $t->boolean('must_change_password')->default(false); $t->timestamps();
        });
        Schema::create('farms', function (Blueprint $t) {
            $t->id(); $t->foreignId('user_id')->constrained();
            foreach (['farm_name', 'owner_name', 'mobile_number', 'barangay', 'municipality', 'province', 'address', 'farm_size', 'status'] as $field) $t->string($field)->nullable();
            $t->decimal('latitude')->nullable(); $t->decimal('longitude')->nullable(); $t->timestamps();
        });
        Schema::create('sensors', function (Blueprint $t) {
            $t->id(); $t->foreignId('farm_id')->nullable()->constrained();
        });
        Schema::create('sensor_readings', function (Blueprint $t) {
            $t->id(); $t->foreignId('farm_id')->constrained(); $t->foreignId('sensor_id')->nullable()->constrained();
            foreach (['ammonia', 'temperature', 'humidity', 'moisture'] as $metric) {
                $t->decimal($metric); $t->string($metric.'_status');
            }
            $t->boolean('is_mock'); $t->timestamps();
        });
        Schema::create('service_requests', function (Blueprint $t) {
            $t->id(); $t->foreignId('farm_id')->constrained(); $t->foreignId('requested_by')->constrained('users');
            $t->foreignId('accepted_by')->nullable()->constrained('users');
            foreach (['request_number', 'service_type', 'notes', 'status', 'priority'] as $field) $t->string($field);
            $t->timestamp('scheduled_at')->nullable(); $t->timestamps();
        });
        Schema::create('inspections', function (Blueprint $t) {
            $t->id(); $t->foreignId('farm_id')->constrained(); $t->foreignId('assigned_to')->constrained('users');
            foreach (['inspection_number', 'inspection_type', 'notes', 'findings', 'status'] as $field) $t->string($field)->nullable();
            $t->timestamp('scheduled_at')->nullable(); $t->timestamp('completed_at')->nullable(); $t->timestamps();
        });
        Schema::create('alert_history', function (Blueprint $t) {
            $t->id(); $t->foreignId('farm_id')->constrained(); $t->foreignId('sensor_id')->nullable()->constrained();
            $t->string('sensor_type'); $t->string('status'); $t->decimal('value');
            $t->timestamp('triggered_at'); $t->timestamp('resolved_at')->nullable();
            $t->unsignedTinyInteger('safe_readings_count')->default(0); $t->timestamps();
        });
    }

    public function test_fresh_demo_is_synthetic_and_relationships_do_not_depend_on_numeric_ids(): void
    {
        // Allocate non-default sequence IDs without keeping any records.
        DB::statement("INSERT INTO sqlite_sequence (name, seq) VALUES ('users', 30), ('farms', 70)");
        (new DatabaseSeeder)->run();
        $this->assertSame(7, User::count()); $this->assertSame(4, Farm::count());
        $this->assertSame(4, SensorReading::count()); $this->assertSame(8, Inspection::count());
        foreach (User::all() as $user) {
            $this->assertStringEndsWith('@example.invalid', $user->email);
            $this->assertNull($user->mobile_number); $this->assertTrue($user->must_change_password);
            $this->assertSame('bcrypt', password_get_info($user->password)['algoName']);
        }
        $this->assertSame(7, User::pluck('password')->unique()->count());
        $this->assertGreaterThan(30, User::min('id'));
        foreach (Farm::all() as $farm) {
            $this->assertGreaterThan(70, $farm->id);
            $this->assertSame('farm_owner', $farm->user->role);
            $this->assertStringStartsWith('Synthetic Demo Farm ', $farm->farm_name);
            $this->assertNull($farm->latitude); $this->assertNull($farm->longitude);
        }
        $request = ServiceRequest::firstOrFail();
        $this->assertSame($request->farm->user_id, $request->requested_by);
        foreach (Inspection::all() as $inspection) $this->assertSame('admin', $inspection->assignedTo->role);
        $this->assertSame([9, 38, 22, 12], SensorReading::orderBy('id')->pluck('ammonia')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(4, SensorReading::where('is_mock', true)->count());
    }

    public function test_optional_additional_and_historical_fixtures_still_work(): void
    {
        config(['demo_seeding.include_additional' => true, 'demo_seeding.include_history' => true]);
        (new DatabaseSeeder)->run();
        $this->assertSame(17, User::count()); $this->assertSame(14, Farm::count());
        $this->assertSame(44, SensorReading::count()); $this->assertGreaterThan(0, AlertHistory::count());
        $this->assertSame(17, User::whereNull('mobile_number')->count());
    }

    public function test_local_password_prompt_allows_demo_login_without_printing_or_committing_passwords(): void
    {
        $this->app->instance('env', 'local');
        config(['demo_seeding.prompt_passwords' => true]);
        $password = bin2hex(random_bytes(24));
        $command = \Mockery::mock(Command::class);
        $command->shouldReceive('secret')->once()
            ->with('Set a unique temporary password for interactive@example.invalid', false)->andReturn($password);
        DemoSeederGuard::run(fn () => DemoFixtureData::createUser('interactive', 'farm_owner', $command));
        $this->assertTrue(Hash::check($password, User::firstOrFail()->password));
        $this->assertTrue(User::firstOrFail()->must_change_password);
    }

    public function test_each_direct_seeder_entry_point_fails_closed_without_writing(): void
    {
        foreach ([UserSeeder::class, FarmSeeder::class, AdditionalFarmSeeder::class, SensorReadingSeeder::class,
            ServiceRequestSeeder::class, InspectionSeeder::class, TrendDemoSeeder::class, AlertHistoryBackfillSeeder::class] as $class) {
            try { (new $class)->run(); $this->fail('Direct seeder should be refused.'); }
            catch (\RuntimeException $error) { $this->assertStringContainsString('guarded DatabaseSeeder', $error->getMessage()); }
        }
        $this->assertSame(0, User::count()); $this->assertSame(0, Farm::count());
    }

    public function test_production_environment_and_missing_opt_in_are_refused(): void
    {
        foreach (['production', 'staging'] as $environment) {
            $this->app->instance('env', $environment);
            $this->assertRefused();
        }
        $this->app->instance('env', 'testing'); config(['demo_seeding.enabled' => false]);
        $this->assertRefused(); $this->assertSame(0, User::count());
    }

    public function test_operational_driver_and_regular_sqlite_file_are_refused_without_connecting(): void
    {
        foreach ([['driver' => 'mysql', 'database' => 'operational', 'host' => 'invalid.invalid'],
            ['driver' => 'sqlite', 'database' => database_path('database.sqlite')]] as $settings) {
            config(['database.connections.denied_demo' => $settings]);
            DB::setDefaultConnection('denied_demo'); DB::purge('denied_demo');
            try { (new DatabaseSeeder)->run(); $this->fail('Operational target should be refused.'); }
            catch (\RuntimeException $error) { $this->assertStringContainsString('requires SQLite', $error->getMessage()); }
        }
    }

    public function test_existing_records_in_any_table_are_preserved_and_second_run_is_refused(): void
    {
        Schema::create('unrelated_records', fn (Blueprint $t) => $t->string('sentinel'));
        DB::table('unrelated_records')->insert(['sentinel' => 'synthetic-existing-record']);
        $this->assertRefused();
        $this->assertSame('synthetic-existing-record', DB::table('unrelated_records')->value('sentinel'));
        DB::table('unrelated_records')->delete(); // Disposable fixture only.
        (new DatabaseSeeder)->run();
        $before = [User::all()->toArray(), User::pluck('password')->all(), Farm::all()->toArray(), SensorReading::all()->toArray()];
        $this->assertRefused();
        $this->assertSame($before, [User::all()->toArray(), User::pluck('password')->all(), Farm::all()->toArray(), SensorReading::all()->toArray()]);
    }

    public function test_failure_rolls_back_only_new_fixture_rows_and_clears_guard_context(): void
    {
        try {
            DemoSeederGuard::run(function () {
                DemoFixtureData::createUser('rollback-only', 'farm_owner');
                throw new \RuntimeException('Synthetic failure');
            });
            $this->fail('Expected failure.');
        } catch (\RuntimeException $error) { $this->assertSame('Synthetic failure', $error->getMessage()); }
        $this->assertSame(0, User::count());
        $this->expectException(\RuntimeException::class); DemoSeederGuard::assertActive();
    }

    public function test_alert_backfill_refuses_to_replace_even_existing_demo_incidents(): void
    {
        DemoSeederGuard::run(function (): void {
            (new UserSeeder)->run(); (new FarmSeeder)->run(); (new SensorReadingSeeder)->run();
            (new AlertHistoryBackfillSeeder)->run();
            $before = AlertHistory::orderBy('id')->get()->toArray();
            $this->assertNotEmpty($before);
            try { (new AlertHistoryBackfillSeeder)->run(); $this->fail('Expected refusal.'); }
            catch (\RuntimeException $error) { $this->assertStringContainsString('refuses to replace', $error->getMessage()); }
            $this->assertSame($before, AlertHistory::orderBy('id')->get()->toArray());
        });
    }

    private function assertRefused(): void
    {
        try { (new DatabaseSeeder)->run(); $this->fail('Expected guarded refusal.'); }
        catch (\RuntimeException) { $this->addToAssertionCount(1); }
    }
}
