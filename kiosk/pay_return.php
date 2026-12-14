<?php
declare(strict_types=1);
require __DIR__ . '/lib/store.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/pay.php';
require __DIR__ . '/lib/gateway.php';

require_login_page();

$scanId = trim((string)($_GET['scan_id'] ?? ''));
$sessionId = trim((string)($_GET['checkout_session_id'] ?? ''));
$cancelled = (string)($_GET['cancelled'] ?? '') === '1';

$problem = '';
$notice = '';
$amountText = '';

// No checkout id: the customer cancelled, or came back some other way.
if ($sessionId === '' || $cancelled) {
    if ($cancelled) {
        $problem = 'GCash payment was cancelled. Nothing was charged. Pay again when you are ready.';
    } else {
        $problem = 'No GCash checkout came back. Pay again.';
    }
} else {
    try {
        $state = checkout_session_state($sessionId);
    } catch (RuntimeException $e) {
        $state = ['status' => 'error', 'paid' => false];
        $problem = $e->getMessage();
    }

    if (!empty($state['paid'])) {
        // PayMongo says the payment succeeded. Save the paid record once,
        // with the PayMongo reference, then the dispense can proceed.
        $member = (string)current_member();
        $manual = false;
        $scan = safe_id($scanId) ? get_scan($scanId) : null;

        if ($scan !== null) {
            $items = items_for_order(null, $scan);
            if (is_string($items)) {
                $items = [];
            }
        } else {
            // Manual order: the scan row is not saved until dispense. The
            // items come from the saved pending payment, if there is one.
            $items = [];
            $manual = safe_id($scanId);
        }

        if ($items === []) {
            // Fall back to the order that this checkout was made for.
            $stmt = db()->prepare(
                "SELECT drug, slot, qty FROM payments WHERE scan_id = ? AND status = 'pending_gcash' ORDER BY id"
            );
            $stmt->execute([$scanId]);
            foreach ($stmt->fetchAll() as $row) {
                $items[] = [
                    'slot' => (int)$row['slot'],
                    'qty' => (int)$row['qty'],
                    'drug' => (string)$row['drug'],
                ];
            }
        }

        if ($items === []) {
            // A reload after the first save: pending rows are gone, the
            // paid row is there. Items come from the paid record.
            $stmt = db()->prepare(
                "SELECT drug, slot, qty FROM payments WHERE scan_id = ? AND status = 'paid' ORDER BY id"
            );
            $stmt->execute([$scanId]);
            foreach ($stmt->fetchAll() as $row) {
                $items[] = [
                    'slot' => (int)$row['slot'],
                    'qty' => (int)$row['qty'],
                    'drug' => (string)$row['drug'],
                ];
            }
        }

        $expectedRef = 'kiosk-' . $scanId;
        $stateRef = (string)($state['reference'] ?? '');
        if ($scanId !== '' && ($stateRef === '' || $stateRef === $expectedRef)) {
            if ($items !== []) {
                $amount = order_total($items);
                $reference = $stateRef !== '' ? $stateRef : 'paymongo-' . $sessionId;
                // A reload of this page must not save the same payment twice.
                $already = db()->prepare(
                    "SELECT COUNT(*) FROM payments WHERE scan_id = ? AND status = 'paid' AND reference = ?"
                );
                $already->execute([$scanId, $reference]);
                if ((int)$already->fetchColumn() > 0) {
                    $amountText = number_format($amount, 2, '.', '');
                    $notice = 'GCash paid: ' . $amountText . ' pesos. Go back to the kiosk and press Dispense.';
                } else {
                $saved = record_order_payment($member, $scanId, $items, 'gcash', $reference);
                if (is_string($saved)) {
                    $problem = $saved;
                } else {
                    // Turn the pending rows of this checkout into history.
                    $del = db()->prepare(
                        "DELETE FROM payments WHERE scan_id = ? AND status = 'pending_gcash'"
                    );
                    $del->execute([$scanId]);
                    $amountText = number_format($amount, 2, '.', '');
                    $notice = 'GCash paid: ' . $amountText . ' pesos. Go back to the kiosk and press Dispense.';
                    audit('gcash_payment_paid', [
                        'member' => $member,
                        'scan_id' => $scanId,
                        'checkout_session_id' => $sessionId,
                        'payment_id' => $saved,
                        'amount_pesos' => $amount,
                        'manual' => $manual,
                                            ]);
                }
                }
            } else {
                $problem = 'GCash paid, but we could not match it to this order. Please show this page to staff. Checkout: ' . $sessionId;
            }
        } else {
            $problem = 'This GCash payment belongs to a different order. Nothing was saved. Please show this page to staff.';
        }
    } elseif ($problem === '') {
        $statusText = (string)($state['status'] ?? 'unknown');
        if ($statusText === 'active' || $statusText === 'awaiting_payment_method' || $statusText === 'awaiting_next_action' || $statusText === 'processing') {
            $problem = 'GCash payment is still being checked. Wait a moment, then open this page again. Nothing is dispensed until payment is confirmed.';
        } elseif ($statusText === 'expired') {
            $problem = 'This GCash checkout has expired. Nothing was charged. Pay again.';
        } else {
            $problem = 'GCash payment was not completed (PayMongo status: ' . $statusText . '). Nothing was charged. Pay again.';
        }
    }
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MedScan Kiosk — GCash payment</title>
<style>
  :root { --ink:#0f2b2f; --teal:#0f766e; --line:#d7e3e2; --warn:#b42318; --ok:#067647; }
  * { box-sizing:border-box; }
  body { margin:0; font-family:system-ui,"Segoe UI",sans-serif; background:#eef5f4; color:var(--ink); }
  main { max-width:640px; margin:3rem auto; padding:0 1rem; }
  .card { background:#fff; border:1px solid var(--line); border-radius:14px; padding:1.5rem; }
  .note { border-radius:10px; padding:.8rem 1rem; font-size:1rem; margin-bottom:1rem; }
  .note.ok { background:#ecfdf3; color:var(--ok); }
  .note.err { background:#fef3f2; color:var(--warn); }
  a.btn { display:inline-block; background:var(--teal); color:#fff; text-decoration:none;
          border-radius:10px; padding:.7rem 1.2rem; font-weight:600; }
  .muted { color:#5d7a78; font-size:.9rem; }
</style>
</head>
<body>
<main>
  <div class="card">
    <h1 style="margin-top:0;font-size:1.3rem">GCash payment</h1>
    <?php if ($notice !== ''): ?>
      <div class="note ok"><?= htmlspecialchars($notice) ?></div>
    <?php endif; ?>
    <?php if ($problem !== ''): ?>
      <div class="note err"><?= htmlspecialchars($problem) ?></div>
    <?php endif; ?>
    <?php if ($scanId !== ''): ?>
      <p class="muted">Order: <?= htmlspecialchars($scanId) ?></p>
    <?php endif; ?>
    <p><a class="btn" href="index.php">Back to the kiosk</a></p>
    <p class="muted">The machine will not move until a paid GCash record matches this order.</p>
  </div>
</main>
</body>
</html>
