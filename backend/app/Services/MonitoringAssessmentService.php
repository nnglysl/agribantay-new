<?php

namespace App\Services;

use App\Models\Farm;
use App\Models\Sensor;
use App\Models\SensorReading;
use Illuminate\Database\Eloquent\Builder;

/** Uses measured values + recorded classifications; never reclassifies thresholds. */
class MonitoringAssessmentService
{
    public const POLICY = 'primary_completeness_v1';

    public const PRIMARY = ['ammonia', 'moisture'];

    private const RANK = ['Safe' => 0, 'Warning' => 1, 'Critical' => 2];

    public function reading(?SensorReading $reading): array
    {
        $available = [];
        $missing = [];
        $severity = null;
        foreach (self::PRIMARY as $metric) {
            $value = $reading?->{$metric};
            $status = $reading?->{$metric.'_status'};
            $valid = (is_int($value) || is_float($value) || is_string($value))
                && is_numeric($value) && is_finite((float) $value) && isset(self::RANK[$status ?? '']);
            if (! $valid) {
                $missing[] = $metric;

                continue;
            }
            $available[] = $metric;
            if ($severity === null || self::RANK[$status] > self::RANK[$severity]) {
                $severity = $status;
            }
        }
        $complete = count($available) === count(self::PRIMARY);

        return ['policy' => self::POLICY, 'severity' => $severity,
            'condition' => ! $available ? ($reading ? 'Incomplete Data' : 'No Readings Yet') : (($severity !== 'Safe' || $complete) ? $severity : 'Incomplete Data'),
            'data_completeness' => $complete ? 'Complete' : ($available ? 'Incomplete' : 'Unavailable'),
            'incomplete_data' => ! $complete, 'available_primary_metrics' => $available, 'missing_primary_metrics' => $missing];
    }

    public function device(Sensor $sensor, ?SensorReading $reading): array
    {
        $recorded = $this->reading($reading);
        $fresh = $sensor->isActive() && $sensor->isOnline() && $reading
            && $reading->created_at && $reading->created_at->gt(now()->subMinutes(config('sensors.offline_after_minutes', 3)));
        $current = $fresh ? $recorded : $this->reading(null);
        if (! $sensor->isOnline() || ! $sensor->isActive()) {
            $current['condition'] = 'Offline';
        }

        return $current + ['has_current_primary' => $fresh && $recorded['severity'] !== null,
            'last_recorded_assessment' => $reading ? $recorded : null];
    }

    public function farm(Farm $farm): array
    {
        $sensors = $farm->sensors()->where('status', 'Active')->get();
        $severity = null;
        $complete = 0;
        $reporting = 0;
        $online = 0;
        $hasHistory = false;
        $missing = [];
        $missingMeasurements = false;
        $deviceAssessments = [];
        foreach ($sensors as $sensor) {
            $reading = app(CurrentMonitoringService::class)->latest($sensor, $farm->id);
            $hasHistory = $hasHistory || $reading !== null;
            $online += (int) $sensor->isOnline();
            $assessment = $this->device($sensor, $reading);
            $deviceAssessments[] = ['device_id' => $sensor->id, 'device_name' => $sensor->device_name,
                'poultry_house_id' => $sensor->poultry_house_id, 'reading_id' => $reading?->id,
                'assessment' => $assessment, 'critical_metrics' => array_values(array_filter($assessment['available_primary_metrics'],
                    fn ($metric) => $reading->{$metric.'_status'} === 'Critical')),
                'verified_house_id' => $sensor->poultry_house_id && $reading?->poultry_house_id == $sensor->poultry_house_id
                    && $sensor->current_assignment_event_id && $reading->assignment_event_id == $sensor->current_assignment_event_id ? $sensor->poultry_house_id : null];
            $complete += (int) ! $assessment['incomplete_data'];
            $reporting += (int) $assessment['has_current_primary'];
            if (($assessment['has_current_primary'] || $assessment['condition'] === 'Incomplete Data') && $assessment['incomplete_data']) {
                $missingMeasurements = true;
                $missing = array_merge($missing, $assessment['missing_primary_metrics']);
            }
            $status = $assessment['severity'];
            if ($status !== null && ($severity === null || self::RANK[$status] > self::RANK[$severity])) {
                $severity = $status;
            }
        }
        $total = $sensors->count();
        $condition = ! $total ? 'Pending Setup' : ($severity === null
            ? ($missingMeasurements ? 'Incomplete Data' : (! $online && $hasHistory ? 'Offline' : 'No Readings Yet'))
            : (($severity === 'Safe' && $missingMeasurements) ? 'Incomplete Data' : $severity));

        return ['policy' => self::POLICY, 'condition' => $condition, 'severity' => $severity,
            'data_completeness' => $missingMeasurements ? 'Incomplete' : ($reporting ? 'Complete' : 'Unavailable'),
            'incomplete_data' => $missingMeasurements, 'all_devices_complete' => $total > 0 && $complete === $total,
            'partial_coverage' => $reporting > 0 && $complete !== $total,
            'total_devices' => $total, 'complete_devices' => $complete, 'reporting_devices' => $reporting,
            'offline_devices' => $total - $online, 'missing_primary_metrics' => array_values(array_unique($missing)),
            'device_assessments' => $deviceAssessments];
    }

    /** Roll up the current house states produced by HouseMonitoringService. */
    public function houses(iterable $rows): array
    {
        $active = 0;
        $reporting = 0;
        $notMonitored = 0;
        $complete = 0;
        $offline = 0;
        $awaiting = 0;
        $missing = 0;
        $severity = null;
        $fallback = null;
        foreach ($rows as $row) {
            if ($row['poultry_house_id'] === null || $row['house_status'] !== 'Active') {
                continue;
            }
            $active++;
            $state = $row['state'];
            $partial = $row['primary_assessment']['incomplete_data'] ?? $state === 'Incomplete Data';
            $complete += (int) (isset(self::RANK[$state]) && ! $partial);
            $offline += (int) ($state === 'Offline');
            $awaiting += (int) ($state === 'No Readings Yet');
            $missing += (int) ($state === 'Incomplete Data' || (isset(self::RANK[$state]) && $partial));
            if (isset(self::RANK[$state])) {
                $reporting++;
                if ($severity === null || self::RANK[$state] > self::RANK[$severity]) {
                    $severity = $state;
                }
            } elseif ($state === 'Not Monitored') {
                $notMonitored++;
            } elseif ($state === 'Incomplete Data') {
                $fallback = 'Incomplete Data';
            } elseif ($fallback !== 'Incomplete Data' && $state === 'Offline') {
                $fallback = 'Offline';
            } elseif ($fallback === null && $state === 'No Readings Yet') {
                $fallback = 'No Readings Yet';
            }
        }

        return ['policy' => self::POLICY, 'condition' => $severity ?? $fallback ?? 'Pending Setup',
            'severity' => $severity, 'active_houses' => $active, 'reporting_houses' => $reporting,
            'not_monitored_houses' => $notMonitored, 'complete_houses' => $complete,
            'offline_houses' => $offline, 'awaiting_houses' => $awaiting, 'missing_data_houses' => $missing,
            'coverage_incomplete' => $notMonitored > 0,
            'incomplete_data' => $missing > 0];
    }

    /** Current display only. The farm() assessment continues to govern alert recovery. */
    public function displayFarm(Farm $farm, ?bool $foundationAvailable = null): array
    {
        return app(HouseMonitoringService::class)->forFarm($farm, $foundationAvailable)['display_assessment'];
    }

    public function display(array $rows, array $devices, string $inventoryStatus, ?string $retainedStatus): array
    {
        $houses = $this->houses($rows);
        $byHouse = [];
        foreach ($rows as $row) {
            if ($row['poultry_house_id'] !== null) {
                $byHouse[$row['poultry_house_id']] = $row;
            }
        }
        $condition = $houses['condition'];
        $unplaced = [];
        $missingMeasurements = $houses['missing_data_houses'] > 0;
        $total = 0;
        $complete = 0;
        $reporting = 0;
        foreach ($devices as $device) {
            $house = $byHouse[$device['poultry_house_id'] ?? 0] ?? null;
            if (($house['house_status'] ?? null) === 'Inactive') {
                continue;
            }
            $assessment = $device['assessment'];
            $total++;
            if (($assessment['has_current_primary'] || $assessment['condition'] === 'Incomplete Data') && $assessment['incomplete_data']) {
                $missingMeasurements = true;
            }
            $complete += (int) ! $assessment['incomplete_data'];
            $reporting += (int) $assessment['has_current_primary'];
            $represented = $house && $house['assignment_verified']
                && (int) $house['device_id'] === (int) $device['device_id']
                && (! $assessment['has_current_primary'] || ($house['current_reading'] !== null
                    && (int) $house['current_reading']['id'] === (int) $device['reading_id']));
            if ($represented) {
                continue;
            }
            $unplaced[] = ['device_id' => $device['device_id'], 'device_name' => $device['device_name'],
                'condition' => $assessment['condition'], 'has_current_primary' => $assessment['has_current_primary'],
                'reason' => $device['poultry_house_id'] ? 'House assignment or reading attribution requires review' : 'House not selected'];
            $severity = $assessment['severity'];
            if ($assessment['has_current_primary'] && in_array($severity, ['Warning', 'Critical'], true)
                && self::RANK[$severity] > (self::RANK[$condition] ?? -1)) {
                $condition = $severity;
            }
        }
        $known = in_array($inventoryStatus, ['verified', 'dummy_approved'], true);
        $incomplete = $houses['incomplete_data'] || $houses['coverage_incomplete'] || ! $known || count($unplaced) > 0;
        if ($missingMeasurements && ! isset(self::RANK[$condition])) {
            $condition = 'Incomplete Data';
        }
        $messages = [];
        if ($condition === 'Safe' && ($incomplete || $houses['offline_houses'] || $houses['awaiting_houses'])) {
            $messages[] = 'Safe among fully assessed reporting houses.';
        }
        foreach (['not_monitored_houses' => 'not monitored', 'offline_houses' => 'offline',
            'awaiting_houses' => 'awaiting readings', 'missing_data_houses' => 'missing primary readings'] as $key => $label) {
            if ($houses[$key] > 0) {
                $messages[] = $houses[$key].' active house(s) '.$label.'.';
            }
        }
        if (! $known) {
            $messages[] = 'House inventory is '.$inventoryStatus.'.';
        }
        foreach ($unplaced as $device) {
            $messages[] = $device['device_name'].' - '.$device['condition'].'. '.$device['reason'].'.';
        }
        if (in_array($retainedStatus, ['Warning', 'Critical'], true) && $retainedStatus !== $condition) {
            $messages[] = 'Retained alert status: '.$retainedStatus.'.';
        }

        return array_merge($houses, ['policy' => 'current_house_display_v1', 'condition' => $condition,
            'severity' => isset(self::RANK[$condition]) ? $condition : null,
            'incomplete_data' => $missingMeasurements, 'coverage_incomplete' => ! $known || $houses['not_monitored_houses'] > 0 || count($unplaced) > 0,
            'coverage_description' => $known ? ($houses['active_houses'] - $houses['not_monitored_houses']).' of '.$houses['active_houses'].' active houses monitored.' : 'House inventory unverified.',
            'data_completeness' => $missingMeasurements ? 'Incomplete' : ($reporting ? 'Complete' : 'Unavailable'),
            'total_devices' => $total, 'complete_devices' => $complete, 'reporting_devices' => $reporting,
            'unplaced_devices' => $unplaced, 'retained_alert_status' => $retainedStatus,
            'message' => implode(' ', $messages)]);
    }

    public function breakdown(iterable $farms): array
    {
        $counts = array_fill_keys(['normal', 'warning', 'critical', 'pending_setup', 'incomplete_data', 'offline', 'no_readings_yet', 'incomplete_coverage'], 0);
        $keys = ['Safe' => 'normal', 'Warning' => 'warning', 'Critical' => 'critical', 'Pending Setup' => 'pending_setup',
            'Incomplete Data' => 'incomplete_data', 'Offline' => 'offline', 'No Readings Yet' => 'no_readings_yet'];
        foreach ($farms as $farm) {
            $a = $this->farm($farm);
            $counts[$keys[$a['condition']]]++;
            if ($a['incomplete_data']) {
                $counts['incomplete_coverage']++;
            }
        }

        return $counts;
    }

    public function readingCounts(Builder $query): array
    {
        $row = (clone $query)->reorder()->selectRaw('COUNT(*) AS total, SUM(CASE WHEN ammonia IS NOT NULL AND moisture IS NOT NULL THEN 1 ELSE 0 END) AS complete, SUM(CASE WHEN ammonia IS NULL AND moisture IS NULL THEN 1 ELSE 0 END) AS unavailable')->first();
        $total = (int) $row->total;
        $complete = (int) $row->complete;

        return ['policy' => self::POLICY, 'total_readings' => $total, 'complete_readings' => $complete,
            'incomplete_readings' => $total - $complete, 'no_primary_readings' => (int) $row->unavailable];
    }
}
