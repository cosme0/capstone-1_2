<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function cfg(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/../config.php';
    }
    return $cfg;
}

/** Folder for uploaded photos. Other data lives in the database. */
function data_dir(string $sub = ''): string
{
    $dir = rtrim(cfg()['data_dir'], '/\\') . ($sub !== '' ? DIRECTORY_SEPARATOR . $sub : '');
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    return $dir;
}

function new_id(string $prefix): string
{
    return $prefix . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
}

function safe_id(string $id): bool
{
    return (bool)preg_match('/^[A-Za-z0-9\-]+$/', $id);
}

function json_response(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function request_json(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode((string)$raw, true);
    return is_array($data) ? $data : [];
}

/** Write one line to the audit table. */
function audit(string $event, array $data = []): void
{
    $member = isset($data['member']) ? (string)$data['member'] : null;
    $scanId = isset($data['scan_id']) ? (string)$data['scan_id'] : null;
    unset($data['member'], $data['scan_id']);

    $stmt = db()->prepare(
        'INSERT INTO audit (ts, event, member, scan_id, payload) VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        db_time(),
        $event,
        $member,
        $scanId,
        $data === [] ? null : json_encode($data, JSON_UNESCAPED_SLASHES),
    ]);
}

// Every word that means one loaded item: its name and its aliases.
function drug_terms(): array
{
    $aliases = cfg()['aliases'] ?? [];
    $terms = [];
    foreach (cfg()['slots'] as $name => $slot) {
        $terms[] = ['name' => $name, 'slot' => (int)$slot, 'word' => $name];
        foreach ($aliases[$name] ?? [] as $alias) {
            $terms[] = ['name' => $name, 'slot' => (int)$slot, 'word' => $alias];
        }
    }
    return $terms;
}

// Returns the dispenser channel (1..5) for a drug, or null when the drug is
// not loaded in this machine.
function slot_for_drug(?string $drug): ?int
{
    if ($drug === null || trim($drug) === '') {
        return null;
    }
    foreach (drug_terms() as $term) {
        if (stripos($term['word'], $drug) !== false || stripos($drug, $term['word']) !== false) {
            return $term['slot'];
        }
    }
    return null;
}

/* ------------------------------- scans -------------------------------- */

function insert_scan(array $scan): void
{
    $p = $scan['parsed'] ?? [];
    $now = db_time();
    $stmt = db()->prepare(
        'INSERT INTO scans (id, status, slot, drug, dose, qty, frequency, prescriber,
                            readable, raw_text, items, image, created, updated)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $scan['id'],
        $scan['status'] ?? 'parsed',
        $scan['slot'] ?? null,
        $p['drug'] ?? null,
        $p['dose'] ?? null,
        (int)($p['qty'] ?? 1),
        $p['frequency'] ?? null,
        $p['prescriber'] ?? null,
        !empty($p['readable']) ? 1 : 0,
        $p['raw_text'] ?? null,
        ($p['items'] ?? []) === [] ? null : json_encode($p['items'], JSON_UNESCAPED_SLASHES),
        $scan['image'] ?? null,
        db_time($scan['created'] ?? null),
        $now,
    ]);
}

function get_scan(string $id): ?array
{
    if (!safe_id($id)) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM scans WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if ($row === false) {
        return null;
    }
    return [
        'id' => $row['id'],
        'status' => $row['status'],
        'image' => $row['image'],
        'slot' => $row['slot'] === null ? null : (int)$row['slot'],
        'parsed' => [
            'drug' => $row['drug'],
            'dose' => $row['dose'],
            'qty' => (int)$row['qty'],
            'frequency' => $row['frequency'],
            'prescriber' => $row['prescriber'],
            'readable' => (bool)$row['readable'],
            'raw_text' => $row['raw_text'],
            'items' => $row['items'] === null ? [] : (json_decode((string)$row['items'], true) ?: []),
        ],
        'created' => $row['created'],
        'updated' => $row['updated'],
    ];
}

function update_scan_status(string $scanId, string $status): void
{
    if (!safe_id($scanId)) {
        return;
    }
    $stmt = db()->prepare('UPDATE scans SET status = ?, updated = ? WHERE id = ?');
    $stmt->execute([$status, db_time(), $scanId]);
}

/* ------------------------------ commands ------------------------------ */

function command_from_row(array $row): array
{
    return [
        'id' => $row['id'],
        'scan_id' => $row['scan_id'],
        'drug' => $row['drug'],
        'slot' => $row['slot'] === null ? null : (int)$row['slot'],
        'qty' => (int)$row['qty'],
        'status' => $row['status'],
        'result' => $row['result'],
        'detail' => $row['detail'],
        'sensor_count' => $row['sensor_count'] === null ? null : (int)$row['sensor_count'],
        'created' => $row['created'],
        'sent_at' => $row['sent_at'],
        'updated' => $row['updated'],
    ];
}

function find_command(string $id): ?array
{
    if (!safe_id($id)) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM commands WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row === false ? null : command_from_row($row);
}

function save_command(array $command): void
{
    $stmt = db()->prepare(
        'INSERT INTO commands (id, scan_id, drug, slot, qty, status, result, detail,
                               sensor_count, created, sent_at, updated)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE status = VALUES(status), result = VALUES(result),
           detail = VALUES(detail), sensor_count = VALUES(sensor_count),
           sent_at = VALUES(sent_at), updated = VALUES(updated)'
    );
    $stmt->execute([
        $command['id'],
        $command['scan_id'],
        $command['drug'] ?? null,
        $command['slot'] ?? null,
        (int)($command['qty'] ?? 1),
        $command['status'] ?? 'pending',
        $command['result'] ?? null,
        $command['detail'] ?? null,
        $command['sensor_count'] ?? null,
        db_time($command['created'] ?? null),
        isset($command['sent_at']) ? db_time($command['sent_at']) : null,
        db_time(),
    ]);
}

/** Oldest command that still waits for the Arduino. */
function pending_command(): ?array
{
    $stmt = db()->query(
        "SELECT * FROM commands WHERE status = 'pending' ORDER BY created, id LIMIT 1"
    );
    $row = $stmt->fetch();
    return $row === false ? null : command_from_row($row);
}

/** Every command of one scan, oldest first. */
function commands_for_scan(string $scanId): array
{
    if (!safe_id($scanId)) {
        return [];
    }
    $stmt = db()->prepare('SELECT * FROM commands WHERE scan_id = ? ORDER BY created, id');
    $stmt->execute([$scanId]);
    return array_map('command_from_row', $stmt->fetchAll());
}

/** The newest command of one scan. */
function latest_command_for_scan(string $scanId): ?array
{
    if (!safe_id($scanId)) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT * FROM commands WHERE scan_id = ? ORDER BY created DESC, id DESC LIMIT 1'
    );
    $stmt->execute([$scanId]);
    $row = $stmt->fetch();
    return $row === false ? null : command_from_row($row);
}

/** Any command that is pending or sent. Only one may run at a time. */
function active_command(): ?array
{
    $stmt = db()->query(
        "SELECT * FROM commands WHERE status IN ('pending', 'sent') ORDER BY created, id LIMIT 1"
    );
    $row = $stmt->fetch();
    return $row === false ? null : command_from_row($row);
}

/** All commands that are pending or sent. */
function active_commands(): array
{
    $rows = db()->query(
        "SELECT * FROM commands WHERE status IN ('pending', 'sent') ORDER BY created, id"
    )->fetchAll();
    return array_map('command_from_row', $rows);
}

/* --------------------------- machine state ---------------------------- */

/** The medicine name of one channel, from the config. */
function drug_for_slot(int $slot): string
{
    foreach (cfg()['slots'] as $name => $number) {
        if ((int)$number === $slot) {
            return (string)$name;
        }
    }
    return 'Channel ' . $slot;
}

/** Units left in each channel: slot => ['units' => int, 'updated' => ?string]. */
function stock_rows(): array
{
    $rows = db()->query('SELECT slot, units, updated FROM stock ORDER BY slot')->fetchAll();
    $list = [];
    foreach ($rows as $row) {
        $list[(int)$row['slot']] = [
            'units' => (int)$row['units'],
            'updated' => $row['updated'],
        ];
    }
    return $list;
}

/**
 * True when this request has a caught database error: the payment table is
 * still missing while the schema upgrade has not run. In that case the
 * admin fills the prices by hand and the kiosk keeps working.
 */
function payment_table_missing(Throwable $e): bool
{
    return stripos($e->getMessage(), 'payments') !== false
        && (stripos($e->getMessage(), "doesn't exist") !== false
            || stripos($e->getMessage(), '1146') !== false);
}

function set_stock(int $slot, int $units): void
{
    $stmt = db()->prepare(
        'INSERT INTO stock (slot, units, updated) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE units = VALUES(units), updated = VALUES(updated)'
    );
    $stmt->execute([$slot, max(0, $units), db_time()]);
}

/** Take units out of a channel. Never goes below zero. */
function take_stock(int $slot, int $units): void
{
    if ($units <= 0) {
        return;
    }
    $stmt = db()->prepare(
        'UPDATE stock SET units = GREATEST(0, units - ?), updated = ? WHERE slot = ?'
    );
    $stmt->execute([$units, db_time(), $slot]);
}

/* -------------------------------- settings -------------------------------- */

/** One setting from the settings table, or null. */
function setting_get(string $name): ?string
{
    $stmt = db()->prepare('SELECT value FROM settings WHERE name = ?');
    $stmt->execute([$name]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string)$value;
}

/** Save a setting. An empty value removes it. */
function setting_set(string $name, string $value): void
{
    if ($value === '') {
        $stmt = db()->prepare('DELETE FROM settings WHERE name = ?');
        $stmt->execute([$name]);
        return;
    }
    $stmt = db()->prepare(
        'INSERT INTO settings (name, value, updated) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE value = VALUES(value), updated = VALUES(updated)'
    );
    $stmt->execute([$name, $value, db_time()]);
}

/* -------------------------------- payment -------------------------------- */

/** Price of one unit in one channel, in pesos. */
function price_for_slot(int $slot): float
{
    $saved = setting_get('price_slot_' . $slot);
    if ($saved !== null && is_numeric($saved)) {
        return max(0.0, (float)$saved);
    }
    return max(0.0, (float)(cfg()['prices_pesos'][$slot] ?? 0));
}

/** All channel prices: slot => pesos per unit. */
function price_rows(): array
{
    $list = [];
    foreach (cfg()['slots'] as $number) {
        $slot = (int)$number;
        $list[$slot] = price_for_slot($slot);
    }
    return $list;
}

/** Save the price of one unit in one channel. */
function set_price(int $slot, float $pesos): void
{
    setting_set('price_slot_' . $slot, number_format(max(0.0, $pesos), 2, '.', ''));
}

/** True when the admin has turned the payment step on. */
function payment_required(): bool
{
    return setting_get('payment_required') === '1';
}

/** The amount for a list of items, in pesos. */
function order_total(array $items): float
{
    $total = 0.0;
    foreach ($items as $item) {
        $total += price_for_slot((int)$item['slot']) * max(0, (int)$item['qty']);
    }
    return round($total, 2);
}

/** Save one paid payment to the database. */
function save_payment(array $payment): int
{
    $stmt = db()->prepare(
        'INSERT INTO payments (ts, member, scan_id, drug, slot, qty, amount_pesos, method, status, reference)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        db_time(),
        (string)($payment['member'] ?? ''),
        $payment['scan_id'] ?? null,
        $payment['drug'] ?? null,
        $payment['slot'] ?? null,
        (int)($payment['qty'] ?? 1),
        number_format((float)($payment['amount_pesos'] ?? 0), 2, '.', ''),
        (string)($payment['method'] ?? 'cash'),
        (string)($payment['status'] ?? 'paid'),
        $payment['reference'] ?? null,
    ]);
    return (int)db()->lastInsertId();
}

/** True when a paid record matches this scan, these items and this amount. */
function payment_paid_for(string $scanId, array $items, float $amount): bool
{
    if (!payment_required()) {
        return true;
    }
    if (!safe_id($scanId)) {
        return false;
    }
    $stmt = db()->prepare(
        "SELECT amount_pesos, drug, slot, qty, reference FROM payments
         WHERE scan_id = ? AND status = 'paid' ORDER BY id DESC"
    );
    $stmt->execute([$scanId]);
    $all = $stmt->fetchAll();
    if ($all === []) {
        return false;
    }
    // Keep only the newest batch for this scan. Older batches stay in the
    // table as history, but they do not count toward this order.
    $latestRef = $all[0]['reference'] ?? null;
    if ($latestRef !== null && $latestRef !== '') {
        $rows = [];
        foreach ($all as $row) {
            if ((string)($row['reference'] ?? '') === (string)$latestRef) {
                $rows[] = $row;
            }
        }
    } else {
        $rows = $all;
    }
    // A multi-item order may be saved as one row per item (scan_id set) or
    // as one total row. Accept either shape, with the same total amount.
    $bySlot = [];
    $paid = 0.0;
    foreach ($rows as $row) {
        $paid += (float)$row['amount_pesos'];
        if ($row['slot'] !== null) {
            $slot = (int)$row['slot'];
            $bySlot[$slot] = ($bySlot[$slot] ?? 0) + (int)$row['qty'];
        }
    }
    // Every paid row for this scan must add up to the order total. A second
    // payment for the same scan makes the sum too big, so it is refused.
    if (abs($paid - $amount) > 0.005) {
        return false;
    }
    if ($bySlot === []) {
        return true;
    }
    foreach ($items as $item) {
        $slot = (int)$item['slot'];
        if (($bySlot[$slot] ?? 0) !== (int)$item['qty']) {
            return false;
        }
    }
    if (count($bySlot) !== count($items)) {
        return false;
    }
    return true;
}

/** Most recent payments, newest first. */
function recent_payments(int $limit = 10): array
{
    $limit = max(1, min(100, $limit));
    return db()->query('SELECT * FROM payments ORDER BY id DESC LIMIT ' . $limit)->fetchAll();
}

/* ------------------------------ AI consults ------------------------------- */

function save_consult(string $member, string $symptoms, array $answer, string $model): void
{
    $stmt = db()->prepare(
        'INSERT INTO consults (ts, member, symptoms, urgent, medicine, advice, note, model)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        db_time(),
        $member,
        $symptoms,
        $answer['urgent'] ? 1 : 0,
        $answer['medicine'],
        $answer['advice'],
        $answer['note'],
        $model,
    ]);
}

/** Most recent consults, newest first. */
function recent_consults(int $limit = 10): array
{
    $limit = max(1, min(100, $limit));
    return db()->query('SELECT * FROM consults ORDER BY id DESC LIMIT ' . $limit)->fetchAll();
}

/** Consults of one member, newest first. */
function consults_for(string $member, int $limit = 5): array
{
    $limit = max(1, min(100, $limit));
    $stmt = db()->prepare('SELECT * FROM consults WHERE member = ? ORDER BY id DESC LIMIT ' . $limit);
    $stmt->execute([$member]);
    return $stmt->fetchAll();
}

/** Note that the Arduino bridge is still asking for work. */
function machine_touch(): void
{
    db()->exec(
        'UPDATE machine SET last_poll = UTC_TIMESTAMP()
         WHERE id = 1 AND (last_poll IS NULL OR last_poll < UTC_TIMESTAMP() - INTERVAL 5 SECOND)'
    );
}

/** When the bridge last asked for work, or null. */
function machine_last_poll(): ?string
{
    $value = db()->query('SELECT last_poll FROM machine WHERE id = 1')->fetchColumn();
    return $value === false || $value === null ? null : (string)$value;
}
