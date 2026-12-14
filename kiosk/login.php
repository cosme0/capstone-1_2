<?php
declare(strict_types=1);

require __DIR__ . '/lib/auth.php';

// Members only: a plain link on the page can also log out.
if (isset($_GET['logout'])) {
    $who = current_member();
    logout_member();
    if ($who !== null) {
        audit('logout', ['member' => $who]);
    }
    header('Location: login.php');
    exit;
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $user = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($user !== '' && check_login($user, $password)) {
        login_member($user);
        audit('login', ['member' => $user]);
        header('Location: ' . (member_role($user) === 'admin' ? 'admin.php' : 'index.php'));
        exit;
    }

    audit('login_failed', ['member' => $user]);
    $error = 'Wrong user name or password.';
}

if (current_member() !== null) {
    $user = (string)current_member();
    header('Location: ' . (member_role($user) === 'admin' ? 'admin.php' : 'index.php'));
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MedScan Kiosk - Log in</title>
<style>
  :root { --ink:#0f2b2f; --teal:#0f766e; --line:#d7e3e2; --warn:#b42318; }
  * { box-sizing: border-box; }
  body { margin:0; min-height:100vh; display:grid; place-items:center; padding:1.5rem;
         font-family: system-ui, "Segoe UI", sans-serif; background:#eef5f4; color:var(--ink); }
  .card { background:#fff; border:1px solid var(--line); border-radius:14px; padding:1.6rem;
          width:100%; max-width:360px; }
  h1 { font-size:1.05rem; margin:0 0 .2rem; }
  p.muted { color:#5d7a78; font-size:.85rem; margin:0 0 1.1rem; }
  label { display:block; font-size:.85rem; color:#3d5c5a; margin:.7rem 0; }
  input { display:block; width:100%; margin-top:.3rem; padding:.6rem .7rem;
          border:1px solid var(--line); border-radius:8px; font:inherit; }
  button { width:100%; margin-top:1rem; padding:.75rem 1rem; font:inherit; cursor:pointer;
           border:0; border-radius:10px; background:var(--teal); color:#fff; }
  .err { background:#fef3f2; color:var(--warn); border-radius:8px; padding:.6rem .8rem;
         font-size:.88rem; margin-top:.9rem; }
  .pw { position:relative; display:block; }
  .pw input { padding-right:2.6rem; }
  .pw .eye { position:absolute; right:.3rem; top:50%; transform:translateY(-50%); width:auto;
             margin:0; padding:.3rem; background:none; color:#5d7a78; border:0; line-height:0; }
  .pw .eye .off { display:none; }
  .pw .eye.shown .on { display:none; }
  .pw .eye.shown .off { display:inline; }
</style>
</head>
<body>
<form class="card" method="post" action="login.php">
  <h1>MedScan Kiosk</h1>
  <p class="muted">Members only. Log in to use the dispenser.</p>

  <label>User name
    <input name="username" autocomplete="username" autofocus required>
  </label>
  <label>Password
    <span class="pw">
      <input id="pw_login" name="password" type="password" autocomplete="current-password" required>
      <button type="button" class="eye" onclick="togglePw('pw_login', this)" aria-label="Show password" title="Show password">
        <svg class="on" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>
        <svg class="off" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/><path d="M3 3l18 18"/></svg>
      </button>
    </span>
  </label>

  <button type="submit">Log in</button>
  <?php if ($error !== ''): ?>
    <div class="err"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>
</form>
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
