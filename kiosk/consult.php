<?php
declare(strict_types=1);

require __DIR__ . '/lib/ai.php';

require_login_page();

$me = (string)current_member();
$symptoms = '';
$result = null;
$error = '';
$ready = ai_ready();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $symptoms = trim((string)($_POST['symptoms'] ?? ''));

    if (mb_strlen($symptoms) < 5) {
        $error = 'Write your symptoms in a few words.';
    } elseif (mb_strlen($symptoms) > 500) {
        $error = 'Use 500 letters or fewer.';
    } elseif (!$ready) {
        $error = 'The AI is not set up yet. Ask the admin to add the key.';
    } else {
        try {
            $result = ai_advice($symptoms);
            $settings = ai_settings();
            save_consult($me, $symptoms, $result, $settings['model']);
            audit('ai_consult', ['member' => $me, 'medicine' => $result['medicine'], 'urgent' => $result['urgent']]);
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
    }
}

$history = consults_for($me, 5);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MedScan Kiosk - Ask about your illness</title>
<style>
  :root { --ink:#0f2b2f; --teal:#0f766e; --line:#d7e3e2; --warn:#b42318; --ok:#067647; }
  * { box-sizing: border-box; }
  body { margin:0; font-family: system-ui, "Segoe UI", sans-serif; background:#eef5f4; color:var(--ink); }
  header { display:flex; align-items:center; justify-content:space-between; gap:1rem;
           padding:1rem 1.5rem; background:var(--teal); color:#fff; }
  header h1 { font-size:1.1rem; margin:0; }
  header .who { font-size:.85rem; display:flex; gap:.9rem; align-items:center; }
  header a { color:#fff; }
  main { max-width:760px; margin:1.5rem auto; padding:0 1rem; display:grid; gap:1.2rem; }
  .card { background:#fff; border:1px solid var(--line); border-radius:14px; padding:1.2rem 1.3rem; }
  .card h2 { margin:0 0 .8rem; font-size:1rem; text-transform:uppercase; letter-spacing:.08em; color:#3d5c5a; }
  textarea { width:100%; min-height:110px; padding:.6rem .7rem; font:inherit; border:1px solid var(--line);
             border-radius:8px; resize:vertical; }
  button { font:inherit; cursor:pointer; border:0; border-radius:8px; padding:.65rem 1.1rem;
           background:var(--teal); color:#fff; margin-top:.7rem; }
  .note { border-radius:10px; padding:.75rem .9rem; font-size:.92rem; margin:0 0 .9rem; }
  .note.ok { background:#ecfdf3; color:var(--ok); }
  .note.err { background:#fef3f2; color:var(--warn); }
  .note.warn { background:#fffaeb; color:#8a5a00; }
  .muted { color:#5d7a78; font-size:.82rem; }
  .drug { font-size:1.25rem; font-weight:700; margin:.2rem 0 .5rem; }
  table { width:100%; border-collapse:collapse; font-size:.88rem; }
  th, td { text-align:left; padding:.45rem .35rem; border-bottom:1px solid var(--line); vertical-align:top; }
  th { color:#3d5c5a; font-weight:600; }
  .tag { font-size:.75rem; padding:.15rem .5rem; border-radius:999px; background:#f1f7f6; border:1px solid var(--line); }
  .tag.warn { background:#fef3f2; color:var(--warn); border-color:#fecdca; font-weight:600; }
</style>
</head>
<body>
<header>
  <h1>Ask about your illness</h1>
  <div class="who">
    <span>Member: <?= htmlspecialchars($me) ?></span>
    <a href="<?= is_admin() ? 'admin.php' : 'index.php' ?>">Back to kiosk</a>
    <a href="login.php?logout=1">Log out</a>
  </div>
</header>

<main>
  <?php if (!$ready): ?>
  <div class="note warn">
    The AI is not set up yet. An admin must add the key and the model name in the <b>AI consult</b> box on the admin dashboard.
  </div>
  <?php endif; ?>

  <section class="card">
    <h2>What is wrong?</h2>
    <form method="post" action="consult.php">
      <label for="symptoms" class="muted">Write your symptoms in your own words. For example: "Sore throat and mild fever since yesterday."</label>
      <textarea id="symptoms" name="symptoms" maxlength="500" required placeholder="Sore throat, runny nose, mild fever..."><?= htmlspecialchars($symptoms) ?></textarea>
      <button type="submit" <?= $ready ? '' : 'disabled' ?>>Ask the AI</button>
    </form>
    <p class="muted" style="margin:.8rem 0 0">
      Use this only for minor illnesses. It is not a diagnosis. For a baby under 2 years, a pregnant person,
      trouble breathing, chest pain or severe bleeding, go to a doctor or a pharmacist.
    </p>
  </section>

  <?php if ($error !== ''): ?>
  <div class="note err"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>

  <?php if ($result !== null): ?>
  <section class="card">
    <h2>What the AI says</h2>
    <?php if ($result['urgent']): ?>
      <div class="note err"><b>See a doctor or a pharmacist now.</b> These symptoms may be serious.</div>
    <?php elseif ($result['medicine'] !== null): ?>
      <div class="note ok">The kiosk can give you this medicine:</div>
      <div class="drug"><?= htmlspecialchars($result['medicine']) ?> (channel <?= (int)cfg()['slots'][$result['medicine']] ?>)</div>
    <?php else: ?>
      <div class="note warn">No medicine on this kiosk matches. Please ask the pharmacist.</div>
    <?php endif; ?>

    <p><?= nl2br(htmlspecialchars($result['advice'])) ?></p>
    <?php if ($result['note'] !== ''): ?>
      <p class="muted"><?= htmlspecialchars($result['note']) ?></p>
    <?php endif; ?>
    <p class="muted">This is not a diagnosis. If the problem gets worse, go to a doctor.</p>
    <p class="muted" style="margin-bottom:0">To get the medicine, use the scan flow on the <a href="index.php">kiosk page</a>.</p>
  </section>
  <?php endif; ?>

  <?php if ($history !== []): ?>
  <section class="card">
    <h2>Your last questions</h2>
    <table>
      <thead><tr><th>Time (UTC)</th><th>Symptoms</th><th>Answer</th></tr></thead>
      <tbody>
      <?php foreach ($history as $row): ?>
        <tr>
          <td><?= htmlspecialchars((string)$row['ts']) ?></td>
          <td><?= htmlspecialchars(mb_substr((string)$row['symptoms'], 0, 60)) ?></td>
          <td>
            <?php if ((int)$row['urgent'] === 1): ?>
              <span class="tag warn">See a doctor</span>
            <?php else: ?>
              <?= htmlspecialchars((string)($row['medicine'] ?? 'No match')) ?>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <?php endif; ?>
</main>
</body>
</html>
