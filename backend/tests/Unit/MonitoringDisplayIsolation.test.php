<?php

// Standalone display decisions only. Composer autoload, with no application or database bootstrap.
declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Models\SensorReading;
use App\Services\MonitoringAssessmentService;

$service = new MonitoringAssessmentService;

function checkDisplay(bool $condition, string $message): void
{
    if (! $condition) throw new RuntimeException($message);
}

function displayHouse(int $id, string $state, ?string $missing = null): array
{
    global $service;
    $online = in_array($state, ['Safe', 'Warning', 'Critical', 'Incomplete Data'], true);
    $assigned = ! in_array($state, ['Not Monitored', 'Inactive'], true);
    $values = ['ammonia' => 4, 'moisture' => 10, 'ammonia_status' => 'Safe', 'moisture_status' => 'Safe'];
    if (in_array($state, ['Warning', 'Critical'], true)) {
        $values['ammonia_status'] = $state;
        $values['ammonia'] = $state === 'Critical' ? 40 : 30;
    }
    if ($state === 'Incomplete Data') $missing = 'moisture';
    if ($missing !== null) $values[$missing] = null;
    $assessment = $service->reading($online ? new SensorReading($values) : null);

    return ['key' => 'house:'.$id, 'poultry_house_id' => $id, 'house_name' => 'House '.$id,
        'house_status' => $state === 'Inactive' ? 'Inactive' : 'Active',
        'device_id' => $assigned ? $id : null, 'device_name' => $assigned ? 'Device '.$id : null,
        'device_status' => $assigned ? 'Active' : null, 'assignment_verified' => $assigned,
        'state' => $state, 'connectivity' => $online ? 'Online' : ($state === 'Offline' ? 'Offline' : 'Awaiting first reading'),
        'primary_assessment' => $assessment,
        'current_reading' => $online ? $values + ['id' => $id, 'recorded_at' => '2026-11-16T04:00:00Z'] : null];
}

function displayDevice(array $row): array
{
    $assessment = $row['primary_assessment'];
    $assessment['has_current_primary'] = $row['connectivity'] === 'Online' && $assessment['severity'] !== null;
    if ($row['state'] === 'Offline') $assessment['condition'] = 'Offline';

    return ['device_id' => $row['device_id'], 'device_name' => $row['device_name'],
        'poultry_house_id' => $row['poultry_house_id'], 'reading_id' => $row['current_reading']['id'] ?? null,
        'assessment' => $assessment];
}

foreach ([['bad', 'Safe', 10, 'Safe'], [4, 'Unknown', 10, 'Safe'], [4, 'Safe', null, 'Critical'], [null, 'Safe', null, 'Safe']] as [$gas, $gasStatus, $wet, $wetStatus]) {
    $result = $service->reading(new SensorReading(['ammonia' => $gas, 'ammonia_status' => $gasStatus, 'moisture' => $wet, 'moisture_status' => $wetStatus]));
    checkDisplay($result['condition'] === 'Incomplete Data', 'Invalid primary sample');
}
checkDisplay($service->reading(null)['condition'] === 'No Readings Yet', 'No sample differs from invalid sample');
checkDisplay(!displayHouse(2, 'Critical')['primary_assessment']['incomplete_data'], 'Supplementary measurements optional');
$matrix = [
    ['Safe', 'Safe', 'Safe', false], ['Safe', 'Warning', 'Warning', false],
    ['Safe', 'Critical', 'Critical', false], ['Warning', 'Critical', 'Critical', false],
    ['Safe', 'Not Monitored', 'Safe', true], ['Critical', 'Not Monitored', 'Critical', true],
    ['Safe', 'Offline', 'Safe', true], ['Not Monitored', 'Not Monitored', 'Pending Setup', true],
    ['Safe', 'Inactive', 'Safe', false], ['Critical', 'Inactive', 'Critical', false],
    ['Incomplete Data', 'Safe', 'Safe', true], ['No Readings Yet', 'Safe', 'Safe', true],
    ['Offline', 'Offline', 'Offline', true], ['No Readings Yet', 'No Readings Yet', 'No Readings Yet', true],
    ['Incomplete Data', 'Incomplete Data', 'Incomplete Data', true],
];
$fixtures = [];
foreach ($matrix as [$first, $second, $expected, $incomplete]) {
    $rows = [displayHouse(1, $first), displayHouse(2, $second)];
    $devices = array_map('displayDevice', array_values(array_filter($rows, fn ($row) => $row['device_id'] !== null)));
    $assessment = $service->display($rows, $devices, 'verified', 'Safe');
    $name = $first.' + '.$second;
    if ($first === 'Critical' && $second === 'Not Monitored') checkDisplay($assessment['coverage_description'] === '1 of 2 active houses monitored.', 'Coverage independent of complete Critical sample');
    checkDisplay($assessment['condition'] === $expected, $name.' severity');
    checkDisplay($assessment['incomplete_data'] === in_array('Incomplete Data', [$first, $second], true), $name.' completeness');
    checkDisplay($assessment['unplaced_devices'] === [], $name.' preserves valid assignments');
    $fixtures[] = ['name' => $name, 'rows' => $rows, 'display_assessment' => $assessment];
}

foreach ([['Critical', 'ammonia'], ['Critical', 'moisture'], ['Warning', 'ammonia'], ['Warning', 'moisture']] as [$severity, $missing]) {
    $partial = displayHouse(1, $severity, $missing);
    // Keep the available primary measurement abnormal when the other one is absent.
    $other = $missing === 'ammonia' ? 'moisture' : 'ammonia';
    $partial['current_reading'][$other.'_status'] = $severity;
    $partial['primary_assessment'] = $service->reading(new SensorReading($partial['current_reading']));
    $rows = [$partial, displayHouse(2, 'Safe')];
    $assessment = $service->display($rows, array_map('displayDevice', $rows), 'verified', $severity);
    checkDisplay($assessment['condition'] === $severity && $assessment['incomplete_data'], 'Partial '.$severity.' '.$missing);
    checkDisplay($assessment['complete_houses'] === 1, 'Partial measurement cannot count as complete');
    $fixtures[] = ['name' => $severity.' with missing '.$missing, 'rows' => $rows, 'display_assessment' => $assessment];
}

$safe = displayHouse(1, 'Safe');
$legacy = displayDevice(displayHouse(3, 'Critical'));
$legacy['poultry_house_id'] = null;
foreach (['verified', 'unavailable'] as $inventory) {
    $rows = $inventory === 'verified' ? [$safe] : [];
    $devices = $inventory === 'verified' ? [displayDevice($safe), $legacy] : [$legacy];
    $assessment = $service->display($rows, $devices, $inventory, 'Critical');
    checkDisplay($assessment['condition'] === 'Critical' && ! $assessment['incomplete_data'] && $assessment['coverage_incomplete'], 'Farm-only Critical '.$inventory);
    checkDisplay(str_contains($assessment['message'], 'Device 3 - Critical'), 'Identify the unplaced Critical device');
    $fixtures[] = ['name' => 'Farm-only Critical '.$inventory, 'rows' => $rows, 'inventory_status' => $inventory, 'display_assessment' => $assessment];
}
$invalid = $legacy;
$warning = displayDevice(displayHouse(3, 'Warning'));
$warning['poultry_house_id'] = null;
$warningAssessment = $service->display([], [$warning], 'unavailable', 'Warning');
checkDisplay($warningAssessment['condition'] === 'Warning', 'Farm-only Warning remains visible');
$fixtures[] = ['name' => 'Farm-only Warning unavailable', 'rows' => [], 'inventory_status' => 'unavailable', 'display_assessment' => $warningAssessment];
$invalid['poultry_house_id'] = 99;
$invalidAssessment = $service->display([$safe], [displayDevice($safe), $invalid], 'verified', 'Critical');
checkDisplay($invalidAssessment['condition'] === 'Critical', 'Invalid house attribution cannot hide current Critical');
$fixtures[] = ['name' => 'Invalid house attribution with Critical', 'rows' => [$safe], 'display_assessment' => $invalidAssessment];
$stale = $legacy;
$stale['assessment'] = $service->reading(null) + ['has_current_primary' => false];
$stale['assessment']['condition'] = 'Offline';
$staleAssessment = $service->display([$safe], [displayDevice($safe), $stale], 'verified', 'Critical');
checkDisplay($staleAssessment['condition'] === 'Safe', 'Stale Critical cannot set current severity');
$fixtures[] = ['name' => 'Stale farm-only device', 'rows' => [$safe], 'display_assessment' => $staleAssessment];
$inactive = displayHouse(3, 'Inactive');
$inactiveDevice = $legacy;
$inactiveDevice['poultry_house_id'] = 3;
$inactiveAssessment = $service->display([$safe, $inactive], [displayDevice($safe), $inactiveDevice], 'verified', 'Critical');
checkDisplay($inactiveAssessment['condition'] === 'Safe', 'Inactive house device excluded');
$fixtures[] = ['name' => 'Inactive house with retained device', 'rows' => [$safe, $inactive], 'display_assessment' => $inactiveAssessment];
$duplicate = $legacy;
$duplicate['poultry_house_id'] = 1;
checkDisplay($service->display([$safe], [displayDevice($safe), $duplicate], 'verified', 'Critical')['condition'] === 'Critical', 'A second current device cannot be hidden by the selected Safe source');
$retainedRows = [$safe, displayHouse(2, 'Offline')];
$retained = $service->display($retainedRows, array_map('displayDevice', $retainedRows), 'verified', 'Critical');
checkDisplay($retained['condition'] === 'Safe' && $retained['retained_alert_status'] === 'Critical', 'Separate current display and retained alert');
checkDisplay(str_contains($retained['message'], 'Retained alert status: Critical'), 'Disclose retained alert status');
$fixtures[] = ['name' => 'Safe with retained Critical', 'rows' => $retainedRows, 'display_assessment' => $retained];
checkDisplay($service->display([], [], 'unavailable', 'Critical')['condition'] === 'Pending Setup', 'Empty inventory cannot manufacture Safe');

echo in_array('--json', $argv, true) ? json_encode($fixtures, JSON_THROW_ON_ERROR) : 'PASS: isolated severity, coverage, assignment and retained-alert checks; no application or database bootstrap.'.PHP_EOL;
