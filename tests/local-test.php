<?php
declare(strict_types=1);

// Self-contained integration test suite for relay-php.
// Uses an isolated temporary data directory and never touches ./data.

$tmpDir = sys_get_temp_dir() . '/relay-php-test-' . bin2hex(random_bytes(6));
mkdir($tmpDir, 0750, true);
putenv('RELAY_DATA_DIR=' . $tmpDir);

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/archive.php';
require_once __DIR__ . '/../src/sessions.php';
require_once __DIR__ . '/../src/share.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "✔ {$name}\n";
    } else {
        $failed++;
        echo "✖ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir . '/' . $item;
        is_dir($p) ? rrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

try {
    $pdo = getDb();

    // 1. Setup code & password lifecycle
    check('password initially unset', !isPasswordSet());
    $code = ensureSetupCode();
    check('setup code generated and persisted', strlen($code) === 16 && is_file(RELAY_SETUP_CODE_FILE));
    check('wrong setup code rejected', !verifySetupCode('WRONGCODE1234567'));
    check('correct setup code accepted (case-insensitive)', verifySetupCode(strtolower($code)));
    check('setting owner password succeeds', authSetPassword('correct-horse-battery-staple'));
    check('password file now exists', isPasswordSet());
    check('setup code deleted after password set', !is_file(RELAY_SETUP_CODE_FILE));
    $hash = getPasswordHash();
    check('password verifies against stored hash', $hash !== null && password_verify('correct-horse-battery-staple', $hash));

    // 2. Auth lockout after 5 failures
    $testIp = '203.0.113.42';
    check('no lockout initially', checkAuthLockout($pdo, $testIp) === null);
    for ($i = 0; $i < 5; $i++) {
        recordAuthFailure($pdo, $testIp);
    }
    check('IP locked out after 5 failed attempts', checkAuthLockout($pdo, $testIp) !== null);
    clearIpAuthFailures($pdo, $testIp);
    check('lockout cleared after reset', checkAuthLockout($pdo, $testIp) === null);

    // 3. Session creation, touch, and snippet/burn/archive invariants
    $now = nowMs();
    $sid = generateId();
    $pin = generatePin();
    $tok = generateToken();
    check('PIN is 8 lowercase alphanumeric chars', (bool) preg_match('/^[a-z0-9]{8}$/', $pin));

    $pdo->prepare('INSERT INTO relay_sessions (id, pin, token, created_at, expires_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$sid, $pin, $tok, $now, $now + RELAY_SESSION_TTL_MS]);

    // Insert 3 snippets: plain text, password, and burn-after-reading
    $snTextId = generateId();
    $snPassId = generateId();
    $snBurnId = generateId();

    $ins = $pdo->prepare('
        INSERT INTO relay_snippets (id, session_id, text, type, sender, burn, burned_at, orig_length, send_hidden, created_at)
        VALUES (?, ?, ?, ?, ?, ?, NULL, ?, 0, ?)
    ');
    $ins->execute([$snTextId, $sid, 'Hello from owner', 'text', 'owner', 0, 16, $now]);
    $ins->execute([$snPassId, $sid, 's3cr3t-pw', 'password', 'owner', 0, 9, $now + 1]);
    $ins->execute([$snBurnId, $sid, 'one-time-secret', 'password', 'owner', 1, 15, $now + 2]);

    // Verify snippetForClient hides burn text
    $burnRow = $pdo->query("SELECT * FROM relay_snippets WHERE id = '{$snBurnId}'")->fetch();
    $burnClient = snippetForClient($burnRow);
    check('burn snippet omits text in poll response', !array_key_exists('text', $burnClient));
    check('burn snippet reports original length', $burnClient['length'] === 15 && $burnClient['burn'] === true);

    // Verify archive policy: backfill excludes password and burn snippets
    $sessionRow = $pdo->query("SELECT * FROM relay_sessions WHERE id = '{$sid}'")->fetch();
    $archiveId = ensureArchive($pdo, $sessionRow, 'Client debug', true);
    $arcRows = $pdo->query("SELECT id, text, type FROM relay_archive_snippets WHERE archive_id = '{$archiveId}'")->fetchAll();
    check('archive backfill saves plain text only', count($arcRows) === 1 && $arcRows[0]['id'] === $snTextId);
    check('isArchivableSnippet rejects passwords', !isArchivableSnippet(['type' => 'password', 'burn' => 0]));
    check('isArchivableSnippet rejects burn snippets', !isArchivableSnippet(['type' => 'text', 'burn' => 1]));
    check('isArchivableSnippet allows plain text', isArchivableSnippet(['type' => 'text', 'burn' => 0]));

    // 4. Filename & MIME sanitization
    check('filename traversal sanitized', sanitizeFilename('../../evil<script>.php') === 'evil_script_.php');
    check('HTML MIME coerced to octet-stream', sanitizeMimeType('text/html; charset=utf-8') === 'application/octet-stream');
    check('SVG MIME coerced to octet-stream', sanitizeMimeType('image/svg+xml') === 'application/octet-stream');
    check('PNG MIME preserved', sanitizeMimeType('image/png') === 'image/png');

    // 5. Lazy expiry pruning deletes expired session, seals archive, and unlinks disk file
    $diskFile = bin2hex(random_bytes(8)) . '.bin';
    file_put_contents(RELAY_FILES_DIR . '/' . $diskFile, 'test file bytes');
    $pdo->prepare('INSERT INTO relay_files (id, session_id, name, size, mime_type, disk_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([generateId(), $sid, 'note.txt', 15, 'text/plain', $diskFile, $now]);

    // Force-expire session and prune
    $pdo->prepare('UPDATE relay_sessions SET expires_at = ? WHERE id = ?')->execute([$now - 1000, $sid]);
    pruneExpired($pdo);

    $stillThere = (int) $pdo->query("SELECT COUNT(*) FROM relay_sessions WHERE id = '{$sid}'")->fetchColumn();
    $endedAt = $pdo->query("SELECT ended_at FROM relay_archives WHERE id = '{$archiveId}'")->fetchColumn();
    check('expired session removed by lazy prune', $stillThere === 0);
    check('expired session file unlinked from disk', !is_file(RELAY_FILES_DIR . '/' . $diskFile));
    check('archive sealed when session expires', $endedAt !== null && (int) $endedAt > 0);
} finally {
    rrmdir($tmpDir);
}

echo "\nResults: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
