<?php
/*
 * auth.php - shared login for all pages in /Pgm
 *
 * Use it by putting this as the first line of any page that needs a login:
 *
 *     require __DIR__ . '/auth.php';
 *
 * If the visitor isn't logged in, they get the login form and the page
 * stops there. Once logged in, the page runs normally.
 *
 * Helpers you can use in a page:
 *     auth_logout_link()   -> '<a href="?logout=1">Log out</a>'
 *     auth_user_ip()       -> visitor's IP (for logs)
 *
 * NOT for pages called by the app (e.g. a future upload.php) - those
 * use a token instead of a browser login.
 */

// ---- Settings ----------------------------------------------------------

// Password hash. Leave empty the first time: the login page then shows a
// form that makes a hash for you to paste in here.
$AUTH_PASSWORD_HASH = '';

$AUTH_SESSION_HOURS = 12;          // logged out after this long without activity
$AUTH_MAX_FAILS     = 10;          // wrong passwords from one IP ...
$AUTH_LOCK_MINUTES  = 15;          // ... locks that IP for this long
$AUTH_DATA_DIR      = __DIR__ . '/../PgmData';   // for the failed-login record

// ------------------------------------------------------------------------

function auth_user_ip() {
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function auth_logout_link($text = 'Log out') {
    return '<a href="?logout=1">' . htmlspecialchars($text) . '</a>';
}

function auth_self_url() {
    // Current page without query string (drops ?logout etc.)
    return strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
}

// Failed-login bookkeeping, stored in a small JSON file per IP
function auth_fail_file() {
    global $AUTH_DATA_DIR;
    return $AUTH_DATA_DIR . '/auth-fails.json';
}
function auth_fails_load() {
    $f = auth_fail_file();
    $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($d) ? $d : [];
}
function auth_fails_save($d) {
    // drop entries older than a day
    foreach ($d as $ip => $e) if (($e['last'] ?? 0) < time() - 86400) unset($d[$ip]);
    @file_put_contents(auth_fail_file(), json_encode($d), LOCK_EX);
}

function auth_page($title, $body) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    ?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= htmlspecialchars($title) ?></title>
<style>
  body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0e1116;color:#e6e9ee;font:15px/1.4 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
  form,.box{background:#171b22;padding:24px;border-radius:14px;display:grid;gap:10px;width:300px}
  input,button,textarea{font:inherit;padding:10px;border-radius:9px;border:1px solid #262c36;background:#0f1319;color:inherit}
  textarea{font:12px ui-monospace,monospace;height:70px;resize:none}
  button{background:#4fd1a5;color:#05130e;font-weight:700;border:0;cursor:pointer}
  .e{color:#ff6b6b;font-size:13px} .d{color:#8a93a2;font-size:13px}
  code{background:#0f1319;padding:1px 5px;border-radius:4px}
</style></head><body><?= $body ?></body></html><?php
    exit;
}

// ---- Session -----------------------------------------------------------

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
      || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('pgm_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $https,
    'httponly' => true,
    'samesite' => 'Lax',
]);
if (session_status() !== PHP_SESSION_ACTIVE) session_start();

// Logout
if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . auth_self_url());
    exit;
}

// Not configured yet: offer to make a hash (nothing is saved by this page)
if ($AUTH_PASSWORD_HASH === '') {
    $out = '';
    if (isset($_POST['newpass']) && strlen((string)$_POST['newpass']) >= 8) {
        $hash = password_hash((string)$_POST['newpass'], PASSWORD_DEFAULT);
        $out = '<div class="d">Paste this line into <code>auth.php</code>, replacing the empty one:</div>'
             . '<textarea readonly onclick="this.select()">$AUTH_PASSWORD_HASH = \'' . htmlspecialchars($hash) . '\';</textarea>'
             . '<div class="d">Then upload auth.php again and reload this page.</div>';
    } elseif (isset($_POST['newpass'])) {
        $out = '<div class="e">Use at least 8 characters.</div>';
    }
    auth_page('Set up login',
        '<form method="post"><b>Set up login</b>'
      . '<div class="d">No password is set yet, so all pages are locked. Choose a password to make a hash:</div>'
      . '<input type="password" name="newpass" placeholder="New password (min. 8 characters)" autofocus>'
      . '<button>Make hash</button>' . $out . '</form>');
}

// Already logged in and not idle too long?
$now = time();
if (!empty($_SESSION['auth_ok'])) {
    if ($now - ($_SESSION['auth_seen'] ?? 0) < $AUTH_SESSION_HOURS * 3600) {
        $_SESSION['auth_seen'] = $now;
        return;                          // OK - continue with the page
    }
    $_SESSION = [];                      // expired
}

// ---- Login form ---------------------------------------------------------

$ip    = auth_user_ip();
$fails = auth_fails_load();
$entry = $fails[$ip] ?? ['n' => 0, 'last' => 0];
$lockedFor = ($entry['n'] >= $AUTH_MAX_FAILS) ? ($entry['last'] + $AUTH_LOCK_MINUTES * 60 - $now) : 0;
$msg = '';

if ($lockedFor > 0) {
    $msg = 'Too many wrong passwords. Try again in ' . ceil($lockedFor / 60) . ' min.';
} elseif (isset($_POST['password'])) {
    if (password_verify((string)$_POST['password'], $AUTH_PASSWORD_HASH)) {
        unset($fails[$ip]);
        auth_fails_save($fails);
        session_regenerate_id(true);
        $_SESSION['auth_ok'] = true;
        $_SESSION['auth_seen'] = $now;
        header('Location: ' . auth_self_url());   // reload as GET
        exit;
    }
    if ($entry['n'] >= $AUTH_MAX_FAILS) $entry['n'] = 0;   // lock expired: start over
    $entry['n']++;
    $entry['last'] = $now;
    $fails[$ip] = $entry;
    auth_fails_save($fails);
    sleep(1);                                              // slow down guessing
    $msg = $entry['n'] >= $AUTH_MAX_FAILS
        ? 'Too many wrong passwords. Try again in ' . $AUTH_LOCK_MINUTES . ' min.'
        : 'Wrong password';
}

auth_page('Log in',
    '<form method="post"><b>Log in</b>'
  . '<input type="password" name="password" placeholder="Password" autofocus autocomplete="current-password">'
  . ($msg ? '<div class="e">' . htmlspecialchars($msg) . '</div>' : '')
  . '<button>Log in</button></form>');
