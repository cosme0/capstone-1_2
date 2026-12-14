<?php
declare(strict_types=1);
require __DIR__ . '/../lib/store.php';
require __DIR__ . '/../lib/auth.php';

require_login_api();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    json_response(['error' => 'Use GET.'], 405);
}

$id = (string)($_GET['id'] ?? '');
$scanId = (string)($_GET['scan_id'] ?? '');

if (safe_id($id) && $id !== '') {
    $command = find_command($id);
    if ($command === null) {
        json_response(['error' => 'Command not found.'], 404);
    }
    json_response([
        'command_id' => $command['id'],
        'status' => $command['status'],
        'drug' => $command['drug'],
        'slot' => $command['slot'],
        'qty' => $command['qty'],
        'released' => $command['sensor_count'] ?? 0,
        'detail' => $command['detail'] ?? '',
    ]);
}

if (safe_id($scanId) && $scanId !== '') {
    $jobs = commands_for_scan($scanId);
    if ($jobs === []) {
        json_response(['error' => 'No dispense command for this scan.'], 404);
    }

    // A scan can hold several medicines. Report the whole job.
    $done = 0;
    $cancelled = 0;
    $released = 0;
    $jam = null;
    $current = null;
    $items = [];

    foreach ($jobs as $job) {
        $released += (int)($job['sensor_count'] ?? 0);
        if ($job['status'] === 'dispensed') {
            $done++;
        } elseif ($job['status'] === 'cancelled') {
            $cancelled++;
        } elseif ($job['status'] === 'jam' && $jam === null) {
            $jam = $job;
        } else {
            $current = $current ?? $job;
        }
        $items[] = [
            'drug' => $job['drug'],
            'slot' => $job['slot'],
            'qty' => $job['qty'],
            'status' => $job['status'],
        ];
    }

    if ($jam !== null) {
        $status = 'jam';
    } elseif ($cancelled > 0) {
        $status = 'cancelled';
    } elseif ($done === count($jobs)) {
        $status = 'dispensed';
    } else {
        $status = $current['status'] ?? 'pending';
    }

    $show = $jam ?? $current ?? $jobs[count($jobs) - 1];

    json_response([
        'status' => $status,
        'done' => $done,
        'total' => count($jobs),
        'items' => $items,
        'command_id' => $show['id'],
        'slot' => $show['slot'],
        'qty' => $show['qty'],
        'drug' => $show['drug'],
        'released' => $released,
        'detail' => $jam['detail'] ?? '',
    ]);
}

json_response(['error' => 'Pass id or scan_id.'], 400);
