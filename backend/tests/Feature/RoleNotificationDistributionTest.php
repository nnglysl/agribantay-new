<?php

namespace Tests\Feature;

use App\Models\{Farm, Notification, ServiceRequest, User};
use App\Services\SuperAdminNotifier;
use App\Support\ServiceTypes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Tests\TestCase;

/** Notification-only scenarios in isolated SQLite memory; no real DB/providers. */
class RoleNotificationDistributionTest extends TestCase
{
    private array $users;
    private array $visible;
    private array $hidden;
    private Farm $farm;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.role_notices' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ], 'cache.default' => 'array', 'session.driver' => 'array']);
        DB::setDefaultConnection('role_notices');
        DB::purge('role_notices');
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            foreach (['first_name', 'last_name', 'mobile_number', 'email', 'password', 'role', 'status'] as $field) $table->string($field)->nullable();
            $table->boolean('must_change_password')->default(false); $table->timestamps();
        });
        Schema::create('farms', function (Blueprint $table) {
            $table->id(); $table->foreignId('user_id')->constrained();
            foreach (['farm_name', 'owner_name', 'mobile_number', 'farm_size', 'status', 'current_status'] as $field) $table->string($field)->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->id(); $table->foreignId('user_id')->constrained(); $table->string('title'); $table->text('message');
            $table->string('type')->nullable(); $table->string('link')->nullable();
            $table->boolean('is_read')->default(false); $table->timestamps();
        });
        Schema::create('service_requests', function (Blueprint $table) {
            $table->id(); $table->string('request_number')->unique(); $table->foreignId('farm_id')->constrained();
            $table->unsignedBigInteger('requested_by')->nullable(); $table->unsignedBigInteger('accepted_by')->nullable();
            foreach (['service_type', 'status', 'priority'] as $field) $table->string($field);
            foreach (['notes', 'completion_notes', 'reschedule_reason', 'decline_reason'] as $field) $table->text($field)->nullable();
            foreach (['scheduled_at', 'previous_scheduled_at', 'completed_at'] as $field) $table->timestamp($field)->nullable();
            $table->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable();
            foreach (['role', 'action', 'details', 'type'] as $field) $table->text($field)->nullable();
            $table->timestamps();
        });
        Schema::create('service_request_attachments', function (Blueprint $table) {
            $table->id(); $table->foreignId('service_request_id')->constrained();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            foreach (['original_name', 'file_path', 'mime_type'] as $field) $table->string($field);
            $table->unsignedBigInteger('file_size'); $table->timestamps();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('SUBSTRING', fn ($text, $start) => substr((string) $text, $start - 1), 2);
        $this->users = $this->visible = $this->hidden = [];
        foreach (['super_admin', 'admin', 'farm_owner', 'vet'] as $index => $role) {
            $this->users[$role] = User::create(['first_name' => 'Local', 'last_name' => match ($role) {
                'super_admin' => 'Super Admin', 'admin' => 'Assigned Staff', 'farm_owner' => 'Farm Owner', default => 'Veterinarian',
            }, 'mobile_number' => '0900000000'.$index, 'role' => $role, 'status' => 'active']);
        }
        $this->farm = Farm::create(['user_id' => $this->users['farm_owner']->id, 'farm_name' => 'Calansayan Poultry Farm',
            'owner_name' => 'Local Farmer', 'farm_size' => 'Small', 'status' => 'Active', 'current_status' => 'Safe']);
        $this->seedHistorical();
    }

    protected function tearDown(): void
    {
        DB::purge('role_notices');
        parent::tearDown();
    }

    private function notice(string $role, string $title, string $type, string $message, bool $read = false, ?string $link = null): Notification
    {
        return Notification::create(['user_id' => $this->users[$role]->id, 'title' => $title, 'type' => $type,
            'message' => $message, 'is_read' => $read, 'link' => $link ?? '/'.$role.'/dashboard']);
    }

    private function seedHistorical(): void
    {
        $this->visible['super_admin'] = [
            $this->notice('super_admin', 'Critical Condition Detected', 'Sensor Alert', 'Critical condition detected at "Calansayan Poultry Farm". Please review and schedule an inspection.', false, '/admin/farms/1'),
            $this->notice('super_admin', 'Farm Non-Compliant: Annual Manure Clean-out', 'maintenance_overdue', '"Aya Poultry Farm" is Non-Compliant with annual manure clean-out.', false, '/superadmin/farms/2'),
            $this->notice('super_admin', 'Farm Non-Compliant: Annual Manure Clean-out', 'maintenance_overdue', '"Calansayan Poultry Farm" was recorded as Non-Compliant.', true, '/superadmin/farms/1'),
        ];
        foreach (['Inspection Scheduled', 'Inspection Rescheduled', 'Inspection Cancelled', 'Inspection Completed', 'Request Update'] as $type) {
            $this->hidden['super_admin'][] = $this->notice('super_admin', $type === 'Request Update' ? 'New Service Request' : $type,
                $type, 'Routine historical event for "Calansayan Poultry Farm".', false, $type === 'Request Update' ? '/superadmin/service-requests' : '/superadmin/inspections');
        }
        $this->visible['admin'] = [
            $this->notice('admin', 'Inspection Rescheduled', 'Inspection Rescheduled', 'Your assigned inspection at "Calansayan Poultry Farm" was rescheduled to December 8, 2026.', false, '/admin/inspections'),
            $this->notice('admin', 'Critical Condition Detected', 'Sensor Alert', 'Critical condition detected at "Aya Poultry Farm".', false, '/admin/farms/2'),
            $this->notice('admin', 'Farm Non-Compliant: Annual Manure Clean-out', 'maintenance_overdue', '"Calansayan Poultry Farm" is Non-Compliant.', true, '/admin/farms/1'),
        ];
        $this->hidden['admin'] = [
            $this->notice('admin', 'Inspection Scheduled', 'Inspection Scheduled',
                'You scheduled an inspection for "Calansayan Poultry Farm" on December 2, 2026.', false, '/admin/inspections'),
            $this->notice('admin', 'New Service Request', 'Request Update',
                'New Blood Test Request from "Calansayan Poultry Farm".', false, '/admin/service-requests'),
        ];
        $this->visible['farm_owner'] = [
            $this->notice('farm_owner', 'Blood Test Request Scheduled', 'Request Update', 'Your Blood Test Request for "Calansayan Poultry Farm" has been scheduled.', false, '/farmowner/service-requests'),
            $this->notice('farm_owner', 'Inspection Rescheduled', 'Inspection Rescheduled', 'Your inspection at "Calansayan Poultry Farm" was rescheduled to December 8, 2026.', false, '/farmowner/inspections'),
            $this->notice('farm_owner', 'Farm Condition Normalized', 'Sensor Alert', 'Your farm conditions have recovered to Safe.', true, '/farmowner/dashboard'),
        ];
        $this->hidden['farm_owner'] = [];
        $this->visible['vet'] = [
            $this->notice('vet', 'New Service Request', 'Request Update', 'New Farm Biosecurity Request from "Calansayan Poultry Farm".', false, '/vet/vaccination-requests'),
            $this->notice('vet', 'New Service Request', 'Request Update', 'New Blood Test Request from "Aya Poultry Farm". Notes mention Critical ammonia conditions.', false, '/vet/vaccination-requests'),
            $this->notice('vet', 'Inspection Scheduled', 'Inspection Scheduled', 'Your existing authorized farm visit is scheduled.', true, '/vet/farms/1'),
        ];
        $this->hidden['vet'] = [$this->notice('vet', 'Critical Farm Alert', 'Sensor Alert', 'Historical environmental alert.', false, '/vet/farms/1')];
    }

    private function bell(string $role, int $limit = 100)
    {
        return $this->actingAs($this->users[$role], 'sanctum')->getJson('/api/notifications?limit='.$limit)->assertOk();
    }

    public function test_historical_visibility_counts_read_actions_and_role_fixtures(): void
    {
        $stored = Notification::orderBy('id')->get()->map->getAttributes()->all();
        $payloads = [];
        foreach ($this->users as $role => $user) {
            $payload = $this->bell($role)->assertJsonPath('total_count', 3)->assertJsonPath('unread_count', 2)
                ->assertJsonPath('has_more', false)->assertJsonCount(3, 'data')->json();
            $this->assertEqualsCanonicalizing(array_map(fn ($n) => $n->id, $this->visible[$role]), array_column($payload['data'], 'id'));
            foreach ($payload['data'] as $notice) $this->assertSame($user->id, $notice['user_id']);
            $this->bell($role, 1)->assertJsonCount(1, 'data')->assertJsonPath('total_count', 3)
                ->assertJsonPath('unread_count', 2)->assertJsonPath('has_more', true);
            $payloads[$role] = $payload;
        }
        $this->assertSame($stored, Notification::orderBy('id')->get()->map->getAttributes()->all());
        if ($path = getenv('VET_ROLE_NOTIFICATION_FIXTURE_PATH')) {
            $directory = realpath(dirname($path));
            $this->assertNotFalse($directory);
            $this->assertStringStartsWith(strtolower(realpath(sys_get_temp_dir())), strtolower($directory));
            file_put_contents($path, json_encode($payloads, JSON_THROW_ON_ERROR));
        }
        $beforeCount = Notification::count();
        foreach (['super_admin', 'admin', 'vet'] as $role) {
            $ids = array_map(fn ($n) => $n->id, $this->hidden[$role]);
            $hiddenBefore = Notification::whereIn('id', $ids)->orderBy('id')->get()->map->getAttributes()->all();
            $foreign = $this->visible['farm_owner'][0];
            $this->actingAs($this->users[$role], 'sanctum')->patchJson('/api/notifications/'.$ids[0].'/read')->assertNotFound();
            $this->patchJson('/api/notifications/'.$foreign->id.'/read')->assertNotFound();
            $this->patchJson('/api/notifications/'.$this->visible[$role][0]->id.'/read')->assertOk();
            $this->bell($role)->assertJsonPath('unread_count', 1);
            $this->patchJson('/api/notifications/read-all')->assertOk();
            $this->bell($role)->assertJsonPath('unread_count', 0);
            $this->assertSame($hiddenBefore, Notification::whereIn('id', $ids)->orderBy('id')->get()->map->getAttributes()->all());
        }
        $this->assertSame($beforeCount, Notification::count());
        $this->bell('farm_owner')->assertJsonPath('unread_count', 2);
        Http::assertNothingSent();
    }

    public function test_staff_historical_filter_preserves_assignment_notices_and_ambiguous_records(): void
    {
        $assigned = $this->notice('admin', 'Inspection Scheduled', 'Inspection Scheduled', 'You have been assigned an inspection for "Aya Poultry Farm".', false, '/admin/inspections');
        $ambiguous = $this->notice('admin', 'Inspection Scheduled', 'Inspection Scheduled', 'An inspection is scheduled for "Aya Poultry Farm".', false, '/admin/inspections');
        $differentLink = $this->notice('admin', 'Inspection Scheduled', 'Inspection Scheduled', 'You scheduled an inspection for "Aya Poultry Farm" on December 2, 2026.', false, '/admin/farms/2');
        $differentType = $this->notice('admin', 'Inspection Completed', 'Inspection Completed', 'You scheduled an inspection for "Aya Poultry Farm" on December 2, 2026.', false, '/admin/inspections');
        $ids = array_column($this->bell('admin')->json('data'), 'id');
        foreach ([$assigned, $ambiguous, $differentLink, $differentType] as $notice) $this->assertContains($notice->id, $ids);
        $this->assertNotContains($this->hidden['admin'][0]->id, $ids);
        $this->assertNotContains($this->hidden['admin'][1]->id, $ids);
    }

    public function test_super_admin_helper_suppresses_routine_copies_without_affecting_other_recipient_channels(): void
    {
        $this->actingAs($this->users['vet'], 'sanctum');
        $before = Notification::count();
        foreach (['Inspection Scheduled', 'Inspection Rescheduled', 'Inspection Cancelled', 'Inspection Completed', 'Request Update'] as $type) {
            SuperAdminNotifier::notify('Routine action', 'Routine action for "Calansayan Poultry Farm".', $type, '/superadmin/service-requests');
        }
        $this->assertSame($before, Notification::count());
        $this->bell('super_admin')->assertJsonPath('total_count', 3)->assertJsonPath('unread_count', 2);
        Http::assertNothingSent();
    }

    public function test_existing_nullable_notification_fields_are_not_hidden_by_new_role_filters(): void
    {
        foreach ($this->users as $role => $user) {
            $notice = Notification::create(['user_id' => $user->id, 'title' => 'Existing authorized notice',
                'type' => null, 'link' => null, 'message' => 'An existing notice with no structured type.', 'is_read' => false]);
            $this->assertContains($notice->id, array_column($this->bell($role)->json('data'), 'id'));
        }
    }

    private function requestRecord(string $type = ServiceTypes::BLOOD_TEST, string $status = 'Scheduled', ?int $acceptor = null): ServiceRequest
    {
        return ServiceRequest::create(['request_number' => 'SR-'.(1000 + ServiceRequest::count()), 'farm_id' => $this->farm->id,
            'requested_by' => $this->users['farm_owner']->id, 'accepted_by' => $acceptor ?? $this->users['vet']->id,
            'service_type' => $type, 'status' => $status, 'priority' => 'Medium', 'scheduled_at' => '2026-12-02 02:00:00']);
    }

    private function assertOnlyOwnerNoticeAfter(int $before, string $titlePart): Notification
    {
        $new = Notification::where('id', '>', $before)->get();
        $this->assertCount(1, $new);
        $notice = $new->first();
        $this->assertSame($this->users['farm_owner']->id, $notice->user_id);
        $this->assertSame('Request Update', $notice->type);
        $this->assertSame('/farmowner/service-requests', $notice->link);
        $this->assertStringContainsString($titlePart, $notice->title);
        $this->assertFalse($notice->is_read);
        return $notice;
    }

    public function test_vet_rescheduling_notifies_only_original_requester_with_new_date_after_success(): void
    {
        $sr = $this->requestRecord(); $before = Notification::max('id');
        $this->actingAs($this->users['vet'], 'sanctum')->patchJson('/api/vet/vaccination-requests/'.$sr->id.'/reschedule', [
            'scheduled_at' => '2026-12-08T09:30', 'reason' => 'Owner availability',
        ])->assertOk();
        $notice = $this->assertOnlyOwnerNoticeAfter($before, 'Rescheduled');
        $this->assertStringContainsString('December 8, 2026', $notice->message);
        $this->assertStringContainsString($this->farm->farm_name, $notice->message);
        $this->assertSame('Scheduled', $sr->fresh()->status);
        $this->assertSame('2026-12-08 01:30:00', $sr->fresh()->scheduled_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-02 02:00:00', $sr->fresh()->previous_scheduled_at->format('Y-m-d H:i:s'));
        $otherVet = User::create(['first_name' => 'Other', 'last_name' => 'Vet', 'role' => 'vet', 'status' => 'active']);
        $count = Notification::count();
        $this->actingAs($otherVet, 'sanctum')->patchJson('/api/vet/vaccination-requests/'.$sr->id.'/reschedule', [
            'scheduled_at' => '2026-12-10T09:30', 'reason' => 'Not authorized',
        ])->assertForbidden();
        $this->assertSame($count, Notification::count());
        $sr->update(['status' => 'Completed']);
        $this->actingAs($this->users['vet'], 'sanctum')->patchJson('/api/vet/vaccination-requests/'.$sr->id.'/reschedule', [
            'scheduled_at' => '2026-12-10T09:30', 'reason' => 'Invalid state',
        ])->assertStatus(422);
        $this->assertSame($count, Notification::count());
        Http::assertNothingSent();
    }

    public function test_admin_rescheduling_and_cancellation_deliver_only_to_original_requester(): void
    {
        $sr = $this->requestRecord(); $before = Notification::max('id');
        $this->actingAs($this->users['super_admin'], 'sanctum')->patchJson('/api/admin/service-requests/'.$sr->id.'/reschedule', [
            'scheduled_at' => '2026-12-08T09:30', 'reason' => 'Updated availability',
        ])->assertOk();
        $this->assertStringContainsString('December 8, 2026', $this->assertOnlyOwnerNoticeAfter($before, 'Rescheduled')->message);
        $sr->update(['decline_reason' => 'Owner requested postponement']);
        $before = Notification::max('id');
        $this->patchJson('/api/admin/service-requests/'.$sr->id.'/cancel')->assertOk();
        $notice = $this->assertOnlyOwnerNoticeAfter($before, 'Cancelled');
        $this->assertStringContainsString('Owner requested postponement', $notice->message);
        $this->assertSame('Cancelled', $sr->fresh()->status);
        $this->assertSame('2026-12-08 01:30:00', $sr->fresh()->scheduled_at->format('Y-m-d H:i:s'));
        $count = Notification::count();
        $this->patchJson('/api/admin/service-requests/'.$sr->id.'/cancel')->assertOk();
        $this->assertSame($count, Notification::count(), 'Repeated successful cancellation response must not create another notice');
        $another = $this->requestRecord(ServiceTypes::FARM_BIOSECURITY);
        $count = Notification::count();
        $this->actingAs($this->users['admin'], 'sanctum')->patchJson('/api/admin/service-requests/'.$another->id.'/cancel')->assertForbidden();
        $this->patchJson('/api/admin/service-requests/'.$another->id.'/reschedule', [
            'scheduled_at' => '2026-12-09T09:30', 'reason' => 'Wrong role',
        ])->assertForbidden();
        $this->assertSame($count, Notification::count());
        Http::assertNothingSent();
    }

    public function test_new_vet_requests_still_notify_active_vets_without_super_admin_or_staff_copies(): void
    {
        $otherVet = User::create(['first_name' => 'Other', 'last_name' => 'Vet', 'role' => 'vet', 'status' => 'active']);
        $inactive = User::create(['first_name' => 'Inactive', 'last_name' => 'Vet', 'role' => 'vet', 'status' => 'inactive']);
        $before = Notification::max('id');
        foreach ([ServiceTypes::FARM_BIOSECURITY, ServiceTypes::BLOOD_TEST] as $type) {
            $this->actingAs($this->users['farm_owner'], 'sanctum')->postJson('/api/farmer/service-requests', [
                'farm_id' => $this->farm->id, 'service_type' => $type,
            ])->assertOk();
        }
        $new = Notification::where('id', '>', $before)->get();
        $this->assertCount(4, $new);
        $this->assertEqualsCanonicalizing([$this->users['vet']->id, $this->users['vet']->id, $otherVet->id, $otherVet->id], $new->pluck('user_id')->all());
        $this->assertFalse($new->contains('user_id', $inactive->id));
        foreach ($new as $notice) $this->assertSame('Request Update', $notice->type);
        $this->bell('vet')->assertJsonPath('total_count', 5)->assertJsonPath('unread_count', 4);
        Http::assertNothingSent();
    }

    public function test_existing_owner_scheduling_decline_completion_and_completion_undone_notices_are_retained(): void
    {
        $sr = $this->requestRecord(ServiceTypes::BLOOD_TEST, 'Pending');
        $before = Notification::max('id');
        $this->actingAs($this->users['vet'], 'sanctum')->patchJson('/api/vet/vaccination-requests/'.$sr->id.'/accept', [
            'scheduled_at' => '2026-12-08T09:30',
        ])->assertOk();
        $this->assertOnlyOwnerNoticeAfter($before, 'Scheduled');
        $before = Notification::max('id');
        $this->patchJson('/api/vet/vaccination-requests/'.$sr->id.'/complete', [
            'completion_notes' => 'Blood test visit completed; no real sample or uploaded document.',
        ])->assertOk();
        $this->assertOnlyOwnerNoticeAfter($before, 'Completed');
        $before = Notification::max('id');
        $this->patchJson('/api/vet/vaccination-requests/'.$sr->id.'/reopen')->assertOk();
        $this->assertOnlyOwnerNoticeAfter($before, 'Completion Undone');
        $pending = $this->requestRecord(ServiceTypes::FARM_BIOSECURITY, 'Pending');
        $before = Notification::max('id');
        $this->patchJson('/api/vet/vaccination-requests/'.$pending->id.'/decline', [
            'decline_reason' => 'Owner requested another service date.',
        ])->assertOk();
        $notice = $this->assertOnlyOwnerNoticeAfter($before, 'Declined');
        $this->assertStringContainsString('Owner requested another service date.', $notice->message);
        Http::assertNothingSent();
    }

    public function test_new_owner_delivery_never_creates_a_vet_notice_from_an_old_requester_association(): void
    {
        $sr = $this->requestRecord();
        $sr->update(['requested_by' => $this->users['vet']->id]);
        $before = Notification::count();
        $this->actingAs($this->users['vet'], 'sanctum')->patchJson('/api/vet/vaccination-requests/'.$sr->id.'/reschedule', [
            'scheduled_at' => '2026-12-08T09:30', 'reason' => 'Existing requester role changed',
        ])->assertOk();
        $this->assertSame($before, Notification::count());
        $this->actingAs($this->users['super_admin'], 'sanctum')->patchJson('/api/admin/service-requests/'.$sr->id.'/reschedule', [
            'scheduled_at' => '2026-12-09T09:30', 'reason' => 'Existing requester role changed',
        ])->assertOk();
        $this->assertSame($before, Notification::count());
        $this->patchJson('/api/admin/service-requests/'.$sr->id.'/cancel')->assertOk();
        $this->assertSame($before, Notification::count());
        Http::assertNothingSent();
    }
}
