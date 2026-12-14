<?php
declare(strict_types=1);

require __DIR__ . '/lib/ai.php';
require __DIR__ . '/lib/gateway.php';
require __DIR__ . '/lib/ocr.php';
require __DIR__ . '/lib/pay.php';

require_admin_page();

$me = (string)current_member();
$notice = '';
$problem = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $user = trim((string)($_POST['username'] ?? ''));

    if ($action === 'add') {
        $password = (string)($_POST['password'] ?? '');
        $role = (string)($_POST['role'] ?? 'user');
        if (strlen($password) < 6) {
            $problem = 'Use a password of 6 characters or more.';
        } elseif (add_member($user, $password, $role)) {
            audit('member_added', ['member' => $me, 'new_member' => $user, 'role' => $role]);
            $notice = 'Added the account ' . $user . '.';
        } else {
            $problem = 'That name is taken, or it has bad characters. Use 3 to 32 letters, numbers, dots or dashes.';
        }
    } elseif ($action === 'reader') {
        $choice = (string)($_POST['reader'] ?? '');
        $choice = array_key_exists($choice, reader_choices()) ? $choice : 'local';

        setting_set('ocr_reader', $choice === 'local' ? '' : $choice);
        $key = trim((string)($_POST['rkey'] ?? ''));
        if (isset($_POST['clear_reader_key'])) {
            setting_set('ocr_key', '');
        } elseif ($key !== '') {
            setting_set('ocr_key', $key);
        }

        audit('reader_saved', ['member' => $me, 'reader' => $choice, 'key_set' => reader_key() !== '']);

        if (reader_ready()) {
            $notice = 'Reader: ' . reader_label($choice) . '.';
        } else {
            $problem = 'This reader needs a key. Paste one and save again.';
        }
    } elseif ($action === 'reader_test') {
        $files = glob(data_dir('uploads') . DIRECTORY_SEPARATOR . '*') ?: [];
        usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));
        $file = $files[0] ?? null;

        if ($file === null) {
            $problem = 'No photo to test with. Scan a prescription first.';
        } elseif (!reader_ready()) {
            $problem = 'This reader needs a key. Paste one and save first.';
        } else {
            try {
                $read = ocr_image($file);
                $text = (string)preg_replace('/\s+/', ' ', (string)$read['parsed']['raw_text']);
                $notice = 'The reader read the last photo: ' . mb_substr($text, 0, 160);
                audit('reader_test_ok', ['member' => $me, 'reader' => reader_choice()]);
            } catch (RuntimeException $e) {
                $problem = 'The reader test failed. ' . $e->getMessage();
            }
        }
    } elseif ($action === 'ai') {
        $provider = (string)($_POST['provider'] ?? 'ark');
        if (!isset(cfg()['ai_providers'][$provider])) {
            $provider = 'ark';
        }
        setting_set('ai_provider', $provider);

        $key = trim((string)($_POST['key'] ?? ''));
        $model = trim((string)($_POST['model'] ?? ''));
        if (isset($_POST['clear_key'])) {
            setting_set('ai_api_key', '');
            $notice = 'Removed the AI key. The consult page is off.';
        } elseif ($key !== '') {
            setting_set('ai_api_key', $key);
            $notice = 'Saved the AI key and model.';
        } else {
            $notice = 'Saved the provider and model. The key did not change.';
        }
        setting_set('ai_model', mb_substr($model, 0, 64));
        audit('ai_settings_saved', ['member' => $me, 'provider' => $provider, 'key_set' => ai_ready()]);
    } elseif ($action === 'ai_test') {
        try {
            $answer = ai_advice('Sore throat and mild fever for one day.');
            $notice = 'The AI test worked. It said: ' . $answer['advice']
                . ' Medicine: ' . ($answer['medicine'] ?? 'none') . '.';
        } catch (RuntimeException $e) {
            $problem = 'The AI test failed. ' . $e->getMessage();
        }
    } elseif ($action === 'stock') {
        $slot = (int)($_POST['slot'] ?? 0);
        $units = (int)($_POST['units'] ?? -1);
        if ($slot < 1 || $slot > 5 || $units < 0 || $units > 999) {
            $problem = 'Use a channel from 1 to 5 and a count from 0 to 999.';
        } else {
            set_stock($slot, $units);
            audit('stock_set', ['member' => $me, 'slot' => $slot, 'units' => $units]);
            $notice = 'Channel ' . $slot . ' now has ' . $units . ' unit(s).';
        }
    } elseif ($action === 'price') {
        $slot = (int)($_POST['slot'] ?? 0);
        $raw = trim((string)($_POST['price'] ?? ''));
        if ($slot < 1 || $slot > 5 || $raw === '' || !is_numeric($raw) || (float)$raw < 0 || (float)$raw > 99999) {
            $problem = 'Use a channel from 1 to 5 and a price of 0 or more pesos.';
        } else {
            set_price($slot, (float)$raw);
            audit('price_set', ['member' => $me, 'slot' => $slot, 'pesos' => number_format((float)$raw, 2, '.', '')]);
            $notice = 'Channel ' . $slot . ' now costs ' . number_format((float)$raw, 2, '.', '') . ' pesos per unit.';
        }
    } elseif ($action === 'payment') {
        $on = isset($_POST['payment_required']);
        setting_set('payment_required', $on ? '1' : '0');
        audit('payment_setting', ['member' => $me, 'required' => $on]);
        $notice = $on ? 'Payment is on. The kiosk will not move until payment is paid.' : 'Payment is off. The kiosk can dispense without payment.';
    } elseif ($action === 'paymongo') {
        $key = trim((string)($_POST['pmkey'] ?? ''));
        if (isset($_POST['clear_pmkey'])) {
            setting_set('paymongo_secret_key', '');
            audit('paymongo_cleared', ['member' => $me]);
            $notice = 'Removed the PayMongo key. GCash is off. Cash recording still works.';
        } elseif ($key !== '') {
            if (!str_starts_with($key, 'sk_test_') && !str_starts_with($key, 'sk_live_')) {
                $problem = 'That does not look like a PayMongo secret key. It must start with sk_test_ or sk_live_.';
            } else {
                setting_set('paymongo_secret_key', $key);
                audit('paymongo_saved', ['member' => $me, 'mode' => paymongo_mode()]);
                $notice = 'Saved the PayMongo key (' . paymongo_mode() . ' mode). GCash now goes to the real PayMongo checkout page.';
            }
        } else {
            $problem = 'Paste the secret key, or tick Remove to delete the saved key.';
        }
    } elseif ($action === 'paymongo_test') {
        if (!paymongo_ready()) {
            $problem = 'No PayMongo key is set. Paste one and save first.';
        } else {
            try {
                $testItems = [['slot' => 4, 'qty' => 1, 'drug' => drug_for_slot(4)]];
                $session = create_checkout_session($me, 'test', $testItems, kiosk_base_url());
                audit('paymongo_test_ok', ['member' => $me, 'checkout_session_id' => $session['id'] ?? null]);
                $notice = 'PayMongo test worked. It made a test checkout for 1 Cetirizine (' . paymongo_mode() . ' key). Nothing was charged.';
            } catch (RuntimeException $e) {
                $problem = 'The PayMongo test failed. ' . $e->getMessage();
            }
        }
    } elseif ($action === 'role') {
        $role = (string)($_POST['role'] ?? 'user');
        $old = member_role($user);
        if ($old === $role) {
            $notice = $user . ' is already a ' . $role . '.';
        } elseif (set_member_role($user, $role)) {
            audit('member_role_changed', ['member' => $me, 'target' => $user, 'from' => $old, 'to' => $role]);
            $notice = 'Changed ' . $user . ' to ' . $role . '.';
        } else {
            $problem = 'Could not change ' . $user . '. The last admin must stay.';
        }
    } elseif ($action === 'remove') {
        if ($user === $me) {
            $problem = 'You cannot remove your own account.';
        } elseif (remove_member($user)) {
            audit('member_removed', ['member' => $me, 'gone_member' => $user]);
            $notice = 'Removed the account ' . $user . '.';
        } else {
            $problem = 'Could not remove ' . $user . '. The last admin must stay.';
        }
    }
}

$rows = member_rows();
$db = db();
$counts = [
    'scans' => (int)$db->query('SELECT COUNT(*) FROM scans')->fetchColumn(),
    'commands' => (int)$db->query('SELECT COUNT(*) FROM commands')->fetchColumn(),
    'dispensed' => (int)$db->query("SELECT COUNT(*) FROM commands WHERE status = 'dispensed'")->fetchColumn(),
    'audit' => (int)$db->query('SELECT COUNT(*) FROM audit')->fetchColumn(),
    'payments' => (int)$db->query('SELECT COUNT(*) FROM payments')->fetchColumn(),
];
$events = $db->query('SELECT ts, event, member, scan_id FROM audit ORDER BY id DESC LIMIT 10')->fetchAll();
$consults = recent_consults(5);
$payments = recent_payments(10);
$paymentOn = payment_required();
$prices = price_rows();
$paymongoKeySet = paymongo_ready();
$paymongoMode = paymongo_mode();
$paymongoHint = paymongo_key_hint();

$lastPoll = machine_last_poll();
$pollAge = $lastPoll === null ? null : time() - (int)strtotime($lastPoll . ' UTC');
$online = $pollAge !== null && $pollAge <= 15;
$stock = stock_rows();
$active = active_command();
$ai = ai_settings();
$aiKeySet = $ai['key'] !== '';
$aiModel = $ai['model'];
$reader = reader_choice();
$readerReady = reader_ready();
$readerKeySet = reader_key() !== '';
$readerLabel = reader_label($reader);

$lowLimit = (int)(cfg()['low_stock_units'] ?? 5);
$emptyChannels = [];
$lowChannels = [];
foreach ($stock as $slot => $row) {
    if ($row['units'] <= 0) {
        $emptyChannels[] = (int)$slot;
    } elseif ($row['units'] <= $lowLimit) {
        $lowChannels[] = (int)$slot;
    }
}

$channelText = static function (array $list): string {
    $parts = [];
    foreach ($list as $slot) {
        $parts[] = 'CH' . $slot . ' (' . drug_for_slot($slot) . ')';
    }
    return implode(', ', $parts);
};
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MedScan Kiosk - Admin dashboard</title>
<style>
  :root { --ink:#0f2b2f; --teal:#0f766e; --line:#d7e3e2; --warn:#b42318; --ok:#067647; }
  * { box-sizing: border-box; }
  body { margin:0; font-family: system-ui, "Segoe UI", sans-serif; background:#eef5f4; color:var(--ink); }
  header { display:flex; align-items:center; justify-content:space-between; gap:1rem;
           padding:1rem 1.5rem; background:var(--teal); color:#fff; }
  header h1 { font-size:1.15rem; margin:0; }
  header .who { font-size:.85rem; display:flex; gap:.8rem; align-items:center; }
  header a { color:#fff; }
  main { max-width:1000px; margin:1.5rem auto; padding:0 1rem; display:grid; gap:1.2rem; }
  .card { background:#fff; border:1px solid var(--line); border-radius:14px; padding:1.1rem 1.25rem; }
  .card h2 { margin:0 0 .8rem; font-size:1rem; text-transform:uppercase; letter-spacing:.08em; color:#3d5c5a; }
  table { width:100%; border-collapse:collapse; font-size:.9rem; }
  th, td { text-align:left; padding:.5rem .4rem; border-bottom:1px solid var(--line); }
  th { color:#3d5c5a; font-weight:600; }
  .tag { font-size:.75rem; padding:.15rem .5rem; border-radius:999px; background:#f1f7f6; border:1px solid var(--line); }
  .tag.admin { background:#ecfdf3; color:var(--ok); }
  .tag.warn { background:#fef3f2; color:var(--warn); border-color:#fecdca; font-weight:600; }
  tr.low td { background:#fffaeb; }
  tr.empty td { background:#fef3f2; }
  input, select { font:inherit; padding:.5rem .6rem; border:1px solid var(--line); border-radius:8px; width:100%; }
  label { display:block; font-size:.82rem; color:#3d5c5a; }
  .form-row { display:grid; grid-template-columns: 1.4fr 1.4fr 1fr auto; gap:.6rem; align-items:end; }
  @media (max-width: 720px) { .form-row { grid-template-columns: 1fr; } }
  button { font:inherit; cursor:pointer; border:1px solid transparent; border-radius:8px; padding:.55rem .9rem; background:var(--teal); color:#fff; }
  button.ghost { background:#fff; color:var(--warn); border-color:var(--line); }
  select { width:auto; }
  .note { border-radius:10px; padding:.65rem .85rem; font-size:.9rem; margin-bottom:.9rem; }
  .note.ok { background:#ecfdf3; color:var(--ok); }
  .note.err { background:#fef3f2; color:var(--warn); }
  .stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(140px, 1fr)); gap:.8rem; }
  .stat { background:#f8fbfb; border:1px solid var(--line); border-radius:10px; padding:.8rem; }
  .stat b { display:block; font-size:1.4rem; }
  .stat span { font-size:.8rem; color:#5d7a78; }
  .muted { color:#5d7a78; font-size:.82rem; }
  .pw { position:relative; display:block; }
  .pw input { padding-right:2.6rem; }
  .pw .eye { position:absolute; right:.3rem; top:50%; transform:translateY(-50%); width:auto;
             margin:0; padding:.25rem; background:none; border:0; color:#5d7a78; line-height:0; }
  .pw .eye .off { display:none; }
  .pw .eye.shown .on { display:none; }
  .pw .eye.shown .off { display:inline; }
</style>
</head>
<body>
<header>
  <h1>MedScan Kiosk &mdash; Admin dashboard</h1>
  <div class="who">
    <span>Admin: <?= htmlspecialchars($me) ?></span>
    <a href="index.php">Kiosk</a>
    <a href="login.php?logout=1">Log out</a>
  </div>
</header>

<main>
  <?php if ($notice !== ''): ?><div class="note ok"><?= htmlspecialchars($notice) ?></div><?php endif; ?>
  <?php if ($problem !== ''): ?><div class="note err"><?= htmlspecialchars($problem) ?></div><?php endif; ?>

  <section class="card">
    <h2>Machine use</h2>
    <div class="stats">
      <div class="stat"><b><?= $counts['scans'] ?></b><span>scans</span></div>
      <div class="stat"><b><?= $counts['commands'] ?></b><span>dispense commands</span></div>
      <div class="stat"><b><?= $counts['dispensed'] ?></b><span>completed dispenses</span></div>
      <div class="stat"><b><?= $counts['audit'] ?></b><span>audit events</span></div>
      <div class="stat"><b><?= $counts['payments'] ?></b><span>payments saved</span></div>
    </div>
  </section>

  <?php if ($emptyChannels !== [] || $lowChannels !== []): ?>
  <div class="note err">
    <b>Refill needed.</b>
    <?php if ($emptyChannels !== []): ?>Empty: <?= htmlspecialchars($channelText($emptyChannels)) ?>.<?php endif; ?>
    <?php if ($lowChannels !== []): ?>Low (<?= $lowLimit ?> units or fewer): <?= htmlspecialchars($channelText($lowChannels)) ?>.<?php endif; ?>
    Fill these channels before the next customer.
  </div>
  <?php endif; ?>

  <section class="card">
    <h2>Machine</h2>
    <p style="margin:0 0 .8rem">
      <span class="tag <?= $online ? 'admin' : '' ?>"><?= $online ? 'Connected' : 'Not connected' ?></span>
      <span class="muted">
        <?php if ($lastPoll === null): ?>
          The Arduino bridge has not asked for work yet. Start it with the serial bridge command.
        <?php else: ?>
          Last check from the bridge: <?= htmlspecialchars($lastPoll) ?> UTC
          (<?= $pollAge ?> second(s) ago).
        <?php endif; ?>
      </span>
    </p>
    <p style="margin:0 0 .8rem">
      <b><?= $active === null ? 'Idle' : 'Dispensing from channel ' . (int)$active['slot'] ?></b>
      <span class="muted"><?= $active === null ? 'No dispense running.' : htmlspecialchars((string)$active['drug']) . ' - ' . (int)$active['qty'] . ' unit(s), status ' . htmlspecialchars((string)$active['status']) . '.' ?></span>
    </p>

    <table>
      <thead><tr><th>Channel</th><th>Medicine</th><th>Units left</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($stock as $slot => $row): ?>
        <?php $state = $row['units'] <= 0 ? 'empty' : ($row['units'] <= $lowLimit ? 'low' : ''); ?>
        <tr class="<?= $state ?>">
          <td>CH<?= (int)$slot ?></td>
          <td><?= htmlspecialchars(drug_for_slot((int)$slot)) ?></td>
          <td>
            <form method="post" action="admin.php" style="display:flex;gap:.4rem;align-items:center">
              <input type="hidden" name="action" value="stock">
              <input type="hidden" name="slot" value="<?= (int)$slot ?>">
              <input name="units" type="number" min="0" max="999" value="<?= (int)$row['units'] ?>" style="width:90px">
              <button class="ghost" type="submit" style="color:var(--teal)">Save</button>
            </form>
          </td>
          <td>
            <?php if ($row['units'] <= 0): ?><span class="tag warn">Empty</span><?php endif; ?>
            <?php if ($row['units'] > 0 && $row['units'] <= $lowLimit): ?><span class="tag warn">Low</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted" style="margin:.6rem 0 0">The count goes down by the units the board confirms after each dispense. Set it by hand when you refill a channel.
      Low means <?= $lowLimit ?> units or fewer; zero means empty. Change this limit with <code>low_stock_units</code> in <code>kiosk/config.php</code>.</p>
  </section>

  <section class="card">
    <h2>Payment</h2>
    <p style="margin:0 0 .9rem">
      <span class="tag <?= $paymentOn ? 'admin' : 'warn' ?>"><?= $paymentOn ? 'On' : 'Off' ?></span>
      <span class="muted">When payment is on, the kiosk will not move until a payment is paid and saved.</span>
    </p>
    <form method="post" action="admin.php" style="margin-bottom:1rem">
      <input type="hidden" name="action" value="payment">
      <label style="display:flex;gap:.5rem;align-items:center;margin-bottom:.6rem">
        <input type="checkbox" name="payment_required" value="1" style="width:auto" <?= $paymentOn ? 'checked' : '' ?>>
        Require payment before dispensing
      </label>
      <button type="submit">Save payment switch</button>
    </form>

    <table>
      <thead><tr><th>Channel</th><th>Medicine</th><th>Price per unit (pesos)</th><th></th></tr></thead>
      <tbody>
      <?php foreach (cfg()['slots'] as $name => $number): ?>
        <?php $slot = (int)$number; ?>
        <tr>
          <td>CH<?= $slot ?></td>
          <td><?= htmlspecialchars((string)$name) ?></td>
          <td>
            <form method="post" action="admin.php" style="display:flex;gap:.4rem;align-items:center">
              <input type="hidden" name="action" value="price">
              <input type="hidden" name="slot" value="<?= $slot ?>">
              <input name="price" type="number" min="0" step="0.01" value="<?= number_format((float)($prices[$slot] ?? 0), 2, '.', '') ?>" style="width:110px">
              <button class="ghost" type="submit" style="color:var(--teal)">Save</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="muted" style="margin:.6rem 0 0">These are the starting prices. Change them here to match your real prices. A price of 0 pesos still needs a paid record of 0 pesos when payment is on.</p>

    <h3 style="font-size:.9rem;margin:1rem 0 .5rem">GCash (PayMongo)</h3>
    <p style="margin:0 0 .9rem">
      <span class="tag <?= $paymongoKeySet ? 'admin' : 'warn' ?>"><?= $paymongoKeySet ? 'GCash ready' : 'GCash needs a key' ?></span>
      <span class="muted">
        <?php if ($paymongoKeySet): ?>
          Mode: <b><?= $paymongoMode === 'live' ? 'Live (real money)' : 'Test (no real money)' ?></b>
          &middot; key ends with <?= htmlspecialchars($paymongoHint) ?>
        <?php else: ?>
          No PayMongo key is saved. Cash still works (record only). GCash stays off until you save a key.
        <?php endif; ?>
      </span>
    </p>
    <form method="post" action="admin.php">
      <input type="hidden" name="action" value="paymongo">
      <div class="form-row" style="grid-template-columns: 1.8fr auto">
        <label>PayMongo secret key (starts with sk_test_ or sk_live_)
          <span class="pw">
            <input id="pm_key" name="pmkey" type="password" autocomplete="off" placeholder="Paste the secret key, or leave blank to keep it">
            <button type="button" class="eye" onclick="togglePw('pm_key', this)" aria-label="Show key" title="Show key">
              <svg class="on" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
              <svg class="off" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M3 3l18 18"/></svg>
            </button>
          </span>
        </label>
        <button type="submit">Save GCash key</button>
      </div>
      <?php if ($paymongoKeySet): ?>
      <label style="display:flex;gap:.5rem;align-items:center;margin-top:.6rem">
        <input type="checkbox" name="clear_pmkey" value="1" style="width:auto">
        Remove the saved key and turn GCash off
      </label>
      <?php endif; ?>
    </form>
    <p class="muted" style="margin:.7rem 0 0">
      Make a free PayMongo account and copy the secret key from its dashboard. Test keys move no real money.
      GCash fee is about 2.23% of the price. Cash has no fee. Card is not offered: its fee (3.125% + 13.39 pesos) is too big for small prices.
    </p>
    <form method="post" action="admin.php" style="margin-top:.7rem">
      <input type="hidden" name="action" value="paymongo_test">
      <button class="ghost" type="submit" style="color:var(--teal)">Test GCash setup</button>
      <span class="muted">Makes one test checkout on PayMongo. It charges nothing.</span>
    </form>

    <h3 style="font-size:.9rem;margin:1rem 0 .5rem">Last payments</h3>
    <?php if ($payments === []): ?>
      <p class="muted" style="margin:0">No payment has been saved yet.</p>
    <?php else: ?>
    <table>
      <thead><tr><th>Time (UTC)</th><th>Member</th><th>Medicine</th><th>Count</th><th>Amount</th><th>Method</th></tr></thead>
      <tbody>
      <?php foreach ($payments as $p): ?>
        <tr>
          <td><?= htmlspecialchars((string)$p['ts']) ?></td>
          <td><?= htmlspecialchars((string)$p['member']) ?></td>
          <td><?= htmlspecialchars((string)($p['drug'] ?? 'CH' . (int)($p['slot'] ?? 0))) ?></td>
          <td><?= (int)($p['qty'] ?? 0) ?></td>
          <td><?= number_format((float)($p['amount_pesos'] ?? 0), 2, '.', '') ?> pesos</td>
          <td><?= htmlspecialchars(payment_method_label((string)($p['method'] ?? 'cash'))) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Scan reader</h2>
    <p style="margin:0 0 .9rem">
      <span class="tag <?= $readerReady ? 'admin' : 'warn' ?>"><?= $readerReady ? 'Ready' : 'Needs a key' ?></span>
      <span class="muted">
        Reader: <b><?= $reader === 'local' ? 'Local (Tesseract)' : htmlspecialchars($readerLabel) ?></b>
        <?php if ($reader !== 'local'): ?>
          &middot; key <?= $readerKeySet ? 'is set' : 'is not set' ?>
        <?php else: ?>
          &middot; no key needed
        <?php endif; ?>
      </span>
    </p>
    <form method="post" action="admin.php">
      <input type="hidden" name="action" value="reader">
      <div class="form-row" style="grid-template-columns: 1.4fr 1.6fr auto">
        <label>Reader
          <select name="reader">
            <?php foreach (reader_choices() as $value => $label): ?>
              <option value="<?= htmlspecialchars($value, ENT_QUOTES) ?>" <?= $reader === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Key for OCR.space or Google (not needed for local)
          <span class="pw">
            <input id="r_key" name="rkey" type="password" autocomplete="off" placeholder="Paste the key, or leave blank">
            <button type="button" class="eye" onclick="togglePw('r_key', this)" aria-label="Show key" title="Show key">
              <svg class="on" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
              <svg class="off" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/><path d="M3 3l18 18"/></svg>
            </button>
          </span>
        </label>
        <button type="submit">Save</button>
      </div>
      <?php if ($readerKeySet): ?>
      <label style="display:flex;gap:.5rem;align-items:center;margin-top:.6rem">
        <input type="checkbox" name="clear_reader_key" value="1" style="width:auto">
        Remove the saved key
      </label>
      <?php endif; ?>
    </form>
    <p class="muted" style="margin:.7rem 0 0">
      OCR.space gives a free key with an email, and asks for no card.
      Free: 25,000 reads a month. Google Cloud Vision needs a billing account.
      The local reader is free and needs no key.
    </p>
    <form method="post" action="admin.php" style="margin-top:.7rem">
      <input type="hidden" name="action" value="reader_test">
      <button class="ghost" type="submit" style="color:var(--teal)">Test with the last photo</button>
      <span class="muted">Sends the newest uploaded photo to the reader and shows the text it reads.</span>
    </form>
  </section>

  <section class="card">
    <h2>AI consult</h2>
    <p style="margin:0 0 .9rem">
      <span class="tag <?= $aiKeySet ? 'admin' : 'warn' ?>"><?= $aiKeySet ? 'Key is set' : 'Key is not set' ?></span>
      <span class="muted">
        <?php if ($aiKeySet): ?>
          Provider: <?= htmlspecialchars(ai_provider_label($ai['provider'])) ?>
          &middot; model: <?= $aiModel === '' ? 'none' : htmlspecialchars($aiModel) ?>
          <?php if ($aiModel === ''): ?>&mdash; add a model name, or the consult stays off.<?php endif; ?>
          &middot; key ends with <?= htmlspecialchars(substr($ai['key'], -4)) ?>
        <?php else: ?>
          Members cannot use the consult page until you save a key and a model.
        <?php endif; ?>
      </span>
    </p>
    <form method="post" action="admin.php">
      <input type="hidden" name="action" value="ai">
      <div class="form-row" style="grid-template-columns: 1.1fr 1.6fr 1.2fr auto">
        <label>Provider
          <select name="provider">
            <?php foreach (ai_provider_labels() as $value => $label): ?>
              <option value="<?= htmlspecialchars($value, ENT_QUOTES) ?>" <?= $ai['provider'] === $value ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>API key
          <span class="pw">
            <input id="ai_key" name="key" type="password" autocomplete="off" placeholder="Paste the key, or leave blank to keep it">
            <button type="button" class="eye" onclick="togglePw('ai_key', this)" aria-label="Show key" title="Show key">
              <svg class="on" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
              <svg class="off" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/><path d="M3 3l18 18"/></svg>
            </button>
          </span>
        </label>
        <label>Model name
          <input name="model" value="<?= htmlspecialchars($aiModel, ENT_QUOTES) ?>" placeholder="for example llama-3.3-70b-versatile">
        </label>
        <button type="submit">Save</button>
      </div>
      <?php if ($aiKeySet): ?>
      <label style="display:flex;gap:.5rem;align-items:center;margin-top:.6rem">
        <input type="checkbox" name="clear_key" value="1" style="width:auto">
        Remove the key and turn the consult off
      </label>
      <?php endif; ?>
    </form>
    <form method="post" action="admin.php" style="margin-top:.7rem">
      <input type="hidden" name="action" value="ai_test">
      <button class="ghost" type="submit" style="color:var(--teal)">Test the AI</button>
      <span class="muted">Sends one sample symptom (sore throat, mild fever) and shows the answer above.</span>
    </form>
  </section>

  <section class="card">
    <h2>New account</h2>
    <form method="post" action="admin.php">
      <input type="hidden" name="action" value="add">
      <div class="form-row">
        <label>User name
          <input name="username" required pattern="[A-Za-z0-9._-]{3,32}" title="3 to 32 letters, numbers, dots or dashes">
        </label>
        <label>Password
          <span class="pw">
            <input id="new_pass" name="password" type="password" required minlength="6" autocomplete="new-password">
            <button type="button" class="eye" onclick="togglePw('new_pass', this)" aria-label="Show password" title="Show password">
              <svg class="on" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
              <svg class="off" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/><path d="M3 3l18 18"/></svg>
            </button>
          </span>
        </label>
        <label>Type
          <select name="role">
            <option value="user">User (kiosk only)</option>
            <option value="admin">Admin (dashboard too)</option>
          </select>
        </label>
        <button type="submit">Add account</button>
      </div>
      <p class="muted" style="margin:.6rem 0 0">A user account can scan and dispense. An admin account can also open this page and make accounts.</p>
    </form>
  </section>

  <section class="card">
    <h2>Members (<?= count($rows) ?>)</h2>
    <table>
      <thead><tr><th>User name</th><th>Type</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $name => $row): ?>
        <tr>
          <td><?= htmlspecialchars($name) ?><?= $name === $me ? ' <span class="muted">(you)</span>' : '' ?></td>
          <td>
            <form method="post" action="admin.php" style="display:flex;gap:.4rem;align-items:center">
              <input type="hidden" name="action" value="role">
              <input type="hidden" name="username" value="<?= htmlspecialchars($name, ENT_QUOTES) ?>">
              <select name="role" style="width:auto">
                <option value="user" <?= $row['role'] === 'user' ? 'selected' : '' ?>>User</option>
                <option value="admin" <?= $row['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
              </select>
              <button class="ghost" type="submit" style="color:var(--teal)">Save</button>
            </form>
          </td>
          <td style="text-align:right">
            <?php if ($name !== $me): ?>
            <form method="post" action="admin.php" onsubmit="return confirm('Remove <?= htmlspecialchars($name, ENT_QUOTES) ?>?');">
              <input type="hidden" name="action" value="remove">
              <input type="hidden" name="username" value="<?= htmlspecialchars($name, ENT_QUOTES) ?>">
              <button class="ghost" type="submit">Remove</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>

  <section class="card">
    <h2>AI consults (last 5)</h2>
    <?php if ($consults === []): ?>
      <p class="muted" style="margin:0">No member has asked the AI yet.</p>
    <?php else: ?>
    <table>
      <thead><tr><th>Time (UTC)</th><th>Member</th><th>Symptoms</th><th>Answer</th></tr></thead>
      <tbody>
      <?php foreach ($consults as $c): ?>
        <tr>
          <td><?= htmlspecialchars((string)$c['ts']) ?></td>
          <td><?= htmlspecialchars((string)$c['member']) ?></td>
          <td><?= htmlspecialchars(mb_substr((string)$c['symptoms'], 0, 70)) ?></td>
          <td>
            <?php if ((int)$c['urgent'] === 1): ?>
              <span class="tag warn">See a doctor</span>
            <?php else: ?>
              <?= htmlspecialchars((string)($c['medicine'] ?? 'No match')) ?>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Last 10 audit events</h2>
    <table>
      <thead><tr><th>Time (UTC)</th><th>Event</th><th>Member</th><th>Scan</th></tr></thead>
      <tbody>
      <?php foreach ($events as $e): ?>
        <tr>
          <td><?= htmlspecialchars((string)$e['ts']) ?></td>
          <td><?= htmlspecialchars((string)$e['event']) ?></td>
          <td><?= htmlspecialchars((string)($e['member'] ?? '-')) ?></td>
          <td><?= htmlspecialchars((string)($e['scan_id'] ?? '-')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
</main>
<script>
function togglePw(id, btn) {
  var f = document.getElementById(id);
  var show = f.type === 'password';
  f.type = show ? 'text' : 'password';
  btn.classList.toggle('shown', show);
  btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
  btn.title = show ? 'Hide password' : 'Show password';
}
</script>
</body>
</html>
