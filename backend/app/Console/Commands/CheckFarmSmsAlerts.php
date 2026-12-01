<?php

namespace App\Console\Commands;

use App\Models\Farm;
use App\Models\FarmSmsAlertState;
use App\Services\FarmStatusService;
use Illuminate\Console\Command;

class CheckFarmSmsAlerts extends Command
{
    protected $signature = 'sms-alerts:check';

    protected $description = 'Reconcile current farm conditions and process due SMS reminders and retries';

    public function handle(FarmStatusService $statusService): int
    {
        // Direct Hostinger cron calls must respect the deployment pause too.
        if ($this->laravel->isDownForMaintenance()) {
            return self::SUCCESS;
        }

        $pending = FarmSmsAlertState::select('farm_id')
            ->where(fn ($query) => $query->whereNull('resolved_at')->orWhereNotNull('pending_token'));
        $failed = false;
        Farm::where(function ($farms) use ($pending) {
            $farms->whereIn('id', $pending)->orWhereHas('sensors', fn ($devices) => $devices
                ->where('status', 'Active')->where('last_seen_at', '>', now()->subMinutes(config('sensors.offline_after_minutes', 3))));
        })->select('id')->chunkById(100, function ($farms) use ($statusService, &$failed) {
            foreach ($farms as $farm) {
                try {
                    $statusService->syncStatus($farm);
                } catch (\Throwable $error) {
                    report($error);
                    $failed = true;
                }
            }
        });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
