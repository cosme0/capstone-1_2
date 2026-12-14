<?php
declare(strict_types=1);
require __DIR__ . '/../../lib/store.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    json_response(['error' => 'Use GET.'], 405);
}

$token = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_KIOSK_TOKEN'] ?? ''));
if (!hash_equals((string)cfg()['arduino_token'], $token)) {
    json_response(['error' => 'Bad token.'], 403);
}

// Say that the bridge is alive, for the admin dashboard.
machine_touch();

// Find the oldest pending command.
$pending = pending_command();

if ($pending === null) {
    http_response_code(204);
    exit;
}

$pending['status'] = 'sent';
$pending['sent_at'] = date('c');
save_command($pending);
audit('dispense_sent', [
    'command_id' => $pending['id'],
    'slot' => $pending['slot'],
    'qty' => $pending['qty'],
]);

json_response([
    'id' => $pending['id'],
    'slot' => $pending['slot'],
    'qty' => $pending['qty'],
    'drug' => $pending['drug'],
]);
