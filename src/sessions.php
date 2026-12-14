<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/archive.php';

function touchSession(PDO $pdo, string $sessionId, int $currentExpiresAt): int
{
    $floor = nowMs() + RELAY_ACTIVITY_EXTEND_MS;
    if ($currentExpiresAt < $floor) {
        $pdo->prepare('UPDATE relay_sessions SET expires_at = ? WHERE id = ?')->execute([$floor, $sessionId]);
        return $floor;
    }
    return $currentExpiresAt;
}

function handleCreateSession(PDO $pdo): never
{
    $now = nowMs();
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM relay_sessions WHERE expires_at > ?');
    $countStmt->execute([$now]);
    if ((int) $countStmt->fetchColumn() >= RELAY_MAX_SESSIONS) {
        jsonResponse(['error' => 'Max ' . RELAY_MAX_SESSIONS . ' concurrent sessions'], 429);
    }

    $id = generateId();
    $pin = generatePin();
    $token = generateToken();
    $expiresAt = $now + RELAY_SESSION_TTL_MS;

    $pdo->prepare('INSERT INTO relay_sessions (id, pin, token, created_at, expires_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, $pin, $token, $now, $expiresAt]);

    jsonResponse([
        'sessionId' => $id,
        'pin' => $pin,
        'token' => $token,
        'expiresAt' => $expiresAt,
    ]);
}

function handleListSessions(PDO $pdo): never
{
    $now = nowMs();
    $stmt = $pdo->prepare("
        SELECT s.id, s.pin, s.token, s.created_at, s.expires_at, s.archive_enabled, s.archive_id,
               (SELECT COUNT(*) FROM relay_snippets sn WHERE sn.session_id = s.id) AS snippet_count,
               (SELECT COUNT(*) FROM relay_files f WHERE f.session_id = s.id) AS file_count
        FROM relay_sessions s
        WHERE s.expires_at > ?
        ORDER BY s.created_at ASC
    ");
    $stmt->execute([$now]);

    $list = array_map(static function (array $s): array {
        return [
            'id' => $s['id'],
            'pin' => $s['pin'],
            'token' => $s['token'],
            'createdAt' => (int) $s['created_at'],
            'expiresAt' => (int) $s['expires_at'],
            'snippetCount' => (int) $s['snippet_count'],
            'fileCount' => (int) $s['file_count'],
            'archiveEnabled' => (bool) $s['archive_enabled'],
            'archiveId' => $s['archive_id'] ?: null,
        ];
    }, $stmt->fetchAll());

    jsonResponse($list);
}

function handleDeleteSession(PDO $pdo, string $id): never
{
    $stmt = $pdo->prepare('SELECT id, archive_id FROM relay_sessions WHERE id = ?');
    $stmt->execute([$id]);
    $session = $stmt->fetch();
    if (!$session) {
        jsonResponse(['error' => 'Session not found'], 404);
    }

    // Delete stored files on disk
    $fStmt = $pdo->prepare('SELECT disk_name FROM relay_files WHERE session_id = ?');
    $fStmt->execute([$id]);
    foreach ($fStmt->fetchAll() as $f) {
        unlinkStoredFile((string) $f['disk_name']);
    }

    sealArchive($pdo, $session['archive_id'] !== null ? (string) $session['archive_id'] : null);
    $pdo->prepare('DELETE FROM relay_sessions WHERE id = ?')->execute([$id]);

    jsonResponse(['ok' => true]);
}

function handleToggleSessionArchive(PDO $pdo, string $id): never
{
    $stmt = $pdo->prepare('SELECT * FROM relay_sessions WHERE id = ?');
    $stmt->execute([$id]);
    $session = $stmt->fetch();
    if (!$session) {
        jsonResponse(['error' => 'Session not found'], 404);
    }

    $body = readJsonBody();
    $labelProvided = array_key_exists('label', $body);
    $rawLabel = ($labelProvided && is_string($body['label'])) ? mb_substr(trim($body['label']), 0, 200) : null;

    $archiveEnabled = (bool) $session['archive_enabled'];
    if (($body['archive'] ?? null) === true) {
        ensureArchive($pdo, $session, $rawLabel, $labelProvided);
        $archiveEnabled = true;
        $pdo->prepare('UPDATE relay_sessions SET archive_enabled = 1 WHERE id = ?')->execute([$id]);
    } elseif (($body['archive'] ?? null) === false) {
        $archiveEnabled = false;
        $pdo->prepare('UPDATE relay_sessions SET archive_enabled = 0 WHERE id = ?')->execute([$id]);
    } elseif ($labelProvided && !empty($session['archive_id'])) {
        $pdo->prepare('UPDATE relay_archives SET label = ? WHERE id = ?')
            ->execute([$rawLabel !== '' ? $rawLabel : null, $session['archive_id']]);
    }

    $expiresAt = touchSession($pdo, $id, (int) $session['expires_at']);
    $resp = [
        'archiveEnabled' => $archiveEnabled,
        'archiveId' => $session['archive_id'] ?: null,
        'expiresAt' => $expiresAt,
    ];
    if ($labelProvided) {
        $resp['label'] = ($rawLabel !== '' ? $rawLabel : null);
    }
    jsonResponse($resp);
}

function handleExtendSession(PDO $pdo, string $id): never
{
    $stmt = $pdo->prepare('SELECT id, expires_at FROM relay_sessions WHERE id = ?');
    $stmt->execute([$id]);
    $session = $stmt->fetch();
    if (!$session) {
        jsonResponse(['error' => 'Session not found'], 404);
    }
    if (nowMs() > (int) $session['expires_at']) {
        jsonResponse(['error' => 'Session already expired'], 410);
    }

    $newExpiresAt = (int) $session['expires_at'] + RELAY_MANUAL_EXTEND_MS;
    $pdo->prepare('UPDATE relay_sessions SET expires_at = ? WHERE id = ?')->execute([$newExpiresAt, $id]);

    jsonResponse(['expiresAt' => $newExpiresAt]);
}
