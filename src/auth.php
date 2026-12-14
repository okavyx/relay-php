<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';

function isPasswordSet(): bool
{
    return is_file(RELAY_PASSWORD_FILE) && trim((string) @file_get_contents(RELAY_PASSWORD_FILE)) !== '';
}

function getPasswordHash(): ?string
{
    if (!is_file(RELAY_PASSWORD_FILE)) {
        return null;
    }
    $hash = trim((string) @file_get_contents(RELAY_PASSWORD_FILE));
    return $hash !== '' ? $hash : null;
}

function ensureSetupCode(): string
{
    ensureDataDirs();
    if (is_file(RELAY_SETUP_CODE_FILE)) {
        $existing = trim((string) @file_get_contents(RELAY_SETUP_CODE_FILE));
        if ($existing !== '') {
            return $existing;
        }
    }
    $code = strtoupper(bin2hex(random_bytes(8)));
    file_put_contents(RELAY_SETUP_CODE_FILE, $code . "\n", LOCK_EX);
    @chmod(RELAY_SETUP_CODE_FILE, 0600);
    return $code;
}

function verifySetupCode(string $input): bool
{
    if (!is_file(RELAY_SETUP_CODE_FILE)) {
        return false;
    }
    $expected = trim((string) @file_get_contents(RELAY_SETUP_CODE_FILE));
    if ($expected === '') {
        return false;
    }
    return hash_equals(strtoupper($expected), strtoupper(trim($input)));
}

function authSetPassword(string $password): bool
{
    ensureDataDirs();
    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($hash === false) {
        return false;
    }
    $ok = file_put_contents(RELAY_PASSWORD_FILE, $hash . "\n", LOCK_EX) !== false;
    if ($ok) {
        @chmod(RELAY_PASSWORD_FILE, 0600);
        if (is_file(RELAY_SETUP_CODE_FILE)) {
            @unlink(RELAY_SETUP_CODE_FILE);
        }
    }
    return $ok;
}

function checkAuthLockout(PDO $pdo, string $ip): ?string
{
    $now = time();

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM relay_auth_lockouts WHERE ip = ? AND failed_at > ?');
    $stmt->execute([$ip, $now - AUTH_IP_LOCKOUT_SEC]);
    if ((int) $stmt->fetchColumn() >= AUTH_IP_MAX_ATTEMPTS) {
        return 'Too many failed attempts from this address. Try again in 15 minutes.';
    }

    $gStmt = $pdo->prepare('SELECT COUNT(*) FROM relay_auth_lockouts WHERE failed_at > ?');
    $gStmt->execute([$now - AUTH_GLOBAL_WINDOW_SEC]);
    if ((int) $gStmt->fetchColumn() >= AUTH_GLOBAL_MAX_ATTEMPTS) {
        return 'Sign-in is temporarily locked due to too many attempts. Try again later.';
    }

    return null;
}

function recordAuthFailure(PDO $pdo, string $ip): void
{
    $pdo->prepare('INSERT INTO relay_auth_lockouts (ip, failed_at) VALUES (?, ?)')
        ->execute([$ip, time()]);
}

function clearIpAuthFailures(PDO $pdo, string $ip): void
{
    $pdo->prepare('DELETE FROM relay_auth_lockouts WHERE ip = ?')->execute([$ip]);
}

function setOwnerCookie(string $sessionId, int $expiresAt): void
{
    setcookie(AUTH_COOKIE_NAME, $sessionId, [
        'expires' => $expiresAt,
        'path' => '/',
        'secure' => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clearOwnerCookie(): void
{
    setcookie(AUTH_COOKIE_NAME, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function createOwnerSession(PDO $pdo): array
{
    $id = bin2hex(random_bytes(24));
    $csrf = bin2hex(random_bytes(24));
    $now = time();
    $expiresAt = $now + AUTH_SESSION_MAX_SEC;

    $pdo->prepare('INSERT INTO relay_owner_sessions (id, csrf_token, created_at, last_seen_at, expires_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, $csrf, $now, $now, $expiresAt]);

    setOwnerCookie($id, $expiresAt);
    return ['id' => $id, 'csrf_token' => $csrf, 'expires_at' => $expiresAt];
}

function getOwnerSession(PDO $pdo): ?array
{
    $id = trim((string) ($_COOKIE[AUTH_COOKIE_NAME] ?? ''));
    if ($id === '' || !preg_match('/^[a-f0-9]{48}$/', $id)) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT id, csrf_token, created_at, last_seen_at, expires_at FROM relay_owner_sessions WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    $now = time();
    if ($now >= (int) $row['expires_at'] || ($now - (int) $row['last_seen_at']) >= AUTH_SESSION_IDLE_SEC) {
        $pdo->prepare('DELETE FROM relay_owner_sessions WHERE id = ?')->execute([$id]);
        clearOwnerCookie();
        return null;
    }

    // Slide idle timer
    $pdo->prepare('UPDATE relay_owner_sessions SET last_seen_at = ? WHERE id = ?')->execute([$now, $id]);
    return $row;
}

function destroyOwnerSession(PDO $pdo): void
{
    $id = trim((string) ($_COOKIE[AUTH_COOKIE_NAME] ?? ''));
    if ($id !== '' && preg_match('/^[a-f0-9]{48}$/', $id)) {
        $pdo->prepare('DELETE FROM relay_owner_sessions WHERE id = ?')->execute([$id]);
    }
    clearOwnerCookie();
}

function requireOwnerAuth(PDO $pdo): array
{
    $owner = getOwnerSession($pdo);
    if (!$owner) {
        jsonResponse(['error' => 'Authentication required'], 401);
    }
    return $owner;
}

function requireAjaxCsrf(): void
{
    // Same-origin AJAX CSRF protection: browsers forbid cross-origin custom headers without CORS preflight.
    $xrw = getRequestHeader('X-Requested-With');
    if (strcasecmp($xrw, 'XMLHttpRequest') !== 0) {
        jsonResponse(['error' => 'CSRF check failed'], 403);
    }

    // Also verify Origin header if present matches Host
    $origin = getRequestHeader('Origin');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($origin !== '' && $host !== '') {
        $originHost = parse_url($origin, PHP_URL_HOST);
        $originPort = parse_url($origin, PHP_URL_PORT);
        $expectedHost = explode(':', $host)[0];
        $expectedPort = str_contains($host, ':') ? (int) explode(':', $host)[1] : null;
        if (!is_string($originHost) || strcasecmp($originHost, $expectedHost) !== 0 || ($expectedPort !== null && $originPort !== null && $originPort !== $expectedPort)) {
            jsonResponse(['error' => 'Origin mismatch'], 403);
        }
    }
}

// Form CSRF token for login.php (stored in a short-lived HttpOnly cookie)
function getLoginCsrfToken(): string
{
    $existing = trim((string) ($_COOKIE['relay_login_csrf'] ?? ''));
    if (preg_match('/^[a-f0-9]{48}$/', $existing)) {
        return $existing;
    }
    $token = bin2hex(random_bytes(24));
    setcookie('relay_login_csrf', $token, [
        'expires' => time() + 3600,
        'path' => '/',
        'secure' => isHttpsRequest(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    return $token;
}

function verifyLoginCsrfToken(string $submitted): bool
{
    $cookie = trim((string) ($_COOKIE['relay_login_csrf'] ?? ''));
    if ($cookie === '' || $submitted === '') {
        return false;
    }
    return hash_equals($cookie, $submitted);
}
