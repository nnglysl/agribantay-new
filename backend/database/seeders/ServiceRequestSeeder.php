<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Database\Seeders\Support\DemoSeederGuard;
use Database\Seeders\Support\DemoFixtureData;
use App\Models\ServiceRequest;

class ServiceRequestSeeder extends Seeder
{
    public function run(): void
    {
        DemoSeederGuard::assertActive();
        $requests = [
            [
                'request_number' => 'SR-1010',
                'farm_id'        => 2,
                'requested_by'   => 4,
                'accepted_by'    => null,
                'service_type'   => 'Odor Control Request',
                'notes'          => 'High ammonia levels detected.',
                'status'         => 'Pending',
                'priority'       => 'Critical',
                'scheduled_at'   => null,
            ],
        ];

        foreach ($requests as $request) {
            $farm = DemoFixtureData::farm($request['farm_id']);
            $request['farm_id'] = $farm->id;
            $request['requested_by'] = $farm->user_id;
            ServiceRequest::create($request);
        }
    }
}
