<?php
declare(strict_types=1);
require __DIR__ . '/../lib/store.php';
require __DIR__ . '/../lib/auth.php';

require_login_api();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['error' => 'Use POST.'], 405);
}

// Stop the kiosk: cancel every command that is still running.
$cancelled = [];
foreach (active_commands() as $command) {
    $command['status'] = 'cancelled';
    $command['result'] = 'kiosk_stop';
    save_command($command);
    update_scan_status((string)$command['scan_id'], 'cancelled');
    $cancelled[] = $command['id'];
}

audit('kiosk_stop', ['cancelled' => $cancelled]);
json_response(['ok' => true, 'cancelled' => $cancelled]);
