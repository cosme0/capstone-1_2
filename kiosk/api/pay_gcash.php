<?php
declare(strict_types=1);
require __DIR__ . '/../lib/store.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/pay.php';
require __DIR__ . '/../lib/gateway.php';

require_login_api();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['error' => 'Use POST.'], 405);
}

$member = (string)current_member();
$body = request_json();

$scanId = trim((string)($body['scan_id'] ?? ''));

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
    $session = create_checkout_session($member, $scanId, $items, kiosk_base_url());
} catch (RuntimeException $e) {
    json_response(['error' => $e->getMessage()], 400);
}

// Save the order as pending now. The return page matching a paid GCash
// checkout uses these rows to know exactly what was bought, and turns
// them into the paid record. Pending rows never pass the paid check.
$pendingRef = 'kiosk-' . $scanId;
try {
    db()->beginTransaction();
    $del = db()->prepare("DELETE FROM payments WHERE scan_id = ? AND status = 'pending_gcash'");
    $del->execute([$scanId]);
    foreach ($items as $item) {
        save_payment([
            'member' => $member,
            'scan_id' => $scanId,
            'drug' => $item['drug'],
            'slot' => (int)$item['slot'],
            'qty' => (int)$item['qty'],
            'amount_pesos' => round(price_for_slot((int)$item['slot']) * (int)$item['qty'], 2),
            'method' => 'gcash',
            'status' => 'pending_gcash',
            'reference' => $pendingRef,
        ]);
    }
    db()->commit();
} catch (PDOException $e) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    if (payment_table_missing($e)) {
        json_response(['error' => 'The payment table is missing. Run db/schema.sql in MySQL, then pay again.'], 503);
    }
    throw $e;
}

$attrs = $session['attributes'] ?? [];

audit('gcash_checkout_started', [
    'member' => $member,
    'scan_id' => $scanId,
    'checkout_session_id' => $session['id'] ?? null,
    'amount_pesos' => $amount,
    'mode' => paymongo_mode(),
]);

$response = [
    'checkout_session_id' => $session['id'] ?? null,
    'checkout_url' => $attrs['checkout_url'] ?? null,
    'scan_id' => $scanId,
    'amount_pesos' => $amount,
    'method' => 'gcash',
    'method_label' => 'GCash',
    'mode' => paymongo_mode(),
    'status' => 'awaiting_payment',
];
if ($manual) {
    $response['manual'] = true;
    $response['drug'] = $items[0]['drug'];
    $response['qty'] = $items[0]['qty'];
    $response['slot'] = $items[0]['slot'];
}
json_response($response);
