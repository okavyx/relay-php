<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/sessions.php';
require_once __DIR__ . '/archive.php';

function requireShareSession(PDO $pdo, string $sessionId): array
{
    $token = getRequestHeader('X-Share-Token');
    $stmt = $pdo->prepare('SELECT * FROM relay_sessions WHERE id = ?');
    $stmt->execute([$sessionId]);
    $session = $stmt->fetch();

    if (!$session) {
        jsonResponse(['error' => 'Session not found'], 404);
    }
    if (nowMs() > (int) $session['expires_at']) {
        jsonResponse(['error' => 'Session expired'], 410);
    }
    if ($token === '' || !hash_equals((string) $session['token'], $token)) {
        jsonResponse(['error' => 'Invalid token'], 403);
    }
    return $session;
}

function snippetForClient(array $row): array
{
    $base = [
        'id' => $row['id'],
        'type' => normaliseSnippetType($row['type'] ?? 'text'),
        'createdAt' => (int) $row['created_at'],
        'from' => (string) $row['sender'],
        'sendHidden' => (bool) $row['send_hidden'],
    ];

    if (empty($row['burn'])) {
        $base['text'] = (string) ($row['text'] ?? '');
        return $base;
    }

    $burnedAt = $row['burned_at'] !== null ? (int) $row['burned_at'] : null;
    $base['burn'] = true;
    $base['burnedAt'] = $burnedAt;
    $base['length'] = $burnedAt !== null ? 0 : (int) $row['orig_length'];
    return $base;
}

function currentSenderRole(PDO $pdo): string
{
    return getOwnerSession($pdo) !== null ? 'owner' : 'guest';
}

function handleJoin(PDO $pdo): never
{
    $ip = getClientIp();
    $now = nowMs();

    $cStmt = $pdo->prepare('SELECT COUNT(*) FROM relay_pin_attempts WHERE ip = ? AND ts > ?');
    $cStmt->execute([$ip, $now - RELAY_PIN_WINDOW_MS]);
    if ((int) $cStmt->fetchColumn() >= RELAY_PIN_MAX_ATTEMPTS) {
        jsonResponse(['error' => 'Too many attempts. Wait a minute.'], 429);
    }

    $pdo->prepare('INSERT INTO relay_pin_attempts (ip, ts) VALUES (?, ?)')->execute([$ip, $now]);

    $body = readJsonBody();
    $pin = $body['pin'] ?? null;
    if (!is_string($pin) || trim($pin) === '') {
        jsonResponse(['error' => 'PIN required'], 400);
    }
    $pin = strtolower(trim($pin));

    $stmt = $pdo->prepare('SELECT id, pin, token, expires_at FROM relay_sessions WHERE expires_at > ?');
    $stmt->execute([$now]);

    foreach ($stmt->fetchAll() as $s) {
        if (hash_equals((string) $s['pin'], $pin)) {
            jsonResponse([
                'sessionId' => $s['id'],
                'token' => $s['token'],
                'expiresAt' => (int) $s['expires_at'],
            ]);
        }
    }

    jsonResponse(['error' => 'Invalid PIN'], 404);
}

function handleGetShare(PDO $pdo, string $sessionId): never
{
    $session = requireShareSession($pdo, $sessionId);

    $snStmt = $pdo->prepare('SELECT * FROM relay_snippets WHERE session_id = ? ORDER BY created_at ASC');
    $snStmt->execute([$sessionId]);
    $snippets = array_map('snippetForClient', $snStmt->fetchAll());

    $fStmt = $pdo->prepare('SELECT id, name, size, mime_type FROM relay_files WHERE session_id = ? ORDER BY created_at ASC');
    $fStmt->execute([$sessionId]);
    $files = array_map(static function (array $f): array {
        return [
            'id' => $f['id'],
            'name' => $f['name'],
            'size' => (int) $f['size'],
            'mimeType' => $f['mime_type'],
        ];
    }, $fStmt->fetchAll());

    jsonResponse([
        'sessionId' => $session['id'],
        'pin' => $session['pin'],
        'expiresAt' => (int) $session['expires_at'],
        'snippets' => $snippets,
        'files' => $files,
    ]);
}

function handleAddSnippet(PDO $pdo, string $sessionId): never
{
    $session = requireShareSession($pdo, $sessionId);

    $cStmt = $pdo->prepare('SELECT COUNT(*) FROM relay_snippets WHERE session_id = ?');
    $cStmt->execute([$sessionId]);
    if ((int) $cStmt->fetchColumn() >= RELAY_MAX_SNIPPETS) {
        jsonResponse(['error' => 'Max ' . RELAY_MAX_SNIPPETS . ' snippets'], 400);
    }

    $body = readJsonBody();
    $text = trim((string) ($body['text'] ?? ''));
    if ($text === '') {
        jsonResponse(['error' => 'Text required'], 400);
    }
    if (strlen($text) > RELAY_MAX_SNIPPET_BYTES) {
        jsonResponse(['error' => 'Snippet too large (max 100KB)'], 400);
    }

    $type = normaliseSnippetType($body['type'] ?? 'text');
    if ($type === 'password' && strlen($text) > RELAY_MAX_PASSWORD_BYTES) {
        jsonResponse(['error' => 'Password too long'], 400);
    }

    $burn = ($body['burn'] ?? false) === true;
    $sendHidden = ($body['sendHidden'] ?? false) === true;
    $sender = currentSenderRole($pdo);
    $now = nowMs();
    $id = generateId();

    $row = [
        'id' => $id,
        'session_id' => $sessionId,
        'text' => $text,
        'type' => $type,
        'sender' => $sender,
        'burn' => $burn ? 1 : 0,
        'burned_at' => null,
        'orig_length' => mb_strlen($text, 'UTF-8'),
        'send_hidden' => $sendHidden ? 1 : 0,
        'created_at' => $now,
    ];

    $pdo->prepare('
        INSERT INTO relay_snippets (id, session_id, text, type, sender, burn, burned_at, orig_length, send_hidden, created_at)
        VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, ?)
    ')->execute([
        $row['id'],
        $row['session_id'],
        $row['text'],
        $row['type'],
        $row['sender'],
        $row['burn'],
        $row['orig_length'],
        $row['send_hidden'],
        $row['created_at'],
    ]);

    $expiresAt = touchSession($pdo, $sessionId, (int) $session['expires_at']);
    archiveSnippetIfEnabled($pdo, $session, $row);

    $client = snippetForClient($row);
    $client['expiresAt'] = $expiresAt;
    jsonResponse($client);
}

function handleReceiveBurn(PDO $pdo, string $sessionId, string $snippetId): never
{
    $session = requireShareSession($pdo, $sessionId);
    $viewer = currentSenderRole($pdo);
    $now = nowMs();

    // Atomic SQLite write lock prevents two simultaneous receives from both reading the text.
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $stmt = $pdo->prepare('SELECT * FROM relay_snippets WHERE id = ? AND session_id = ?');
        $stmt->execute([$snippetId, $sessionId]);
        $sn = $stmt->fetch();

        if (!$sn) {
            $pdo->exec('ROLLBACK');
            jsonResponse(['error' => 'Snippet not found'], 404);
        }
        if (empty($sn['burn'])) {
            $pdo->exec('ROLLBACK');
            jsonResponse(['error' => 'Not a burn-after-reading snippet'], 400);
        }
        if ($sn['burned_at'] !== null) {
            $pdo->exec('ROLLBACK');
            jsonResponse(['error' => 'Already received and destroyed'], 410);
        }
        if ($viewer === (string) $sn['sender']) {
            $pdo->exec('ROLLBACK');
            jsonResponse(['error' => 'You sent this one; the other side receives it'], 403);
        }

        $text = (string) $sn['text'];
        $pdo->prepare('UPDATE relay_snippets SET text = NULL, burned_at = ? WHERE id = ? AND session_id = ?')
            ->execute([$now, $snippetId, $sessionId]);

        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->exec('ROLLBACK');
        }
        throw $e;
    }

    touchSession($pdo, $sessionId, (int) $session['expires_at']);
    jsonResponse([
        'id' => $sn['id'],
        'type' => normaliseSnippetType($sn['type'] ?? 'text'),
        'text' => $text,
        'burnedAt' => $now,
    ]);
}

function handleDeleteSnippet(PDO $pdo, string $sessionId, string $snippetId): never
{
    $session = requireShareSession($pdo, $sessionId);

    $stmt = $pdo->prepare('DELETE FROM relay_snippets WHERE id = ? AND session_id = ?');
    $stmt->execute([$snippetId, $sessionId]);
    if ($stmt->rowCount() === 0) {
        jsonResponse(['error' => 'Snippet not found'], 404);
    }

    $expiresAt = touchSession($pdo, $sessionId, (int) $session['expires_at']);
    jsonResponse(['ok' => true, 'expiresAt' => $expiresAt]);
}

function handleUploadFile(PDO $pdo, string $sessionId): never
{
    $session = requireShareSession($pdo, $sessionId);

    $cStmt = $pdo->prepare('SELECT COUNT(*) AS cnt, COALESCE(SUM(size), 0) AS total_size FROM relay_files WHERE session_id = ?');
    $cStmt->execute([$sessionId]);
    $agg = $cStmt->fetch();

    if ((int) $agg['cnt'] >= RELAY_MAX_FILES) {
        jsonResponse(['error' => 'Max ' . RELAY_MAX_FILES . ' files'], 400);
    }
    if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
        jsonResponse(['error' => 'File required'], 400);
    }

    $upload = $_FILES['file'];
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        jsonResponse(['error' => 'File upload failed'], 400);
    }

    $size = (int) ($upload['size'] ?? 0);
    if ($size <= 0 || $size > RELAY_MAX_FILE_BYTES) {
        jsonResponse(['error' => 'File exceeds maximum size (50MB)'], 400);
    }
    if (((int) $agg['total_size'] + $size) > RELAY_MAX_TOTAL_FILE_BYTES) {
        jsonResponse(['error' => 'Total file storage limit exceeded (50MB)'], 400);
    }

    $tmpPath = (string) ($upload['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_file($tmpPath)) {
        jsonResponse(['error' => 'Uploaded file missing'], 400);
    }

    $safeName = sanitizeFilename((string) ($upload['name'] ?? 'file'));

    // Detect MIME from actual file bytes when fileinfo is available, then filter dangerous types
    $detectedMime = (string) ($upload['type'] ?? 'application/octet-stream');
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $sniffed = finfo_file($finfo, $tmpPath);
            finfo_close($finfo);
            if (is_string($sniffed) && $sniffed !== '') {
                $detectedMime = $sniffed;
            }
        }
    }
    $safeMime = sanitizeMimeType($detectedMime);

    ensureDataDirs();
    $fileId = generateId();
    $diskName = bin2hex(random_bytes(16)) . '.bin';
    $destPath = RELAY_FILES_DIR . '/' . $diskName;

    $moved = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $destPath) : @rename($tmpPath, $destPath);
    if (!$moved) {
        jsonResponse(['error' => 'Could not store uploaded file'], 500);
    }
    @chmod($destPath, 0640);

    $pdo->prepare('INSERT INTO relay_files (id, session_id, name, size, mime_type, disk_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$fileId, $sessionId, $safeName, $size, $safeMime, $diskName, nowMs()]);

    $expiresAt = touchSession($pdo, $sessionId, (int) $session['expires_at']);
    jsonResponse([
        'fileId' => $fileId,
        'name' => $safeName,
        'size' => $size,
        'mimeType' => $safeMime,
        'expiresAt' => $expiresAt,
    ]);
}

function handleDownloadFile(PDO $pdo, string $sessionId, string $fileId): never
{
    requireShareSession($pdo, $sessionId);

    $stmt = $pdo->prepare('SELECT name, size, mime_type, disk_name FROM relay_files WHERE id = ? AND session_id = ?');
    $stmt->execute([$fileId, $sessionId]);
    $file = $stmt->fetch();
    if (!$file) {
        jsonResponse(['error' => 'File not found'], 404);
    }

    $path = RELAY_FILES_DIR . '/' . basename((string) $file['disk_name']);
    if (!is_file($path)) {
        jsonResponse(['error' => 'File not found'], 404);
    }

    $safeName = sanitizeFilename((string) $file['name']);
    header('Content-Type: ' . sanitizeMimeType((string) $file['mime_type']));
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('Content-Length: ' . (string) filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

function handleDeleteFile(PDO $pdo, string $sessionId, string $fileId): never
{
    $session = requireShareSession($pdo, $sessionId);

    $stmt = $pdo->prepare('SELECT disk_name FROM relay_files WHERE id = ? AND session_id = ?');
    $stmt->execute([$fileId, $sessionId]);
    $file = $stmt->fetch();
    if (!$file) {
        jsonResponse(['error' => 'File not found'], 404);
    }

    unlinkStoredFile((string) $file['disk_name']);
    $pdo->prepare('DELETE FROM relay_files WHERE id = ? AND session_id = ?')->execute([$fileId, $sessionId]);

    $expiresAt = touchSession($pdo, $sessionId, (int) $session['expires_at']);
    jsonResponse(['ok' => true, 'expiresAt' => $expiresAt]);
}
