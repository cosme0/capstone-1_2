<?php
declare(strict_types=1);
require __DIR__ . '/../lib/store.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/pay.php';

require_login_api();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['error' => 'Use POST.'], 405);
}

$member = (string)current_member();
$body = request_json();
$requestedScanId = trim((string)($body['scan_id'] ?? ''));

// Safety rule, same as a scan: the customer must confirm before a motor moves.
if (($body['customer_confirmed'] ?? false) !== true) {
    json_response(['error' => 'The customer must confirm the details first.'], 400);
}

$drug = trim((string)($body['drug'] ?? ''));
$slot = slot_for_drug($drug);
if ($slot === null) {
    json_response(['error' => 'Pick a medicine that the kiosk has.'], 400);
}

// Use the exact name from the config, not what the caller typed.
$name = null;
foreach (cfg()['slots'] as $known => $number) {
    if ((int)$number === $slot) {
        $name = (string)$known;
        break;
    }
}

$qty = (int)($body['qty'] ?? 0);
if ($qty < 1 || $qty > 20) {
    json_response(['error' => 'The count must be between 1 and 20.'], 400);
}

$stock = stock_rows()[$slot] ?? ['units' => 0];
if ($stock['units'] <= 0) {
    json_response(['error' => 'Channel ' . $slot . ' is empty. Ask the admin to refill it.'], 400);
}
if ($stock['units'] < $qty) {
    json_response(['error' => 'Only ' . $stock['units'] . ' unit(s) left in channel ' . $slot . '.'], 400);
}

if (payment_required()) {
    if (!safe_id($requestedScanId)) {
        json_response(['error' => 'A valid scan_id is required. Pay first, then dispense.'], 400);
    }
    if (!payment_paid_for($requestedScanId, [['slot' => $slot, 'qty' => $qty, 'drug' => $name]], order_total([['slot' => $slot, 'qty' => $qty]]))) {
        json_response(['error' => 'Pay first. No payment record matches this order.'], 402);
    }
    $scanId = $requestedScanId;
} else {
    $scanId = safe_id($requestedScanId) ? $requestedScanId : new_id('scan');
}

if (active_command() !== null) {
    json_response(['error' => 'Another dispense is still running. Wait a moment.'], 409);
}

insert_scan([
    'id' => $scanId,
    'status' => 'manual',
    'slot' => $slot,
    'parsed' => [
        'readable' => true,
        'drug' => $name,
        'qty' => $qty,
        'raw_text' => 'Manual dispense by ' . $member,
    ],
]);

$command = [
    'id' => new_id('cmd'),
    'scan_id' => $scanId,
    'drug' => $name,
    'slot' => $slot,
    'qty' => $qty,
    'status' => 'pending',
    'result' => null,
    'created' => date('c'),
];
save_command($command);
update_scan_status($scanId, 'approved');

audit('dispense_manual', [
    'member' => $member,
    'scan_id' => $scanId,
    'command_id' => $command['id'],
    'drug' => $name,
    'qty' => $qty,
    'slot' => $slot,
]);

json_response([
    'scan_id' => $scanId,
    'command_id' => $command['id'],
    'slot' => $slot,
    'status' => 'pending',
]);
