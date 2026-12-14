<?php
declare(strict_types=1);

require_once __DIR__ . '/store.php';

/** Pay methods a member can pick on the kiosk page. Cash only records;
 * GCash goes through PayMongo (see lib/gateway.php). Card is off: its
 * fee is too big for small medicine prices. */
function payment_methods(): array
{
    return [
        'cash' => 'Cash',
        'gcash' => 'GCash',
    ];
}

function payment_method_label(string $method): string
{
    $labels = payment_methods() + ['card' => 'Card'];
    return $labels[$method] ?? 'Cash';
}

/**
 * Work out the list of items for a scan, from the page or from the scan.
 * Returns a list of ['slot' => int, 'qty' => int, 'drug' => string],
 * one row per channel, or an error string.
 */
function items_for_order(?array $postedItems, ?array $scan): mixed
{
    $items = [];

    if ($postedItems !== null && $postedItems !== []) {
        foreach ($postedItems as $row) {
            if (!is_array($row)) {
                continue;
            }
            $slot = slot_for_drug(trim((string)($row['drug'] ?? '')));
            $qty = (int)($row['qty'] ?? 0);
            if ($slot === null) {
                return 'A medicine on the list is not loaded in a channel.';
            }
            if ($qty < 1 || $qty > 20) {
                return 'Each count must be between 1 and 20.';
            }
            $items[$slot] = ['slot' => $slot, 'qty' => $qty, 'drug' => drug_for_slot($slot)];
        }

        return array_values($items);
    }

    if ($scan !== null) {
        foreach (($scan['parsed']['items'] ?? []) as $row) {
            $slot = (int)($row['slot'] ?? 0);
            $qty = (int)($row['qty'] ?? 0);
            if ($slot >= 1 && $qty >= 1 && $qty <= 20) {
                $items[$slot] = ['slot' => $slot, 'qty' => $qty, 'drug' => drug_for_slot($slot)];
            }
        }
        if ($items !== []) {
            return array_values($items);
        }
        $drug = $scan['parsed']['drug'] ?? null;
        $slot = slot_for_drug($drug);
        $qty = (int)($scan['parsed']['qty'] ?? 0);
        if ($slot === null) {
            return 'This drug is not loaded in any channel.';
        }
        if ($qty < 1 || $qty > 20) {
            return 'The quantity must be between 1 and 20.';
        }
        $items[$slot] = ['slot' => $slot, 'qty' => $qty, 'drug' => $drug];

        return array_values($items);
    }

    return [];
}

/**
 * Save a payment for an order and return its id, or an error string.
 * Each item gets its own row, all with the same scan id. That way the
 * audit trail shows what was paid for, line by line.
 */
function record_order_payment(string $member, string $scanId, array $items, string $method, string $reference = ''): mixed
{
    if (!isset(payment_methods()[$method])) {
        return 'Pick cash or GCash.';
    }

    try {
        db()->beginTransaction();
        $firstId = 0;
        // One batch note for all rows of this payment. If a member pays
        // again for the same scan with a new count, the check below uses
        // only the newest batch.
        $batch = $reference !== '' ? $reference : 'pay-' . date('YmdHis') . '-' . bin2hex(random_bytes(3));
        foreach ($items as $item) {
            $amount = round(price_for_slot((int)$item['slot']) * (int)$item['qty'], 2);
            $id = save_payment([
                'member' => $member,
                'scan_id' => $scanId,
                'drug' => $item['drug'],
                'slot' => (int)$item['slot'],
                'qty' => (int)$item['qty'],
                'amount_pesos' => $amount,
                'method' => $method,
                'status' => 'paid',
                'reference' => $batch,
            ]);
            if ($firstId === 0) {
                $firstId = $id;
            }
        }
        db()->commit();
    } catch (RuntimeException $e) {
        db()->rollBack();
        return 'Payment could not be saved. ' . $e->getMessage();
    } catch (PDOException $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        return 'Payment could not be saved. ' . $e->getMessage();
    }

    return $firstId;
}
