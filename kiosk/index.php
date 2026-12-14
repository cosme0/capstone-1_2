<?php
declare(strict_types=1);
require __DIR__ . '/lib/store.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/pay.php';
require __DIR__ . '/lib/gateway.php';

// Members only.
require_login_page();
$member = current_member();
$isAdmin = is_admin();

$slots = cfg()['slots'];
$stock = stock_rows();
$paymentOn = payment_required();
$prices = price_rows();
$gcashReady = paymongo_ready();
$gcashMode = paymongo_mode();
$slotText = [];
foreach ($slots as $name => $slot) {
    $slotText[] = $name . ' = CH' . $slot;
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MedScan Kiosk</title>
<style>
  :root { --ink:#0f2b2f; --teal:#0f766e; --line:#d7e3e2; --warn:#b42318; --ok:#067647; }
  * { box-sizing: border-box; }
  body { margin:0; font-family: system-ui, "Segoe UI", sans-serif; background:#eef5f4; color:var(--ink); }
  header { display:flex; align-items:center; justify-content:space-between; gap:1rem;
           padding:1rem 1.5rem; background:var(--teal); color:#fff; }
  header h1 { font-size:1.15rem; margin:0; letter-spacing:.02em; }
  header .pill { font-size:.8rem; background:rgba(255,255,255,.18); padding:.3rem .6rem; border-radius:999px; }
  header .who { font-size:.82rem; display:flex; align-items:center; gap:.7rem; }
  header .who a { color:#fff; text-decoration:underline; }
  main { max-width:1100px; margin:1.5rem auto; padding:0 1rem; display:grid; gap:1.2rem;
         grid-template-columns: minmax(0,1.1fr) minmax(0,1fr); }
  @media (max-width: 860px) { main { grid-template-columns: 1fr; } }
  .card { background:#fff; border:1px solid var(--line); border-radius:14px; padding:1.1rem 1.25rem; }
  .card h2 { margin:0 0 .8rem; font-size:1rem; text-transform:uppercase; letter-spacing:.08em; color:#3d5c5a; }
  video, #shot { width:100%; border-radius:10px; background:#0b1b1c; aspect-ratio:4/3; object-fit:cover; display:block; }
  button { font:inherit; cursor:pointer; border-radius:10px; border:1px solid transparent; padding:.7rem 1rem; }
  button:disabled { opacity:.5; cursor:not-allowed; }
  .primary { background:var(--teal); color:#fff; }
  .ghost { background:#fff; border-color:var(--line); color:var(--ink); }
  .danger { background:var(--warn); color:#fff; }
  .row { display:flex; gap:.6rem; flex-wrap:wrap; margin-top:.8rem; }
  label.field { display:block; margin:.6rem 0; font-size:.85rem; color:#3d5c5a; }
  label.field input, label.field select { display:block; width:100%; margin-top:.25rem; padding:.55rem .6rem;
                      border:1px solid var(--line); border-radius:8px; font:inherit; background:#fff; }
  .check { display:flex; gap:.55rem; align-items:flex-start; margin:.7rem 0; font-size:.92rem; }
  .check input { margin-top:.2rem; width:1.05rem; height:1.05rem; }
  #msg { border-radius:10px; padding:.7rem .9rem; font-size:.92rem; display:none; }
  #msg.show { display:block; }
  #msg.err { background:#fef3f2; color:var(--warn); }
  #msg.ok { background:#ecfdf3; color:var(--ok); }
  #msg.info { background:#f1f7f6; color:#3d5c5a; }
  pre { background:#0b1b1c; color:#d6e6e4; padding:.8rem; border-radius:10px; font-size:.78rem;
        overflow:auto; max-height:180px; white-space:pre-wrap; }
  #readBox { margin:.9rem 0; border:1px solid var(--line); border-radius:12px; padding:.8rem .9rem; background:#f8fbfb; }
  #readBox h3 { margin:0 0 .5rem; font-size:.8rem; text-transform:uppercase; letter-spacing:.08em; color:#3d5c5a; }
  #readText { margin:0; max-height:220px; }
  .found { display:flex; flex-wrap:wrap; gap:.4rem; margin-top:.6rem; }
  .found span { font-size:.82rem; background:#fff; border:1px solid var(--line); border-radius:999px; padding:.25rem .6rem; }
  .found span b { color:var(--teal); font-weight:600; }
  #itemsTable { width:100%; border-collapse:collapse; font-size:.9rem; margin:.5rem 0; }
  #itemsTable th, #itemsTable td { text-align:left; padding:.4rem .3rem; border-bottom:1px solid var(--line); }
  #itemsTable input { width:70px; padding:.3rem .4rem; font:inherit; border:1px solid var(--line); border-radius:6px; }
  #cleanNote { margin:.5rem 0 0; font-size:.78rem; color:#3d5c5a; }
  #payBox { margin:.9rem 0; border:1px solid var(--line); border-radius:12px; padding:.8rem .9rem; background:#f8fbfb; }
  #payBox h3 { margin:0 0 .5rem; font-size:.8rem; text-transform:uppercase; letter-spacing:.08em; color:#3d5c5a; }
  #payTotal { font-size:1.3rem; font-weight:700; color:var(--ink); }
  #manualPayBox { margin:.9rem 0; border:1px solid var(--line); border-radius:12px; padding:.8rem .9rem; background:#f8fbfb; }
  #manualPayBox h3 { margin:0 0 .5rem; font-size:.8rem; text-transform:uppercase; letter-spacing:.08em; color:#3d5c5a; }
  #mPayTotal { font-size:1.2rem; font-weight:700; color:var(--ink); }
  .big { font-size:1.4rem; font-weight:600; }
  .muted { color:#5d7a78; font-size:.85rem; }
  .state { display:flex; align-items:center; gap:.5rem; font-weight:600; }
  .dot { width:.6rem; height:.6rem; border-radius:50%; background:#98a2b3; }
  .dot.pending { background:#f79009; } .dot.dispensed { background:var(--ok); }
  .dot.jam { background:var(--warn); } .dot.cancelled { background:#98a2b3; }
  footer { max-width:1100px; margin:0 auto 2rem; padding:0 1rem; }
</style>
</head>
<body>
<header>
  <h1>MedScan Kiosk &mdash; Demo</h1>
  <div class="who">
    <span class="pill">Channels: <?= htmlspecialchars(implode(' | ', $slotText)) ?></span>
    <span>Member: <?= htmlspecialchars((string)$member) ?></span>
    <a href="consult.php">Not sure what to take?</a>
    <?php if (is_admin()): ?><a href="admin.php">Admin dashboard</a><?php endif; ?>
    <a href="login.php?logout=1">Log out</a>
  </div>
</header>

<main>
  <section class="card">
    <h2>Step 1 &mdash; Scan the prescription</h2>
    <video id="cam" autoplay playsinline muted></video>
    <img id="shot" alt="Captured prescription" style="display:none">
    <div class="row">
      <button class="primary" id="startBtn">Start camera</button>
      <button class="primary" id="captureBtn" disabled>Capture and read</button>
      <button class="ghost" id="retakeBtn" disabled>Retake</button>
    </div>
    <div class="row">
      <label class="ghost" style="display:inline-flex;align-items:center;gap:.5rem;border:1px solid var(--line);border-radius:10px;padding:.7rem 1rem;cursor:pointer">
        Use a photo instead
        <input type="file" id="fileInput" accept="image/*" capture="environment" hidden>
      </label>
    </div>
    <div id="msg"></div>
  </section>

  <section class="card">
    <h2>Step 2 &mdash; Check the details</h2>
    <div id="empty" class="muted">Scan a prescription to see the drug and the dose here.</div>
    <div id="verify" style="display:none">
      <div class="big" id="headline"></div>
      <div class="muted" id="channelLine"></div>

      <div id="readBox">
        <h3>Text read from the scan</h3>
        <pre id="readText"></pre>
        <div class="found" id="found"></div>
        <div id="cleanNote"></div>
      </div>

      <div id="itemsBox" style="display:none">
        <h3>Medicines on this script</h3>
        <table id="itemsTable">
          <thead><tr><th>Medicine</th><th>Strength</th><th>Count</th><th>Channel</th></tr></thead>
          <tbody></tbody>
        </table>
      </div>

      <?php if ($paymentOn): ?>
      <div id="payBox">
        <h3>Step 3 &mdash; Pay first</h3>
        <div class="muted">Total to pay: <span id="payTotal">0.00</span> pesos. The machine will not move until payment is paid.</div>
        <?php if ($gcashReady): ?>
        <div class="muted" style="margin-top:.4rem">GCash is ready<?php if ($gcashMode === 'test'): ?> (test mode — no real money)<?php endif; ?>. Pay with GCash or with cash.</div>
        <?php else: ?>
        <div class="muted" style="margin-top:.4rem">GCash is not set up yet. The admin must save the PayMongo key in the dashboard. Cash works now.</div>
        <?php endif; ?>
        <label class="field">Pay with
          <select id="payMethod">
            <option value="cash">Cash</option>
            <option value="gcash" <?= $gcashReady ? '' : 'disabled' ?>>GCash</option>
          </select>
        </label>
        <div class="row" style="margin-top:0">
          <button class="primary" id="payBtn">Pay now</button>
          <button class="ghost" id="gcashBtn" <?= $gcashReady ? '' : 'disabled' ?>>Pay with GCash</button>
        </div>
        <div class="muted" id="payInfo" style="margin-top:.5rem"></div>
      </div>
      <?php endif; ?>

      <div id="singleFields">
      <label class="field">Drug <input id="fDrug" autocomplete="off"></label>
      <label class="field">Dose <input id="fDose" autocomplete="off"></label>
      <label class="field">Quantity (count) <input id="fQty" type="number" min="1" max="20" step="1"></label>
      <label class="field">Frequency <input id="fFreq" autocomplete="off"></label>
      <label class="field">Prescriber <input id="fDoc" autocomplete="off"></label>
      </div>

      <div class="check"><input type="checkbox" id="customerOk">
        <span>Customer confirms: &ldquo;Yes, this matches my script.&rdquo;</span></div>

      <div class="row">
        <button class="primary" id="dispenseBtn">Dispense</button>
        <button class="ghost" id="resetBtn">New scan</button>
      </div>

      <div class="muted" id="payHint" style="margin-top:.5rem"></div>

    <h2>No prescription? Give medicine by hand</h2>
    <p class="muted" style="margin:0 0 .6rem">Pick the medicine and the count. The customer must confirm before the motor moves.</p>
    <div class="row" style="align-items:end">
      <label class="field" style="margin:0;min-width:220px">Medicine
        <select id="mDrug">
          <?php foreach ($slots as $name => $number): ?>
            <?php $left = (int)($stock[(int)$number]['units'] ?? 0); ?>
            <?php $price = $prices[(int)$number] ?? 0; ?>
            <option value="<?= htmlspecialchars($name, ENT_QUOTES) ?>" data-price="<?= number_format((float)$price, 2, '.', '') ?>" data-slot="<?= (int)$number ?>" <?= $left <= 0 ? 'disabled' : '' ?>>
              <?= htmlspecialchars($name) ?> (CH<?= (int)$number ?>, <?= $left ?> left, <?= number_format((float)$price, 2, '.', '') ?> pesos)
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="field" style="margin:0;max-width:120px">Count
        <input id="mQty" type="number" min="1" max="20" step="1" value="1">
      </label>
    </div>
    <?php if ($paymentOn): ?>
    <div id="manualPayBox">
      <h3>Pay first</h3>
      <div class="muted">Total to pay: <span id="mPayTotal">0.00</span> pesos. The machine will not move until payment is paid.</div>
      <label class="field">Pay with
        <select id="mPayMethod">
          <option value="cash">Cash</option>
          <option value="gcash" <?= $gcashReady ? '' : 'disabled' ?>>GCash</option>
        </select>
      </label>
      <div class="row" style="margin-top:0">
        <button class="primary" id="mPayBtn">Pay now</button>
        <button class="ghost" id="mGcashBtn" <?= $gcashReady ? '' : 'disabled' ?>>Pay with GCash</button>
      </div>
      <div class="muted" id="mPayInfo" style="margin-top:.5rem"></div>
    </div>
    <?php endif; ?>
    <div class="check"><input type="checkbox" id="mOk">
      <span>Customer confirms: &ldquo;Yes, this medicine is right for me.&rdquo;</span></div>
    <div class="row">
      <button class="primary" id="mBtn" disabled>Dispense by hand</button>
    </div>
    <div class="muted" id="mInfo" style="margin-top:.6rem"></div>
  </section>

  <section class="card" style="grid-column:1/-1" id="statusCard">
    <h2>Step 3 &mdash; Dispense status</h2>
    <div class="state"><span class="dot" id="dot"></span><span id="stateText">Idle. No dispense running.</span></div>
    <div class="muted" id="stateDetail" style="margin-top:.4rem"></div>
    <div class="row">
      <button class="danger" id="takeoverBtn">STOP AND CANCEL</button>
    </div>
  </section>
</main>

<footer class="muted">
  Safety: no motor moves before the customer confirms the details<?php if ($paymentOn): ?> and pays<?php endif; ?>.
</footer>

<script>
const $ = (id) => document.getElementById(id);
let stream = null, scanId = null, commandId = null, pollTimer = null, scanReadable = false;
const PAYMENT_ON = <?= $paymentOn ? 'true' : 'false' ?>;
const PRICES = <?= json_encode($prices) ?>;
const SLOT_BY_NAME = <?= json_encode(array_map(static fn($n, $s) => ['name' => $n, 'slot' => (int)$s], array_keys($slots), array_values($slots))) ?>;
let paidForScan = false;
let manualPaidScanId = null;
let manualPaidKey = '';

function showMsg(text, kind) {
  const box = $('msg');
  box.textContent = text;
  box.className = 'show ' + kind;
}

function clearMsg() { $('msg').className = ''; }

async function startCamera() {
  try {
    stream = await navigator.mediaDevices.getUserMedia({
      video: { width: { ideal: 1280 }, height: { ideal: 960 }, facingMode: { ideal: 'environment' } }
    });
    $('cam').srcObject = stream;
    $('cam').style.display = 'block';
    $('shot').style.display = 'none';
    $('captureBtn').disabled = false;
    $('startBtn').disabled = true;
    clearMsg();
  } catch (e) {
    showMsg('Camera not available: ' + e.message + '. Use "Use a photo instead".', 'err');
  }
}

function grabFrame() {
  const video = $('cam');
  const canvas = document.createElement('canvas');
  canvas.width = video.videoWidth || 1280;
  canvas.height = video.videoHeight || 960;
  canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
  return new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.92));
}

async function sendImage(blob) {
  showMsg('Reading the prescription...', 'info');
  $('captureBtn').disabled = true;

  const form = new FormData();
  form.append('image', blob, 'prescription.jpg');

  try {
    const res = await fetch('api/scan.php', { method: 'POST', body: form });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Scan failed.');
    fillForm(data);
    if (!scanReadable) {
      showMsg('The scan is not clear. Take a new photo.', 'err');
    } else {
      showMsg('Text read. Check every field, then confirm.', 'ok');
    }
  } catch (e) {
    showMsg(e.message, 'err');
  } finally {
    $('captureBtn').disabled = stream === null;
  }
}

async function capture() {
  if (!stream) return;
  const blob = await grabFrame();
  const url = URL.createObjectURL(blob);
  $('shot').src = url;
  $('shot').style.display = 'block';
  $('cam').style.display = 'none';
  $('retakeBtn').disabled = false;
  await sendImage(blob);
}

function fillForm(data) {
  scanId = data.scan_id;
  const p = data.parsed;
  $('empty').style.display = 'none';
  $('verify').style.display = 'block';
  scanReadable = p.readable !== false;
  if (!scanReadable) {
    $('headline').textContent = 'Cannot read the scan';
    $('channelLine').textContent = 'The text is not a clear prescription. Take a new photo. No dispense is possible.';
  } else {
    $('headline').textContent = (p.drug || 'Unknown drug') + ' ' + (p.dose || '');
    $('channelLine').textContent = data.slot ? 'Dispenser channel ' + data.slot : 'This drug is not in any channel - do not dispense.';
  }
  $('fDrug').value = p.drug || '';
  $('fDose').value = p.dose || '';
  $('fQty').value = p.qty || 1;
  $('fFreq').value = p.frequency || '';
  $('fDoc').value = p.prescriber || '';

  const items = Array.isArray(p.items) ? p.items : [];
  if (items.length > 1) {
    $('itemsBox').style.display = 'block';
    $('singleFields').style.display = 'none';
    showItems(items);
    $('headline').textContent = items.length + ' medicines on this script';
    $('channelLine').textContent = items.map((it) => it.drug + ' = CH' + it.slot).join('  |  ');
  } else {
    $('itemsBox').style.display = 'none';
    $('singleFields').style.display = 'block';
  }
  $('readText').textContent = p.raw_text || '(no text found)';
  const notes = [];
  if (p.engine && p.engine !== 'tesseract') notes.push('Read by ' + (p.engine_label || p.engine) + '.');
  if (p.cleaned) notes.push('The photo was dim or soft, so the kiosk cleaned it before reading.');
  if (p.engine_note) notes.push('Google Vision did not work: ' + p.engine_note);
  $('cleanNote').textContent = notes.join(' ');
  showFound(p);
  $('customerOk').checked = false;
  paidForScan = false;
  const payInfo = $('payInfo');
  if (payInfo) payInfo.textContent = '';
  // No confirmation and no dispense until the scan makes sense.
  const canDispense = scanReadable && (items.length > 1 || data.slot !== null);
  $('customerOk').disabled = !canDispense;
  $('dispenseBtn').disabled = PAYMENT_ON ? true : !canDispense;
  if (PAYMENT_ON) refreshPayBox();
  setState('pending', 'Waiting for the customer to confirm', 'Channel ' + (data.slot || '-') + ' - ' + (p.qty || 1) + ' unit(s)');
}

function showItems(items) {
  const tbody = $('itemsTable').querySelector('tbody');
  tbody.innerHTML = '';
  for (const it of items) {
    const tr = document.createElement('tr');
    tr.dataset.drug = it.drug;

    const drug = document.createElement('td');
    drug.textContent = it.drug;

    const dose = document.createElement('td');
    dose.textContent = it.dose || '';

    const qty = document.createElement('td');
    const input = document.createElement('input');
    input.type = 'number';
    input.min = '1';
    input.max = '20';
    input.step = '1';
    input.value = it.qty || 1;
    input.addEventListener('input', () => {
      paidForScan = false;
      paidResetScan();
      if (PAYMENT_ON) refreshPayBox();
    });
    qty.append(input);

    const slot = document.createElement('td');
    slot.textContent = 'CH' + it.slot;

    tr.append(drug, dose, qty, slot);
    tbody.append(tr);
  }
}

function chosenItems() {
  const rows = [...document.querySelectorAll('#itemsTable tbody tr')];
  if (rows.length > 0) {
    return rows.map((tr) => ({
      drug: tr.dataset.drug,
      qty: parseInt(tr.querySelector('input').value, 10) || 1
    }));
  }
  const drug = $('fDrug').value;
  return drug ? [{ drug: drug, qty: parseInt($('fQty').value, 10) || 1 }] : [];
}

function slotForDrug(name) {
  const needle = String(name || '').trim().toLowerCase();
  if (!needle) return null;
  const found = SLOT_BY_NAME.find((x) => {
    const n = x.name.toLowerCase();
    return n === needle || n.includes(needle) || needle.includes(n);
  });
  return found ? found.slot : null;
}

function paidResetScan() {
  const info = $('payInfo');
  if (info) info.textContent = '';
  if (PAYMENT_ON && scanId) refreshPayBox();
}

function pesos(n) {
  return Number(n || 0).toFixed(2);
}

function currentScanItems() {
  return chosenItems().map((it) => ({
    drug: it.drug,
    slot: slotForDrug(it.drug),
    qty: it.qty
  })).filter((it) => it.slot !== null);
}

function scanTotal() {
  return currentScanItems().reduce((sum, it) => sum + (PRICES[it.slot] || 0) * it.qty, 0);
}

function refreshPayBox() {
  if (!PAYMENT_ON) return;
  const totalEl = $('payTotal');
  if (totalEl) totalEl.textContent = pesos(scanTotal());
  const hint = $('payHint');
  if (hint) hint.textContent = paidForScan ? 'Paid. You can press Dispense now.' : 'Pay first, then press Dispense. The machine will not move until payment is paid.';
  const btn = $('dispenseBtn');
  if (btn && scanId && scanReadable) btn.disabled = !paidForScan;
  const payBtn = $('payBtn');
  if (payBtn) payBtn.disabled = paidForScan;
}

function manualKey() {
  return $('mDrug').value + ':' + (parseInt($('mQty').value, 10) || 1);
}

function manualTotal() {
  const slot = parseInt($('mDrug').selectedOptions[0]?.dataset.slot || '0', 10);
  const price = parseFloat($('mDrug').selectedOptions[0]?.dataset.price || '0');
  const qty = parseInt($('mQty').value, 10) || 1;
  return (isNaN(price) ? 0 : price) * qty;
}

function refreshManualBox() {
  if (!PAYMENT_ON) return;
  const totalEl = $('mPayTotal');
  if (totalEl) totalEl.textContent = pesos(manualTotal());
  const ok = manualPaidScanId !== null && manualPaidKey === manualKey();
  const btn = $('mBtn');
  if (btn) btn.disabled = !(ok && $('mOk').checked);
  const payBtn = $('mPayBtn');
  if (payBtn) payBtn.disabled = ok;
}

async function payForScan() {
  if (!scanId) return;
  clearMsg();
  const btn = $('payBtn');
  if (btn) btn.disabled = true;
  const method = $('payMethod') ? $('payMethod').value : 'cash';
  if (method === 'gcash') { payGcashScan(); return; }
  try {
    const res = await fetch('api/pay.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ scan_id: scanId, method: 'cash', items: chosenItems() })
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Payment failed.');
    paidForScan = true;
    $('payInfo').textContent = 'Paid: ' + pesos(data.amount_pesos) + ' pesos by cash. Payment # ' + data.payment_id + '. Press Dispense now.';
    showMsg('Paid ' + pesos(data.amount_pesos) + ' pesos by cash. Press Dispense now.', 'ok');
    refreshPayBox();
  } catch (e) {
    showMsg(e.message, 'err');
    if (btn) btn.disabled = false;
  }
}

async function payGcashScan() {
  if (!scanId) return;
  clearMsg();
  const btn = $('gcashBtn');
  if (btn) btn.disabled = true;
  try {
    const res = await fetch('api/pay_gcash.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ scan_id: scanId, items: chosenItems() })
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'GCash checkout failed.');
    if (!data.checkout_url) throw new Error('PayMongo did not give a GCash page. Nothing was charged.');
    $('payInfo').textContent = 'Opening GCash for ' + pesos(data.amount_pesos) + ' pesos... Approve it in GCash, then come back here.';
    window.location.href = data.checkout_url;
  } catch (e) {
    showMsg(e.message, 'err');
    if (btn) btn.disabled = false;
  }
}

async function payManual() {
  const drug = $('mDrug').value;
  const qty = parseInt($('mQty').value, 10) || 1;
  const method = $('mPayMethod') ? $('mPayMethod').value : 'cash';
  if (method === 'gcash') { payGcashManual(drug, qty); return; }
  const btn = $('mPayBtn');
  if (btn) btn.disabled = true;
  $('mPayInfo').textContent = '';
  try {
    const res = await fetch('api/pay.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        drug: drug,
        qty: qty,
        method: 'cash'
      })
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Payment failed.');
    manualPaidScanId = data.scan_id;
    manualPaidKey = drug + ':' + qty;
    $('mPayInfo').textContent = 'Paid: ' + pesos(data.amount_pesos) + ' pesos by ' + (data.method_label || data.method) + '. Payment # ' + data.payment_id + '. Tick confirm, then dispense.';
    refreshManualBox();
  } catch (e) {
    $('mPayInfo').textContent = e.message;
    if (btn) btn.disabled = false;
  }
}

async function payGcashManual(drug, qty) {
  const btn = $('mGcashBtn');
  if (btn) btn.disabled = true;
  $('mPayInfo').textContent = '';
  try {
    const res = await fetch('api/pay_gcash.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ drug: drug, qty: qty })
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'GCash checkout failed.');
    if (!data.checkout_url) throw new Error('PayMongo did not give a GCash page. Nothing was charged.');
    $('mPayInfo').textContent = 'Opening GCash for ' + pesos(data.amount_pesos) + ' pesos... Order ' + data.scan_id + '. After paying, come back, tick confirm, then dispense.';
    window.location.href = data.checkout_url;
  } catch (e) {
    $('mPayInfo').textContent = e.message;
    if (btn) btn.disabled = false;
  }
}
function showFound(p) {
  const items = [
    ['Drug', p.drug],
    ['Dose', p.dose],
    ['Quantity', p.readable === false ? null : p.qty],
    ['Frequency', p.frequency],
    ['Prescriber', p.prescriber]
  ];
  const box = $('found');
  box.innerHTML = '';
  for (const [label, value] of items) {
    const chip = document.createElement('span');
    if (value === null || value === undefined || value === '') {
      chip.textContent = label + ': not found';
    } else {
      const b = document.createElement('b');
      b.textContent = String(value);
      chip.append(label + ': ', b);
    }
    box.append(chip);
  }
}

async function dispense() {
  if (!scanId) return;
  clearMsg();
  if (!scanReadable) return showMsg('The scan is not clear. Scan it again.', 'err');
  if (!$('customerOk').checked) return showMsg('The customer must confirm the details.', 'err');
  if (PAYMENT_ON && !paidForScan) return showMsg('Pay first. Press "Pay now", then Dispense.', 'err');

  $('dispenseBtn').disabled = true;
  try {
    const res = await fetch('api/dispense.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        scan_id: scanId,
        customer_confirmed: $('customerOk').checked,
        items: chosenItems()
      })
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Dispense failed.');
    commandId = data.command_id;
    const count = data.count || 1;
    showMsg('Approved. ' + count + ' medicine(s) queued.', 'ok');
    setState('pending', 'Dispensing' + (count > 1 ? ' ' + count + ' items' : ' from channel ' + data.slot), 'Waiting for the servo hatch to open...');
    startPolling();
  } catch (e) {
    showMsg(e.message, 'err');
    $('dispenseBtn').disabled = false;
  }
}

function startPolling() {
  clearInterval(pollTimer);
  pollTimer = setInterval(checkStatus, 1000);
}

async function checkStatus() {
  if (!scanId) return;
  try {
    const res = await fetch('api/status.php?scan_id=' + encodeURIComponent(scanId));
    if (!res.ok) return;
    const data = await res.json();
    const state = data.status;
    if (state === 'pending' || state === 'sent') {
      const progress = data.total > 1 ? ' (' + data.done + ' of ' + data.total + ' done)' : '';
      setState('pending', 'Dispensing' + progress, 'Channel ' + data.slot + ' - ' + data.qty + ' unit(s)');
      return;
    }
    clearInterval(pollTimer);
    $('dispenseBtn').disabled = false;
    if (state === 'dispensed') {
      const many = data.total > 1;
      setState('dispensed', many ? 'Done. Take all ' + data.total + ' medicines from the hatch.' : 'Done. Take your medicine from the hatch.',
        'Channel ' + data.slot + ' confirmed ' + (data.released || data.qty) + ' unit(s).');
      showMsg('Dispense complete.', 'ok');
    } else if (state === 'jam') {
      setState('jam', 'Dispense failed - ask staff for help.', data.detail || 'The servo board did not confirm the drop.');
      showMsg('The dispenser did not confirm the drop. Ask staff for help.', 'err');
    } else if (state === 'cancelled') {
      setState('cancelled', 'Stopped. All commands are cancelled.', '');
    }
  } catch (e) {
    // Keep polling; a short network error is not a dispense failure.
  }
}

function setState(kind, text, detail) {
  const dot = $('dot');
  dot.className = 'dot ' + (kind === 'pending' ? 'pending' : kind);
  $('stateText').textContent = text;
  $('stateDetail').textContent = detail || '';
}

function retake() {
  $('shot').style.display = 'none';
  $('cam').style.display = 'block';
  $('retakeBtn').disabled = true;
  clearMsg();
  $('captureBtn').disabled = stream === null;
}

function resetAll() {
  scanId = null;
  commandId = null;
  scanReadable = false;
  paidForScan = false;
  manualPaidScanId = null;
  manualPaidKey = '';
  const payInfo = $('payInfo');
  if (payInfo) payInfo.textContent = '';
  const mPayInfo = $('mPayInfo');
  if (mPayInfo) mPayInfo.textContent = '';
  $('customerOk').disabled = false;
  clearInterval(pollTimer);
  $('verify').style.display = 'none';
  $('empty').style.display = 'block';
  $('dispenseBtn').disabled = false;
  if (PAYMENT_ON) refreshManualBox();
  setState('idle', 'Idle. No dispense running.', '');
  clearMsg();
  retake();
}

let mScanId = null, mTimer = null;

function startManualPoll() {
  clearInterval(mTimer);
  mTimer = setInterval(async () => {
    if (!mScanId) return;
    try {
      const res = await fetch('api/status.php?scan_id=' + encodeURIComponent(mScanId));
      if (!res.ok) return;
      const data = await res.json();
      if (data.status === 'pending' || data.status === 'sent') {
        setState('pending', 'Dispensing from channel ' + data.slot, data.drug + ' - ' + data.qty + ' unit(s), by hand.');
        return;
      }
      clearInterval(mTimer);
      $('mBtn').disabled = PAYMENT_ON ? true : !$('mOk').checked;
      if (data.status === 'dispensed') {
        setState('dispensed', 'Done. Take the medicine from the hatch.', 'Channel ' + data.slot + ' confirmed ' + (data.released || data.qty) + ' unit(s).');
        $('mInfo').textContent = 'Done. Write the new stock in the admin dashboard.';
      } else if (data.status === 'jam') {
        setState('jam', 'Dispense failed - ask staff for help.', data.detail || 'The servo board did not confirm the drop.');
        $('mInfo').textContent = data.detail || 'The board did not confirm the drop.';
      } else if (data.status === 'cancelled') {
        setState('cancelled', 'Stopped. All commands are cancelled.', '');
        $('mInfo').textContent = 'Stopped.';
      }
    } catch (e) {
      // Keep polling; a short network error is not a dispense failure.
    }
  }, 1000);
}

async function manualDispense() {
  if (!$('mOk').checked) return;
  const drug = $('mDrug').value;
  const qty = parseInt($('mQty').value, 10) || 1;
  if (PAYMENT_ON && (manualPaidScanId === null || manualPaidKey !== drug + ':' + qty)) {
    $('mInfo').textContent = 'Pay first. Press "Pay now" above, then dispense.';
    return;
  }
  $('mBtn').disabled = true;
  $('mInfo').textContent = '';
  const drug = $('mDrug').value;
  const qty = parseInt($('mQty').value, 10) || 1;
  try {
    const res = await fetch('api/manual.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ scan_id: PAYMENT_ON ? manualPaidScanId : null, drug: drug, qty: qty, customer_confirmed: true })
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Dispense failed.');
    mScanId = data.scan_id;
    manualPaidScanId = null;
    manualPaidKey = '';
    $('mOk').checked = false;
    if (PAYMENT_ON) refreshManualBox();
    setState('pending', 'Dispensing from channel ' + data.slot, drug + ' - ' + qty + ' unit(s), by hand.');
    $('mInfo').textContent = 'Sent to channel ' + data.slot + '. Watch the status below.';
    startManualPoll();
  } catch (e) {
    $('mInfo').textContent = e.message;
    $('mBtn').disabled = false;
  }
}

async function takeover() {
  clearInterval(pollTimer);
  try {
    const res = await fetch('api/takeover.php', { method: 'POST' });
    const data = await res.json();
    setState('cancelled', 'STOPPED - kiosk locked for manual service.', 'Cancelled ' + (data.cancelled ? data.cancelled.length : 0) + ' command(s).');
    showMsg('The kiosk stopped. Take a new scan to start again.', 'info');
  } catch (e) {
    showMsg('Could not reach the kiosk server.', 'err');
  }
}

$('startBtn').addEventListener('click', startCamera);
$('captureBtn').addEventListener('click', capture);
$('retakeBtn').addEventListener('click', retake);
$('resetBtn').addEventListener('click', resetAll);
$('dispenseBtn').addEventListener('click', dispense);
$('takeoverBtn').addEventListener('click', takeover);
$('mOk').addEventListener('change', () => { if (PAYMENT_ON) { refreshManualBox(); } else { $('mBtn').disabled = !$('mOk').checked; } });
$('mBtn').addEventListener('click', manualDispense);
if (PAYMENT_ON) {
  if ($('payBtn')) $('payBtn').addEventListener('click', payForScan);
  if ($('gcashBtn')) $('gcashBtn').addEventListener('click', payGcashScan);
  if ($('mPayBtn')) $('mPayBtn').addEventListener('click', payManual);
  if ($('mGcashBtn')) $('mGcashBtn').addEventListener('click', () => payGcashManual($('mDrug').value, parseInt($('mQty').value, 10) || 1));
  ['mDrug', 'mQty'].forEach((id) => {
    ['change', 'input'].forEach((ev) => $(id).addEventListener(ev, () => {
      if (manualPaidKey !== '' && manualPaidKey !== manualKey()) {
        manualPaidScanId = null;
        manualPaidKey = '';
        $('mPayInfo').textContent = '';
      }
      refreshManualBox();
    }));
  });
  ['fDrug', 'fQty'].forEach((id) => {
    ['change', 'input'].forEach((ev) => $(id).addEventListener(ev, () => { paidForScan = false; paidResetScan(); }));
  });
  refreshManualBox();
}
$('fileInput').addEventListener('change', (e) => {
  const file = e.target.files[0];
  if (!file) return;
  $('shot').src = URL.createObjectURL(file);
  $('shot').style.display = 'block';
  $('cam').style.display = 'none';
  sendImage(file);
});
</script>
</body>
</html>
