<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AiRecommendation;
use App\Models\AlertHistory;
use App\Models\Farm;
use App\Models\Inspection;
use App\Models\Notification;
use App\Models\Sensor;
use App\Models\SensorReading;
use App\Models\User;
use App\Services\FarmSmsAlertService;
use App\Services\FarmStatusService;
use App\Services\MonitoringAssessmentService;
use App\Services\RecommendationExplanationService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Isolated fixtures only: no migrations, application database or live providers. */
class PreDefenseAuditFixesTest extends TestCase
{
    private Farm $farm;
    private Sensor $sensor;
    private User $admin;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('This suite requires isolated SQLite :memory:.');
        }
        $this->travelTo(now()->setDate(2026, 11, 17)->setTime(2, 0));
        config([
            'cache.default' => 'array', 'services.gemini.api_key' => 'test-only-key',
            'services.gemini.model' => 'configured-test-model',
            'sensors.calibration.per_device' => [],
            'sensors.calibration.ammonia.raw_ref' => null,
            'sensors.calibration.ammonia.ppm_ref' => null,
            'sensors.calibration.ammonia.raw_clean_air' => null,
            'sensors.calibration.moisture.poly' => [],
            'sensors.calibration.moisture.raw_air' => null,
            'sensors.calibration.moisture.raw_water' => null,
            'sensors.alerting_metrics' => ['ammonia', 'moisture'],
        ]);
        Http::preventStrayRequests();
        // Keep real assessment/history/refresh behavior, with no SMS delivery.
        $this->partialMock(FarmSmsAlertService::class)
            ->shouldReceive('sync')->zeroOrMoreTimes()->andReturnNull();
        $this->createFixtures();
        $this->owner = $this->user('farm_owner');
        $this->admin = $this->user('admin');
        $this->user('super_admin');
        $this->farm = Farm::create(['user_id' => $this->owner->id,
            'farm_name' => 'Audit Farm', 'current_status' => 'Safe', 'status' => 'Active']);
        $this->sensor = Sensor::create(['farm_id' => $this->farm->id,
            'label' => 'Audit D01', 'device_key' => 'test-only-device', 'status' => 'Active']);
        ActivityLog::create(['action' => 'Assigned Sensor',
            'details' => 'Assigned device Audit D01 to Audit Farm'])
            ->forceFill(['created_at' => now()->subMinute()])->save();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_invalid_ammonia_preserves_other_readings_without_counting_as_safe(): void
    {
        foreach ([false, true] as $calibrated) {
            config(['sensors.calibration.ammonia.raw_ref' => $calibrated ? 754 : null,
                'sensors.calibration.ammonia.ppm_ref' => $calibrated ? 22 : null]);
            foreach ([0, -1, -500, 4095, 5000, 65535, 65536, 1e20, 0.5] as $raw) {
                $reading = $this->ingest($raw);
                $this->assertNull($reading->ammonia);
                $this->assertEquals(28, $reading->temperature);
                $this->assertEquals(65, $reading->humidity);
                $this->assertEquals(14.53, $reading->moisture);
                $this->assertSame('Safe', $reading->moisture_status);
                $this->assertEquals($raw >= 0 && $raw <= 65535 && $raw == (int) $raw ? $raw : null,
                    $reading->ammonia_raw);
                $assessment = app(MonitoringAssessmentService::class)->reading($reading);
                $this->assertSame('Incomplete Data', $assessment['condition']);
                $this->assertSame(['ammonia'], $assessment['missing_primary_metrics']);
                $this->assertSame('Incomplete Data', app(FarmStatusService::class)->computeStatus($reading));
                $this->assertTrue($this->sensor->fresh()->isOnline());
            }
        }
        $this->assertSame(18, SensorReading::count());
        $this->assertSame(0, AlertHistory::count());
        Http::assertNothingSent();
    }

    public function test_invalid_ammonia_neither_recovers_nor_advances_an_open_incident(): void
    {
        $this->ingest(3000);
        $incident = AlertHistory::where('sensor_type', 'ammonia')->firstOrFail();
        $notifications = Notification::count();
        foreach ([0, -1, 4095] as $raw) {
            $this->assertSame('Critical', $this->ingest($raw)->ammonia_status);
            $this->assertSame('Critical', $this->farm->fresh()->current_status);
            $this->assertNull($incident->fresh()->resolved_at);
            $this->assertSame(0, $incident->fresh()->safe_readings_count);
            $this->assertSame($notifications, Notification::count());
        }
        $this->ingest(100);
        $this->ingest(100);
        $this->assertSame(2, $incident->fresh()->safe_readings_count);
        $this->ingest(-1);
        $this->assertSame(2, $incident->fresh()->safe_readings_count);
        $this->assertNull($incident->fresh()->resolved_at);
        $this->ingest(100);
        $this->assertSame(3, $incident->fresh()->safe_readings_count);
        $this->assertNotNull($incident->fresh()->resolved_at);
    }

    public function test_invalid_ammonia_keeps_valid_moisture_alerts(): void
    {
        $this->postJson('/api/sensor-readings', ['device_key' => $this->sensor->device_key,
            'ammonia_raw' => -1, 'temperature' => 28, 'humidity' => 65, 'soil_raw' => 2300])->assertOk();
        $reading = SensorReading::latest('id')->firstOrFail();
        $this->assertNull($reading->ammonia);
        $this->assertSame('Critical', $reading->moisture_status);
        $this->assertSame('Critical', $this->farm->fresh()->current_status);
        $this->assertSame(1, AlertHistory::where('sensor_type', 'moisture')->count());
        $this->assertSame(0, AlertHistory::where('sensor_type', 'ammonia')->count());
    }

    public function test_valid_values_keep_existing_conversions_and_thresholds(): void
    {
        foreach ([[100, 2.44, 'Safe'], [1200, 29.30, 'Warning'], [3000, 73.26, 'Critical']] as [$raw, $value, $status]) {
            $reading = $this->ingest($raw);
            $this->assertEquals($value, $reading->ammonia);
            $this->assertSame($status, $reading->ammonia_status);
        }
        config(['sensors.calibration.ammonia.raw_ref' => 754]);
        foreach ([[14.99, 'Safe'], [15, 'Warning'], [20, 'Critical'], [22, 'Critical']] as [$ppm, $status]) {
            config(['sensors.calibration.ammonia.ppm_ref' => $ppm]);
            $reading = $this->ingest(754);
            $this->assertEquals($ppm, $reading->ammonia);
            $this->assertSame($status, $reading->ammonia_status);
        }
    }

    public static function missingKeys(): array
    {
        return ['absent' => [null], 'empty' => [''], 'whitespace' => ['   '], 'unavailable' => [false]];
    }

    #[DataProvider('missingKeys')]
    public function test_missing_gemini_key_does_not_roll_back_valid_ingestion(mixed $key): void
    {
        config(['services.gemini.api_key' => $key]);
        $reading = $this->ingest(3000);
        $this->assertEquals(73.26, $reading->ammonia);
        $this->assertEquals(14.53, $reading->moisture);
        $this->assertSame('Critical', $this->farm->fresh()->current_status);
        $this->assertTrue(AiRecommendation::where('farm_id', $this->farm->id)->firstOrFail()->force_refresh);
        $this->assertNull(app(RecommendationExplanationService::class)->explain($this->facts(false)));
        Http::assertNothingSent();
    }

    public function test_missing_gemini_configuration_keeps_cached_and_fallback_recommendations(): void
    {
        config(['services.gemini' => []]);
        $service = app(RecommendationExplanationService::class);
        $this->assertNull($service->explain($this->facts()));
        Cache::flush();
        $record = $this->savedRecommendation();
        $this->assertSame('Saved explanation', $service->explain($this->facts())['explanation_en']);
        $this->assertTrue($record->fresh()->force_refresh);
        $record->update(['force_refresh' => false, 'generated_date' => now()->toDateString()]);
        $this->assertSame('Saved explanation', $service->explain($this->facts())['explanation_en']);
        Http::assertNothingSent();
    }

    public function test_gemini_provider_failure_keeps_model_fallback_and_retry_cooldown(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 503)]);
        $record = $this->savedRecommendation();
        $service = app(RecommendationExplanationService::class);
        foreach ([1, 2] as $attempt) {
            $this->assertSame('Saved explanation', $service->explain($this->facts())['explanation_en']);
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/models/configured-test-model:generateContent'));
        $this->assertTrue($record->fresh()->force_refresh);
        $this->assertSame('Saved explanation', $record->fresh()->explanation_en);
    }

    public static function invalidTransitions(): array
    {
        return [['Cancelled', 'complete'], ['Completed', 'cancel'], ['Completed', 'complete'], ['Cancelled', 'cancel']];
    }

    #[DataProvider('invalidTransitions')]
    public function test_terminal_inspection_transitions_are_rejected_without_side_effects(string $status, string $action): void
    {
        $inspection = $this->inspection($status);
        $before = $inspection->fresh()->getAttributes();
        $logs = ActivityLog::count();
        $this->actingAs($this->admin)->patchJson("/api/admin/inspections/{$inspection->id}/{$action}",
            ['findings' => 'Replacement findings', 'reason' => 'Replacement cancellation reason'])->assertUnprocessable();
        $this->assertSame($before, $inspection->fresh()->getAttributes());
        $this->assertSame($logs, ActivityLog::count());
        $this->assertSame(0, Notification::count());
    }

    public function test_scheduled_inspections_still_complete_and_cancel_with_existing_notifications(): void
    {
        $complete = $this->inspection();
        $scheduled = $complete->scheduled_at;
        $this->actingAs($this->admin)->patchJson("/api/admin/inspections/{$complete->id}/complete",
            ['findings' => 'Existing completion findings'])->assertOk();
        $this->assertSame('Completed', $complete->fresh()->status);
        $this->assertSame('Existing completion findings', $complete->fresh()->findings);
        $this->assertTrue($scheduled->eq($complete->fresh()->scheduled_at));
        $this->assertNotNull($complete->fresh()->completed_at);
        $this->assertSame(1, ActivityLog::where('action', 'Completed Inspection')->count());
        $this->assertSame(1, Notification::where('type', 'Inspection Completed')->count());

        $cancel = $this->inspection();
        $this->patchJson("/api/admin/inspections/{$cancel->id}/cancel",
            ['reason' => 'Owner requested cancellation'])->assertOk();
        $this->assertSame('Cancelled', $cancel->fresh()->status);
        $this->assertSame('Owner requested cancellation', $cancel->fresh()->cancellation_reason);
        $this->assertNull($cancel->fresh()->completed_at);
        $cancellationNotices = Notification::where('type', 'Inspection Cancelled')->get();
        $this->assertCount(1, $cancellationNotices);
        $this->assertSame($this->owner->id, $cancellationNotices->first()->user_id);
        $this->assertStringContainsString('Owner requested cancellation',
            $cancellationNotices->first()->message);
    }

    public static function racingActions(): array
    {
        return [['complete', 'Cancelled'], ['cancel', 'Completed']];
    }

    public function test_failed_owner_notification_still_rolls_back_cancellation(): void
    {
        $inspection = $this->inspection();
        // Fault injection in the in-memory fixture, preserving the existing
        // all-or-nothing cancellation/owner-notification contract.
        DB::statement("CREATE TRIGGER reject_notification BEFORE INSERT ON notifications
            BEGIN SELECT RAISE(ABORT, 'test-only notification failure'); END");
        $this->actingAs($this->admin)->patchJson("/api/admin/inspections/{$inspection->id}/cancel",
            ['reason' => 'Owner requested cancellation'])->assertStatus(500);
        $this->assertSame('Scheduled', $inspection->fresh()->status);
        $this->assertNull($inspection->fresh()->cancellation_reason);
        $this->assertSame(0, Notification::count());
    }

    #[DataProvider('racingActions')]
    public function test_status_is_rechecked_at_write_when_a_loaded_inspection_becomes_terminal(string $action, string $winner): void
    {
        $inspection = $this->inspection();
        $changed = false;
        // Simulate a competing request after SELECT, before the action writes.
        DB::listen(function (QueryExecuted $query) use ($inspection, $winner, &$changed) {
            if (! $changed && str_starts_with($query->sql, 'select * from "inspections"')) {
                $changed = true;
                DB::table('inspections')->where('id', $inspection->id)->update(['status' => $winner]);
            }
        });
        $logs = ActivityLog::count();
        $this->actingAs($this->admin)->patchJson("/api/admin/inspections/{$inspection->id}/{$action}",
            ['findings' => 'Losing request findings', 'reason' => 'Losing request reason'])->assertUnprocessable();
        $this->assertTrue($changed);
        $this->assertSame($winner, $inspection->fresh()->status);
        $this->assertNull($inspection->fresh()->findings);
        $this->assertNull($inspection->fresh()->cancellation_reason);
        $this->assertSame($logs, ActivityLog::count());
        $this->assertSame(0, Notification::count());
    }

    public function test_inspection_permissions_required_fields_and_rescheduling_are_preserved(): void
    {
        $inspection = $this->inspection();
        foreach (['complete', 'cancel'] as $action) {
            $url = "/api/admin/inspections/{$inspection->id}/{$action}";
            $this->actingAs($this->owner)->patchJson($url,
                ['findings' => 'Not authorized', 'reason' => 'Not authorized'])->assertForbidden();
            $this->actingAs($this->admin)->patchJson($url, [])->assertUnprocessable();
        }
        $this->patchJson("/api/admin/inspections/{$inspection->id}/reschedule", [
            'scheduled_at' => now()->addDays(7)->format('Y-m-d H:i:s'), 'reason' => 'Owner requested another date',
        ])->assertOk();
        $this->assertSame('Scheduled', $inspection->fresh()->status);
        $this->assertSame('Owner requested another date', $inspection->fresh()->reschedule_reason);
    }

    private function ingest(int|float $raw): SensorReading
    {
        $this->postJson('/api/sensor-readings', ['device_key' => $this->sensor->device_key,
            'ammonia_raw' => $raw, 'temperature' => 28, 'humidity' => 65, 'soil_raw' => 3500])->assertOk();

        return SensorReading::latest('id')->firstOrFail();
    }

    private function user(string $role): User
    {
        return User::create(['first_name' => 'Audit', 'last_name' => $role,
            'role' => $role, 'status' => 'active']);
    }

    private function inspection(string $status = 'Scheduled'): Inspection
    {
        return Inspection::create(['inspection_number' => 'INS-TEST-'.(Inspection::count() + 1),
            'farm_id' => $this->farm->id, 'scheduled_by' => $this->admin->id, 'assigned_to' => $this->admin->id,
            'inspection_type' => 'General Inspection', 'status' => $status, 'scheduled_at' => now()->addDays(3),
            'findings' => $status === 'Completed' ? 'Original findings' : null,
            'completed_at' => $status === 'Completed' ? now() : null,
            'cancellation_reason' => $status === 'Cancelled' ? 'Original cancellation' : null]);
    }

    private function facts(bool $withFarm = true): array
    {
        return ($withFarm ? ['farm_id' => $this->farm->id] : []) + [
            'farm_name' => 'Audit Farm', 'root_cause' => 'Manure buildup', 'trend' => [],
            'recommended_action' => 'Follow predefined advice', 'tips' => ['Check ventilation'],
        ];
    }

    private function savedRecommendation(): AiRecommendation
    {
        return AiRecommendation::create(['farm_id' => $this->farm->id, 'explanation_en' => 'Saved explanation',
            'explanation_fil' => 'Saved Filipino explanation', 'main_action_fil' => 'Saved action',
            'tips_fil' => ['Saved tip'], 'generated_date' => now()->subDay(), 'force_refresh' => true]);
    }

    private function createFixtures(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            foreach (['first_name', 'last_name', 'role', 'status'] as $field) $t->string($field);
            $t->timestamps();
        });
        Schema::create('farms', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id');
            foreach (['farm_name', 'current_status', 'status'] as $field) $t->string($field);
            $t->timestamps();
        });
        Schema::create('sensors', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('farm_id');
            foreach (['label', 'sensor_code', 'device_key', 'status'] as $field) $t->string($field)->nullable();
            $t->date('installed_at')->nullable(); $t->timestamp('last_seen_at')->nullable(); $t->timestamps();
        });
        Schema::create('sensor_readings', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('farm_id'); $t->unsignedBigInteger('sensor_id');
            foreach (['ammonia', 'temperature', 'humidity', 'moisture'] as $metric) {
                $t->decimal($metric, 8, 2)->nullable();
                $t->enum($metric.'_status', ['Safe', 'Warning', 'Critical'])->default('Safe');
            }
            $t->unsignedSmallInteger('ammonia_raw')->nullable(); $t->unsignedSmallInteger('soil_raw')->nullable();
            $t->boolean('is_mock')->default(false); $t->timestamps();
        });
        // SQLite does not enforce unsigned SMALLINT by itself; mirror its range.
        DB::statement("CREATE TRIGGER check_ammonia_raw BEFORE INSERT ON sensor_readings
            WHEN NEW.ammonia_raw < 0 OR NEW.ammonia_raw > 65535
            BEGIN SELECT RAISE(ABORT, 'ammonia_raw outside unsigned SMALLINT'); END");
        Schema::create('alert_history', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('farm_id'); $t->unsignedBigInteger('sensor_id')->nullable();
            $t->string('sensor_type'); $t->string('status'); $t->decimal('value', 8, 2);
            $t->timestamp('triggered_at'); $t->timestamp('resolved_at')->nullable();
            $t->unsignedTinyInteger('safe_readings_count')->default(0); $t->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->nullable();
            foreach (['role', 'action', 'details', 'type'] as $field) $t->text($field)->nullable();
            $t->timestamps();
        });
        Schema::create('notifications', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id');
            foreach (['title', 'message', 'type', 'link'] as $field) $t->text($field);
            $t->boolean('is_read')->default(false); $t->timestamps();
        });
        Schema::create('ai_recommendations', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('farm_id')->unique();
            foreach (['explanation_en', 'explanation_fil', 'main_action_fil', 'tips_fil'] as $field) $t->text($field)->nullable();
            $t->date('generated_date')->nullable(); $t->boolean('force_refresh')->default(false); $t->timestamps();
        });
        Schema::create('inspections', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('farm_id'); $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('scheduled_by'); $t->string('inspection_number'); $t->string('inspection_type');
            $t->string('status'); $t->timestamp('scheduled_at');
            foreach (['findings', 'notes', 'cancellation_reason', 'reschedule_reason'] as $field) $t->text($field)->nullable();
            $t->timestamp('completed_at')->nullable(); $t->timestamp('previous_scheduled_at')->nullable(); $t->timestamps();
        });
        Schema::create('service_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('farm_id'); $t->unsignedBigInteger('accepted_by')->nullable(); $t->string('status');
        });
    }
}
