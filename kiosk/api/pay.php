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

$scanId = trim((string)($body['scan_id'] ?? ''));
$method = strtolower(trim((string)($body['method'] ?? 'cash')));
$reference = mb_substr(trim((string)($body['reference'] ?? '')), 0, 128);

// GCash is real money through PayMongo. This endpoint only records cash;
// a GCash payment must come back from PayMongo first (pay_return.php).
if ($method === 'gcash') {
    json_response(['error' => 'GCash payments go through the PayMongo checkout. Press "Pay with GCash", then approve it in the GCash app.'], 400);
}
if (!isset(payment_methods()[$method])) {
    json_response(['error' => 'Pick cash or GCash.'], 400);
}

$manual = $scanId === '';
if ($manual) {
    // No scan yet. Make one order number now. The manual dispense uses the
    // same number, so the paid record matches the order.
    $scanId = new_id('scan');
    $drug = trim((string)($body['drug'] ?? ''));
    $slot = slot_for_drug($drug);
    if ($slot === null) {
        json_response(['error' => 'Pick a medicine that the kiosk has.'], 400);
    }
    $qty = (int)($body['qty'] ?? 0);
    if ($qty < 1 || $qty > 20) {
        json_response(['error' => 'The count must be between 1 and 20.'], 400);
    }
    $name = drug_for_slot($slot);
    $items = [['slot' => $slot, 'qty' => $qty, 'drug' => $name]];
} else {
    if (!safe_id($scanId)) {
        json_response(['error' => 'A valid scan_id is required.'], 400);
    }
    $scan = get_scan($scanId);
    if ($scan === null) {
        json_response(['error' => 'Scan not found. Scan the prescription again.'], 404);
    }
    if (($scan['parsed']['readable'] ?? true) === false) {
        json_response(['error' => 'The scan is not clear. Take a new photo.'], 400);
    }
    $posted = $body['items'] ?? null;
    $items = items_for_order(is_array($posted) ? $posted : null, $scan);
    if (is_string($items)) {
        json_response(['error' => $items], 400);
    }
    if ($items === []) {
        json_response(['error' => 'No medicine to pay for.'], 400);
    }
}

$amount = order_total($items);

try {
    $paymentId = record_order_payment($member, $scanId, $items, $method, $reference);
} catch (PDOException $e) {
    if (payment_table_missing($e)) {
        json_response(['error' => 'The payment table is missing. Run db/schema.sql in MySQL, then pay again.'], 503);
    }
    throw $e;
}
if (is_string($paymentId)) {
    json_response(['error' => $paymentId], 400);
}

$payload = [
    'member' => $member,
    'scan_id' => $scanId,
    'payment_id' => $paymentId,
    'method' => $method,
    'amount_pesos' => $amount,
    'reference' => $reference !== '' ? $reference : null,
];
if ($manual) {
    $payload['manual'] = true;
    $payload['drug'] = $items[0]['drug'];
    $payload['qty'] = $items[0]['qty'];
    $payload['slot'] = $items[0]['slot'];
} else {
    $payload['count'] = count($items);
}
audit('payment_paid', $payload);

$response = [
    'payment_id' => $paymentId,
    'scan_id' => $scanId,
    'amount_pesos' => $amount,
    'method' => $method,
    'method_label' => payment_method_label($method),
    'status' => 'paid',
    'items' => $items,
];
if ($manual) {
    $response['manual'] = true;
    $response['drug'] = $items[0]['drug'];
    $response['qty'] = $items[0]['qty'];
    $response['slot'] = $items[0]['slot'];
}
json_response($response);
