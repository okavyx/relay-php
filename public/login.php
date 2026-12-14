<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';

sendSecurityHeaders();
header('Cache-Control: no-store');

$pdo = getDb();
pruneExpired($pdo);

// Already signed in? Go straight to app.
if (getOwnerSession($pdo) !== null) {
    header('Location: /', true, 302);
    exit;
}

$setupMode = !isPasswordSet();
if ($setupMode) {
    ensureSetupCode();
}

$error = '';
$returnTo = '/';
if (isset($_GET['return']) && is_string($_GET['return']) && str_starts_with($_GET['return'], '/') && !str_starts_with($_GET['return'], '//')) {
    $returnTo = $_GET['return'];
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    $ip = getClientIp();
    $lockMsg = checkAuthLockout($pdo, $ip);
    $submittedCsrf = (string) ($_POST['csrf_token'] ?? '');

    if ($lockMsg !== null) {
        $error = $lockMsg;
    } elseif (!verifyLoginCsrfToken($submittedCsrf)) {
        $error = 'Form session expired. Please try again.';
    } elseif ($setupMode) {
        $code = (string) ($_POST['setup_code'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');

        if (!verifySetupCode($code)) {
            recordAuthFailure($pdo, $ip);
            $error = 'Invalid setup code. Check data/setup-code.txt in your hosting file manager.';
        } elseif (strlen($password) < AUTH_MIN_PASSWORD_LEN) {
            $error = 'Use a password of at least ' . AUTH_MIN_PASSWORD_LEN . ' characters.';
        } elseif (!hash_equals($password, $confirm)) {
            $error = 'The two passwords do not match.';
        } elseif (!authSetPassword($password)) {
            $error = 'Could not save the password. Check that the data/ folder is writable.';
        } else {
            clearIpAuthFailures($pdo, $ip);
            createOwnerSession($pdo);
            header('Location: ' . $returnTo, true, 303);
            exit;
        }
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $hash = getPasswordHash();
        if ($hash !== null && password_verify($password, $hash)) {
            if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
                authSetPassword($password);
            }
            clearIpAuthFailures($pdo, $ip);
            createOwnerSession($pdo);
            header('Location: ' . $returnTo, true, 303);
            exit;
        }
        recordAuthFailure($pdo, $ip);
        $error = 'Wrong password.';
    }
}

$csrfToken = getLoginCsrfToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $setupMode ? 'Set up Relay' : 'Sign in — Relay' ?></title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
body{
  font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Inter,system-ui,sans-serif;
  background:#11141c;color:#e6eaf2;min-height:100vh;
  display:flex;align-items:center;justify-content:center;padding:24px;
}
.card{
  width:100%;max-width:420px;background:#1a1f2c;border:1px solid rgba(255,255,255,.1);
  border-radius:16px;padding:32px;box-shadow:0 20px 50px rgba(0,0,0,.45);
}
h1{font-size:1.5rem;margin-bottom:8px;letter-spacing:-.02em}
p.sub{color:#9ca3b5;font-size:.92rem;line-height:1.5;margin-bottom:22px}
code{background:rgba(255,255,255,.08);padding:2px 6px;border-radius:5px;font-size:.86em}
label{display:block;font-size:.85rem;color:#c7cddb;margin:14px 0 6px}
input[type=text],input[type=password]{
  width:100%;padding:11px 13px;border-radius:10px;border:1px solid rgba(255,255,255,.16);
  background:#10141f;color:#fff;font-size:.98rem;outline:none;
}
input:focus{border-color:#e5a93c}
.btn{
  width:100%;margin-top:20px;padding:12px 16px;border:none;border-radius:10px;
  background:#e5a93c;color:#11141c;font-weight:700;font-size:.98rem;cursor:pointer;
}
.btn:hover{filter:brightness(1.06)}
.err{
  background:rgba(239,68,68,.14);border:1px solid rgba(239,68,68,.38);color:#fecaca;
  padding:10px 12px;border-radius:10px;font-size:.88rem;margin-bottom:14px;
}
.back{display:block;text-align:center;margin-top:16px;color:#9ca3b5;font-size:.86rem;text-decoration:none}
.back:hover{color:#fff}
</style>
</head>
<body>
<div class="card">
  <h1>📲 <?= $setupMode ? 'Set up Relay' : 'Owner sign in' ?></h1>
  <?php if ($error !== ''): ?>
    <div class="err"><?= h($error) ?></div>
  <?php endif; ?>

  <?php if ($setupMode): ?>
    <p class="sub">
      No owner password has been set yet. Open <code>data/setup-code.txt</code> in your hosting file manager, paste the one-time setup code below, and choose a password.
    </p>
    <form method="post" action="/login.php">
      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
      <label for="setup_code">One-time setup code</label>
      <input type="text" id="setup_code" name="setup_code" required autocomplete="off" autofocus>
      <label for="password">New owner password (at least <?= AUTH_MIN_PASSWORD_LEN ?> characters)</label>
      <input type="password" id="password" name="password" required minlength="<?= AUTH_MIN_PASSWORD_LEN ?>" autocomplete="new-password">
      <label for="password_confirm">Confirm password</label>
      <input type="password" id="password_confirm" name="password_confirm" required minlength="<?= AUTH_MIN_PASSWORD_LEN ?>" autocomplete="new-password">
      <button type="submit" class="btn">Set password &amp; sign in</button>
    </form>
  <?php else: ?>
    <p class="sub">Sign in to create share sessions and manage your private text archive. Guests join with an 8-character PIN without signing in.</p>
    <form method="post" action="/login.php">
      <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
      <label for="password">Owner password</label>
      <input type="password" id="password" name="password" required autocomplete="current-password" autofocus>
      <button type="submit" class="btn">Sign in</button>
    </form>
  <?php endif; ?>
  <a class="back" href="/">← Back to PIN join</a>
</div>
</body>
</html>
