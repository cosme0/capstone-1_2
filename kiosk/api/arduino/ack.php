<?php
declare(strict_types=1);
require __DIR__ . '/../../lib/store.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['error' => 'Use POST.'], 405);
}

$body = request_json();
$token = (string)($_SERVER['HTTP_X_KIOSK_TOKEN'] ?? ($body['token'] ?? ''));
if (!hash_equals((string)cfg()['arduino_token'], $token)) {
    json_response(['error' => 'Bad token.'], 403);
}

$id = (string)($body['id'] ?? '');
$command = find_command($id);
if ($command === null) {
    json_response(['error' => 'Command not found.'], 404);
}

$result = (string)($body['result'] ?? '');
if (!in_array($result, ['ok', 'jam'], true)) {
    json_response(['error' => 'result must be ok or jam.'], 400);
}

// An ack that arrives twice must not take stock twice.
$alreadyFinal = in_array($command['status'], ['dispensed', 'jam'], true);

$command['status'] = $result === 'ok' ? 'dispensed' : 'jam';
$command['result'] = $result;
$command['sensor_count'] = (int)($body['sensor_count'] ?? 0);
// Short text from the bridge, e.g. "PCA9685 NOT FOUND" or "Channel 3 released 0 of 2".
$command['detail'] = substr((string)($body['detail'] ?? ''), 0, 200);
save_command($command);
update_scan_status((string)$command['scan_id'], $command['status']);

// Units that came out leave the channel stock. Take exactly what the board
// counted, never more than the amount asked for. A report of 0 takes nothing
// off, and the admin dashboard shows the channel for a hand check.
if (!$alreadyFinal && $result === 'ok' && $command['slot'] !== null) {
    $released = max(0, min((int)$command['qty'], (int)$command['sensor_count']));
    if ($released > 0) {
        take_stock((int)$command['slot'], $released);
    } else {
        audit('stock_not_counted', [
            'command_id' => $command['id'],
            'slot' => (int)$command['slot'],
            'qty' => (int)$command['qty'],
            'detail' => $command['detail'],
        ]);
    }
}

audit('dispense_result', [
    'command_id' => $command['id'],
    'status' => $command['status'],
    'released_count' => $command['sensor_count'],
    'detail' => $command['detail'],
]);

json_response(['ok' => true, 'status' => $command['status']]);
