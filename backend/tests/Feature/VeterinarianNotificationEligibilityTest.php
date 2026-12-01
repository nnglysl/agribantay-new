<?php

namespace Tests\Feature;

use App\Models\{Farm, Notification, ServiceRequest, User};
use App\Support\ServiceTypes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Tests\TestCase;

/** Role-specific notification verification in a private, in-memory database only. */
class VeterinarianNotificationEligibilityTest extends TestCase
{
    private array $users;
    private array $historical;
    private Farm $farm;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.vet_notifications' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
        ], 'cache.default' => 'array', 'session.driver' => 'array']);
        DB::setDefaultConnection('vet_notifications');
        DB::purge('vet_notifications');
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            foreach (['first_name', 'last_name', 'mobile_number', 'email', 'password', 'role', 'status'] as $field) $table->string($field)->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->timestamps();
        });
        Schema::create('farms', function (Blueprint $table) {
            $table->id(); $table->foreignId('user_id')->constrained();
            foreach (['farm_name', 'owner_name', 'mobile_number', 'farm_size', 'status', 'current_status'] as $field) $table->string($field)->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->id(); $table->foreignId('user_id')->constrained();
            $table->string('title'); $table->text('message');
            $table->string('type')->nullable(); $table->string('link')->nullable();
            $table->boolean('is_read')->default(false); $table->timestamps();
        });
        Schema::create('service_requests', function (Blueprint $table) {
            $table->id(); $table->string('request_number')->unique();
            $table->foreignId('farm_id')->constrained();
            $table->unsignedBigInteger('requested_by')->nullable(); $table->unsignedBigInteger('accepted_by')->nullable();
            foreach (['service_type', 'status', 'priority'] as $field) $table->string($field);
            $table->text('notes')->nullable(); $table->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id')->nullable();
            foreach (['role', 'action', 'details', 'type'] as $field) $table->text($field)->nullable();
            $table->timestamps();
        });
        // Production uses MySQL SUBSTRING when allocating the existing request
        // number; use the equivalent function inside this SQLite fixture only.
        DB::connection()->getPdo()->sqliteCreateFunction('SUBSTRING', fn ($text, $start) => substr((string) $text, $start - 1), 2);

        $this->users = [];
        $this->historical = [];
        foreach (['vet', 'admin', 'super_admin', 'farm_owner'] as $index => $role) {
            $this->users[$role] = User::create(['first_name' => 'Local', 'last_name' => $role === 'vet' ? 'Veterinarian' : $role,
                'role' => $role, 'status' => 'active', 'mobile_number' => '0900000000'.$index]);
            $this->historical[$role] = $this->seedNotices($this->users[$role]);
        }
        $this->farm = Farm::create(['user_id' => $this->users['farm_owner']->id, 'farm_name' => 'Calansayan Poultry Farm',
            'owner_name' => 'Local Farmer', 'farm_size' => 'Small', 'status' => 'Active', 'current_status' => 'Safe']);
    }

    protected function tearDown(): void
    {
        DB::purge('vet_notifications');
        parent::tearDown();
    }

    private function seedNotices(User $user): array
    {
        $rows = [];
        foreach ([
            ['New Service Request', 'New Farm Biosecurity Request from "Calansayan Poultry Farm" (Local Farmer).', 'Request Update', false, '/vet/vaccination-requests'],
            ['New Service Request', 'New Blood Test Request from "Aya Poultry Farm". Notes mention Critical ammonia conditions.', 'Request Update', false, '/vet/vaccination-requests'],
            ['Inspection Scheduled', 'Your authorized farm visit is scheduled for Calansayan Poultry Farm.', 'Inspection Scheduled', true, '/vet/farms/1'],
            ['Critical Farm Alert', 'Critical ammonia and manure moisture at Calansayan Poultry Farm.', 'Sensor Alert', false, '/vet/farms/1'],
            ['Farm Condition Warning', 'Warning sensor conditions at Aya Poultry Farm.', 'Sensor Alert', false, '/vet/farms/2'],
            ['Farm Condition Normalized', 'Farm monitoring has recovered to Safe.', 'Sensor Alert', true, '/vet/farms/1'],
        ] as [$title, $message, $type, $isRead, $link]) {
            $rows[] = Notification::create(['user_id' => $user->id, 'title' => $title, 'message' => $message,
                'type' => $type, 'is_read' => $isRead, 'link' => $link]);
        }
        return $rows;
    }

    private function bell(User $user, int $limit = 100)
    {
        return $this->actingAs($user, 'sanctum')->getJson('/api/notifications?limit='.$limit)->assertOk();
    }

    public function test_historical_monitoring_rows_are_hidden_only_from_vet_list_counts_and_pagination_without_deletion(): void
    {
        $stored = Notification::orderBy('id')->get()->map->getAttributes()->all();
        $payloads = [];
        foreach ($this->users as $role => $user) {
            $isVet = $role === 'vet';
            $total = ['vet' => 3, 'admin' => 4, 'super_admin' => 3, 'farm_owner' => 6][$role];
            $unread = $role === 'farm_owner' ? 4 : 2;
            $payload = $this->bell($user)->assertJsonPath('total_count', $total)
                ->assertJsonPath('unread_count', $unread)->assertJsonPath('has_more', false)
                ->assertJsonCount($total, 'data')->json();
            foreach ($payload['data'] as $notice) $this->assertSame($user->id, $notice['user_id']);
            $types = array_column($payload['data'], 'type');
            if ($isVet) {
                $this->assertNotContains('Sensor Alert', $types);
                $this->assertSame(2, count(array_filter($types, fn ($type) => $type === 'Request Update')));
                $this->assertStringContainsString('Critical ammonia', collect($payload['data'])->firstWhere('id', $this->historical[$role][1]->id)['message']);
            } else {
                $this->assertSame(3, count(array_filter($types, fn ($type) => $type === 'Sensor Alert')));
            }
            $this->bell($user, 2)->assertJsonCount(2, 'data')->assertJsonPath('has_more', true)
                ->assertJsonPath('total_count', $total)->assertJsonPath('unread_count', $unread);
            $payloads[$role] = $payload;
        }
        $this->assertSame($stored, Notification::orderBy('id')->get()->map->getAttributes()->all());
        Http::assertNothingSent();

        if ($path = getenv('VET_NOTIFICATION_FIXTURE_PATH')) {
            $directory = realpath(dirname($path));
            $this->assertNotFalse($directory);
            $this->assertStringStartsWith(strtolower(realpath(sys_get_temp_dir())), strtolower($directory));
            file_put_contents($path, json_encode($payloads, JSON_THROW_ON_ERROR));
        }
    }

    public function test_null_type_and_unchanged_service_notices_remain_visible_for_veterinarians(): void
    {
        $notice = Notification::create(['user_id' => $this->users['vet']->id, 'title' => 'Authorized veterinary notice',
            'message' => 'Service notification without a historical type value.', 'type' => null, 'link' => '/vet/vaccination-requests', 'is_read' => false]);
        $data = $this->bell($this->users['vet'])->assertJsonPath('total_count', 4)->assertJsonPath('unread_count', 3)->json('data');
        $this->assertContains($notice->id, array_column($data, 'id'));
    }

    public function test_read_actions_cannot_reach_hidden_or_foreign_records_and_read_all_preserves_them(): void
    {
        $vet = $this->users['vet'];
        $hidden = $this->historical['vet'][3];
        $foreign = $this->historical['admin'][0];
        $hiddenRows = Notification::where('user_id', $vet->id)->where('type', 'Sensor Alert')->orderBy('id')->get()->map->getAttributes()->all();
        $foreignRows = Notification::where('user_id', '!=', $vet->id)->orderBy('id')->get()->map->getAttributes()->all();
        $beforeCount = Notification::count();
        $this->actingAs($vet, 'sanctum')->patchJson('/api/notifications/'.$hidden->id.'/read')->assertNotFound();
        $this->patchJson('/api/notifications/'.$foreign->id.'/read')->assertNotFound();
        $this->patchJson('/api/notifications/'.$this->historical['vet'][0]->id.'/read')->assertOk();
        $this->bell($vet)->assertJsonPath('unread_count', 1);
        $this->patchJson('/api/notifications/read-all')->assertOk();
        $this->bell($vet)->assertJsonPath('unread_count', 0)->assertJsonCount(3, 'data');
        $this->assertSame($hiddenRows, Notification::where('user_id', $vet->id)->where('type', 'Sensor Alert')->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($foreignRows, Notification::where('user_id', '!=', $vet->id)->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($beforeCount, Notification::count());
    }

    public function test_existing_farm_biosecurity_and_blood_test_submissions_still_notify_active_vets(): void
    {
        $inactive = User::create(['first_name' => 'Inactive', 'last_name' => 'Veterinarian', 'role' => 'vet', 'status' => 'inactive']);
        $activeOtherVet = User::create(['first_name' => 'Other', 'last_name' => 'Veterinarian', 'role' => 'vet', 'status' => 'active']);
        $beforeByUser = Notification::all()->countBy('user_id');
        foreach ([ServiceTypes::FARM_BIOSECURITY, ServiceTypes::BLOOD_TEST] as $type) {
            $this->actingAs($this->users['farm_owner'], 'sanctum')->postJson('/api/farmer/service-requests', [
                'farm_id' => $this->farm->id, 'service_type' => $type, 'notes' => 'Synthetic notification eligibility check',
            ])->assertOk()->assertJsonPath('data.service_type', $type);
        }
        $this->assertSame(2, ServiceRequest::count());
        foreach ([$this->users['vet'], $activeOtherVet] as $recipient) {
            $this->assertSame(($beforeByUser[$recipient->id] ?? 0) + 2, Notification::where('user_id', $recipient->id)->count());
        }
        $this->assertSame(0, Notification::where('user_id', $inactive->id)->count());
        foreach (['admin', 'super_admin', 'farm_owner'] as $role) $this->assertSame($beforeByUser[$this->users[$role]->id], Notification::where('user_id', $this->users[$role]->id)->count());
        $new = Notification::where('user_id', $this->users['vet']->id)->where('id', '>', $this->historical['farm_owner'][5]->id)->get();
        $this->assertCount(2, $new);
        foreach ($new as $notice) {
            $this->assertSame('Request Update', $notice->type);
            $this->assertSame('/vet/vaccination-requests', $notice->link);
            $this->assertFalse($notice->is_read);
        }
        $this->bell($this->users['vet'])->assertJsonPath('total_count', 5)->assertJsonPath('unread_count', 4);
        Http::assertNothingSent();
    }
}
