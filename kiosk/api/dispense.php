<?php
declare(strict_types=1);
require __DIR__ . '/../lib/store.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/pay.php';

require_login_api();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['error' => 'Use POST.'], 405);
}

$body = request_json();
$scanId = (string)($body['scan_id'] ?? '');
if (!safe_id($scanId)) {
    json_response(['error' => 'A valid scan_id is required.'], 400);
}

$scan = get_scan($scanId);
if ($scan === null) {
    json_response(['error' => 'Scan not found. Scan the prescription again.'], 404);
}

// Safety rule: the customer must confirm the details before any motor moves.
if (($body['customer_confirmed'] ?? false) !== true) {
    json_response(['error' => 'The customer must confirm the details first.'], 400);
}

if (($scan['parsed']['readable'] ?? true) === false) {
    json_response(['error' => 'The scan is not clear. Take a new photo.'], 400);
}

// The items to give: what the kiosk page sent, else what the scan found.
$items = [];
foreach (($body['items'] ?? []) as $row) {
    if (!is_array($row)) {
        continue;
    }
    $slot = slot_for_drug(trim((string)($row['drug'] ?? '')));
    $qty = (int)($row['qty'] ?? 0);
    if ($slot === null) {
        json_response(['error' => 'A medicine on the list is not loaded in a channel.'], 400);
    }
    if ($qty < 1 || $qty > 20) {
        json_response(['error' => 'Each count must be between 1 and 20.'], 400);
    }
    $items[$slot] = ['slot' => $slot, 'qty' => $qty, 'drug' => drug_for_slot($slot)];
}

if ($items === []) {
    foreach (($scan['parsed']['items'] ?? []) as $row) {
        $slot = (int)($row['slot'] ?? 0);
        $qty = (int)($row['qty'] ?? 0);
        if ($slot >= 1 && $qty >= 1 && $qty <= 20) {
            $items[$slot] = ['slot' => $slot, 'qty' => $qty, 'drug' => drug_for_slot($slot)];
        }
    }
}

if ($items === []) {
    $drug = $scan['parsed']['drug'] ?? null;
    $slot = slot_for_drug($drug);
    $qty = (int)($scan['parsed']['qty'] ?? 0);
    if ($slot === null) {
        json_response(['error' => 'This drug is not loaded in any channel.'], 400);
    }
    if ($qty < 1 || $qty > 20) {
        json_response(['error' => 'The quantity must be between 1 and 20.'], 400);
    }
    $items[$slot] = ['slot' => $slot, 'qty' => $qty, 'drug' => $drug];
}

$itemList = array_values($items);
if (payment_required() && !payment_paid_for($scanId, $itemList, order_total($itemList))) {
    json_response(['error' => 'Pay first. No payment record matches this order.'], 402);
}

// Only one dispense job may run at a time. Its items queue behind each other.
if (active_command() !== null) {
    json_response(['error' => 'Another dispense is still running. Wait a moment.'], 409);
}

$commands = [];
foreach ($items as $item) {
    $command = [
        'id' => new_id('cmd'),
        'scan_id' => $scanId,
        'drug' => $item['drug'],
        'slot' => $item['slot'],
        'qty' => $item['qty'],
        'status' => 'pending',
        'result' => null,
        'created' => date('c'),
    ];
    save_command($command);
    audit('dispense_approved', [
        'scan_id' => $scanId,
        'command_id' => $command['id'],
        'drug' => $item['drug'],
        'qty' => $item['qty'],
        'slot' => $item['slot'],
    ]);
    $commands[] = ['command_id' => $command['id'], 'slot' => $item['slot'], 'qty' => $item['qty'], 'drug' => $item['drug']];
}

update_scan_status($scanId, 'approved');

json_response([
    'commands' => $commands,
    'count' => count($commands),
    'command_id' => $commands[0]['command_id'],
    'slot' => $commands[0]['slot'],
    'status' => 'pending',
]);
