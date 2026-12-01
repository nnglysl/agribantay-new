<?php

namespace Tests\Feature;

use App\Models\{Farm, Inspection, Notification, User};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Tests\TestCase;

/** Notification-only fixtures in isolated SQLite; never reset application data. */
class InspectionNotificationRecipientsTest extends TestCase
{
    private User $owner;
    private User $otherOwner;
    private User $staff;
    private User $colleague;
    private User $unrelated;
    private User $super;
    private User $vet;
    private Farm $farm;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.inspection_notices' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ], 'cache.default' => 'array', 'session.driver' => 'array']);
        DB::setDefaultConnection('inspection_notices');
        DB::purge('inspection_notices');
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->travelTo(\Carbon\Carbon::parse('2026-11-27 02:00:00', 'UTC'));
        Http::preventStrayRequests();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            foreach (['first_name', 'last_name', 'role', 'status', 'mobile_number', 'email', 'password'] as $field) $table->string($field)->nullable();
            $table->boolean('must_change_password')->default(false); $table->timestamps();
        });
        Schema::create('farms', function (Blueprint $table) {
            $table->id(); $table->foreignId('user_id')->constrained();
            foreach (['farm_name', 'owner_name', 'status', 'farm_size', 'current_status'] as $field) $table->string($field)->nullable();
            $table->timestamps();
        });
        Schema::create('inspections', function (Blueprint $table) {
            $table->id(); $table->string('inspection_number')->unique(); $table->foreignId('farm_id')->constrained();
            $table->unsignedBigInteger('assigned_to')->nullable(); $table->unsignedBigInteger('scheduled_by')->nullable();
            $table->string('inspection_type'); $table->string('status');
            foreach (['notes', 'findings', 'reschedule_reason', 'cancellation_reason'] as $field) $table->text($field)->nullable();
            foreach (['scheduled_at', 'previous_scheduled_at', 'completed_at'] as $field) $table->timestamp($field)->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->id(); $table->foreignId('user_id')->constrained();
            $table->string('title'); $table->text('message'); $table->string('type')->nullable(); $table->string('link')->nullable();
            $table->boolean('is_read')->default(false); $table->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable();
            foreach (['role', 'action', 'details', 'type'] as $field) $table->text($field)->nullable();
            $table->timestamps();
        });
        $this->owner = $this->user('farm_owner', 'Owner');
        $this->otherOwner = $this->user('farm_owner', 'Other Owner');
        $this->staff = $this->user('admin', 'Assigned Staff');
        $this->colleague = $this->user('admin', 'Acting Colleague');
        $this->unrelated = $this->user('admin', 'Unrelated Staff');
        $this->super = $this->user('super_admin', 'Super Admin');
        $this->vet = $this->user('vet', 'Veterinarian');
        $this->farm = Farm::create(['user_id' => $this->owner->id, 'farm_name' => 'Calansayan Inspection Farm',
            'owner_name' => 'Local Owner', 'farm_size' => 'Small', 'status' => 'Active', 'current_status' => 'Safe']);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        DB::purge('inspection_notices');
        parent::tearDown();
    }

    private function user(string $role, string $name): User
    {
        return User::create(['first_name' => $name, 'last_name' => 'Fixture', 'role' => $role, 'status' => 'active', 'mobile_number' => '09000000000']);
    }

    private function inspection(?User $assigned = null, string $status = 'Scheduled'): Inspection
    {
        return Inspection::create(['inspection_number' => 'INS-TEST-'.++$this->sequence,
            'farm_id' => $this->farm->id, 'scheduled_by' => $this->staff->id, 'assigned_to' => ($assigned ?? $this->staff)->id,
            'inspection_type' => 'General Inspection', 'status' => $status, 'scheduled_at' => '2026-12-01 02:00:00']);
    }

    private function patchAction(User $actor, Inspection $inspection, string $action, array $body = [])
    {
        $this->app['auth']->forgetGuards();
        return $this->actingAs($actor, 'sanctum')->patchJson('/api/admin/inspections/'.$inspection->id.'/'.$action, $body);
    }

    private function assertOnlyRecipients(array $users, string $type): void
    {
        $expected = array_map(fn (User $user) => $user->id, $users); sort($expected);
        $actual = Notification::where('type', $type)->orderBy('user_id')->pluck('user_id')->all();
        $this->assertSame($expected, $actual);
    }

    public function test_normal_scheduling_preserves_self_assignment_but_not_self_or_super_admin_bell_notices(): void
    {
        // store() uses MySQL's isolation statement only outside a transaction.
        // Wrapping this private SQLite fixture preserves the production code.
        DB::beginTransaction();
        try {
            $this->actingAs($this->staff, 'sanctum')->postJson('/api/admin/inspections', [
                'farm_id' => $this->farm->id, 'inspection_type' => 'General Inspection',
                'scheduled_at' => '2026-12-02 09:00:00', 'assigned_to' => $this->colleague->id,
            ])->assertOk();
            $inspection = Inspection::firstOrFail();
            $this->assertSame($this->staff->id, $inspection->assigned_to);
            $this->assertSame($this->staff->id, $inspection->scheduled_by);
            $this->assertSame('2026-12-02 01:00:00', $inspection->scheduled_at->format('Y-m-d H:i:s'));
            $this->assertOnlyRecipients([$this->owner], 'Inspection Scheduled');
        } finally { DB::rollBack(); }
        Http::assertNothingSent();
    }

    public function test_super_admin_operational_override_still_succeeds_without_a_routine_self_notice(): void
    {
        DB::beginTransaction();
        try {
            $this->actingAs($this->super, 'sanctum')->postJson('/api/admin/inspections', [
                'farm_id' => $this->farm->id, 'inspection_type' => 'General Inspection', 'scheduled_at' => '2026-12-02 09:00:00',
            ])->assertOk();
            $this->assertSame($this->super->id, Inspection::firstOrFail()->assigned_to);
            $this->assertOnlyRecipients([$this->owner], 'Inspection Scheduled');
        } finally { DB::rollBack(); }
    }

    public function test_a_colleagues_reschedule_and_completion_notify_only_owner_and_assigned_staff(): void
    {
        $inspection = $this->inspection();
        $this->patchAction($this->colleague, $inspection, 'reschedule', [
            'scheduled_at' => '2026-12-02 00:30:00', 'reason' => 'Owner requested the new date.',
        ])->assertOk();
        $this->assertOnlyRecipients([$this->owner, $this->staff], 'Inspection Rescheduled');
        foreach (Notification::where('type', 'Inspection Rescheduled')->get() as $notice) {
            $this->assertStringContainsString('December 2, 2026', $notice->message);
            $this->assertStringContainsString('Owner requested the new date.', $notice->message);
            $this->assertFalse($notice->is_read);
        }
        $fresh = $inspection->fresh();
        $this->assertSame('Scheduled', $fresh->status);
        $this->assertSame($this->staff->id, $fresh->assigned_to);
        $this->assertSame('2026-12-01 02:00:00', $fresh->previous_scheduled_at->format('Y-m-d H:i:s'));
        $this->patchAction($this->colleague, $inspection, 'complete', ['findings' => 'Inspection findings.'])->assertOk();
        $this->assertOnlyRecipients([$this->owner, $this->staff], 'Inspection Completed');
        $this->assertSame('Completed', $inspection->fresh()->status);
        $count = Notification::count();
        $this->patchAction($this->colleague, $inspection, 'complete', ['findings' => 'Retry.'])->assertStatus(422);
        $this->assertSame($count, Notification::count());
        $this->assertSame(0, Notification::whereIn('user_id', [$this->otherOwner->id, $this->colleague->id, $this->unrelated->id, $this->super->id, $this->vet->id])->count());
    }

    public function test_self_rescheduling_and_completion_still_notify_owner_but_not_the_acting_staff(): void
    {
        $inspection = $this->inspection();
        $this->patchAction($this->staff, $inspection, 'reschedule', ['scheduled_at' => '2026-12-03 09:00:00', 'reason' => 'Visit moved.'])->assertOk();
        $this->patchAction($this->staff, $inspection, 'complete', ['findings' => 'Visit complete.'])->assertOk();
        $this->assertOnlyRecipients([$this->owner], 'Inspection Rescheduled');
        $this->assertOnlyRecipients([$this->owner], 'Inspection Completed');
    }

    public function test_external_cancellation_preserves_reason_and_notifies_only_the_owner_and_assigned_staff(): void
    {
        $inspection = $this->inspection();
        $beforeDate = $inspection->scheduled_at->toIso8601String();
        $this->patchAction($this->colleague, $inspection, 'cancel', ['reason' => 'Flooded road prevents the visit.'])->assertOk();
        $this->assertOnlyRecipients([$this->owner, $this->staff], 'Inspection Cancelled');
        foreach (Notification::where('type', 'Inspection Cancelled')->get() as $notice) {
            $this->assertStringContainsString('Flooded road prevents the visit.', $notice->message);
        }
        $this->assertSame($beforeDate, $inspection->fresh()->scheduled_at->toIso8601String());
        $this->assertSame('Flooded road prevents the visit.', $inspection->fresh()->cancellation_reason);
        $count = Notification::count();
        $this->patchAction($this->colleague, $inspection, 'cancel', ['reason' => 'Retry.'])->assertStatus(422);
        $this->assertSame($count, Notification::count());
    }

    public function test_self_cancellation_suppresses_only_the_staff_echo(): void
    {
        $inspection = $this->inspection();
        $this->patchAction($this->staff, $inspection, 'cancel', ['reason' => 'Owner requested cancellation.'])->assertOk();
        $this->assertOnlyRecipients([$this->owner], 'Inspection Cancelled');
    }

    public function test_failed_actions_generate_no_notices_and_keep_existing_business_rules(): void
    {
        $inspection = $this->inspection();
        $this->patchAction($this->colleague, $inspection, 'reschedule', ['scheduled_at' => '2026-11-01 09:00:00', 'reason' => 'Past date.'])->assertStatus(422);
        $this->patchAction($this->colleague, $inspection, 'cancel', ['reason' => ''])->assertStatus(422);
        $this->patchAction($this->colleague, $inspection, 'complete', [])->assertStatus(422);
        $this->assertSame(0, Notification::count());
        $this->assertSame('Scheduled', $inspection->fresh()->status);
        $inspection->update(['status' => 'Completed']);
        $this->patchAction($this->colleague, $inspection, 'reschedule', ['scheduled_at' => '2026-12-02 09:00:00', 'reason' => 'Invalid status.'])->assertStatus(422);
        $this->assertSame(0, Notification::count());
    }

    public function test_new_deliveries_do_not_target_super_admin_or_vet_assignees_or_old_owner_links(): void
    {
        foreach ([$this->super, $this->vet] as $assignee) {
            $inspection = $this->inspection($assignee);
            $this->patchAction($this->colleague, $inspection, 'complete', ['findings' => 'Completed on behalf.'])->assertOk();
        }
        $this->assertSame(0, Notification::whereIn('user_id', [$this->super->id, $this->vet->id])->count());
        $this->assertSame(2, Notification::where('user_id', $this->owner->id)->count());
        $this->farm->update(['user_id' => $this->vet->id]);
        $inspection = $this->inspection();
        $this->patchAction($this->staff, $inspection, 'complete', ['findings' => 'Old owner association.'])->assertOk();
        $this->assertSame(0, Notification::where('user_id', $this->vet->id)->count());
    }
}
