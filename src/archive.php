<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';

function msToIso(?int $ms): ?string
{
    if ($ms === null) {
        return null;
    }
    $sec = intdiv($ms, 1000);
    $rem = $ms % 1000;
    return gmdate('Y-m-d\TH:i:s', $sec) . sprintf('.%03dZ', $rem);
}

function ensureArchive(PDO $pdo, array &$session, ?string $label, bool $labelProvided): string
{
    if (!empty($session['archive_id'])) {
        if ($labelProvided) {
            $pdo->prepare('UPDATE relay_archives SET label = ? WHERE id = ?')
                ->execute([$label !== '' ? $label : null, $session['archive_id']]);
        }
        return (string) $session['archive_id'];
    }

    $archiveId = generateId();
    $pdo->prepare('INSERT INTO relay_archives (id, label, pin, created_at) VALUES (?, ?, ?, ?)')
        ->execute([$archiveId, ($labelProvided && $label !== '') ? $label : null, $session['pin'], (int) $session['created_at']]);

    $pdo->prepare('UPDATE relay_sessions SET archive_id = ? WHERE id = ?')
        ->execute([$archiveId, $session['id']]);
    $session['archive_id'] = $archiveId;

    // Backfill existing archivable snippets (passwords and burn snippets are NEVER archived)
    $stmt = $pdo->prepare('SELECT id, text, type, burn, created_at FROM relay_snippets WHERE session_id = ? ORDER BY created_at ASC');
    $stmt->execute([$session['id']]);
    $ins = $pdo->prepare('INSERT OR IGNORE INTO relay_archive_snippets (id, archive_id, text, type, created_at) VALUES (?, ?, ?, ?, ?)');

    foreach ($stmt->fetchAll() as $sn) {
        if (!isArchivableSnippet($sn) || $sn['text'] === null) {
            continue;
        }
        $ins->execute([$sn['id'], $archiveId, $sn['text'], normaliseSnippetType($sn['type']), (int) $sn['created_at']]);
    }

    return $archiveId;
}

function archiveSnippetIfEnabled(PDO $pdo, array $session, array $snippet): void
{
    if (empty($session['archive_enabled']) || empty($session['archive_id'])) {
        return;
    }
    if (!isArchivableSnippet($snippet) || ($snippet['text'] ?? null) === null) {
        return;
    }
    $pdo->prepare('INSERT OR IGNORE INTO relay_archive_snippets (id, archive_id, text, type, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$snippet['id'], $session['archive_id'], $snippet['text'], normaliseSnippetType($snippet['type'] ?? 'text'), (int) $snippet['created_at']]);
}

function sealArchive(PDO $pdo, ?string $archiveId): void
{
    if ($archiveId === null || $archiveId === '') {
        return;
    }
    $pdo->prepare('UPDATE relay_archives SET ended_at = ? WHERE id = ? AND ended_at IS NULL')
        ->execute([nowMs(), $archiveId]);
}

function handleListOrSearchArchive(PDO $pdo): never
{
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        if (strlen($q) > 200) {
            jsonResponse(['error' => 'Query too long'], 400);
        }
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
        $like = '%' . $escaped . '%';

        $stmt = $pdo->prepare("
            SELECT s.id AS snippet_id, s.text, s.type, s.created_at AS snippet_created_at,
                   a.id AS archive_id, a.label, a.created_at AS session_created_at
            FROM relay_archive_snippets s
            JOIN relay_archives a ON a.id = s.archive_id
            WHERE s.type <> 'password' AND lower(s.text) LIKE lower(?) ESCAPE '\\'
            ORDER BY s.created_at DESC
            LIMIT 100
        ");
        $stmt->execute([$like]);
        $results = array_map(static function (array $r): array {
            return [
                'snippet_id' => $r['snippet_id'],
                'text' => $r['text'],
                'type' => $r['type'],
                'snippet_created_at' => msToIso((int) $r['snippet_created_at']),
                'archive_id' => $r['archive_id'],
                'label' => $r['label'],
                'session_created_at' => msToIso((int) $r['session_created_at']),
            ];
        }, $stmt->fetchAll());

        jsonResponse(['mode' => 'search', 'q' => $q, 'results' => $results]);
    }

    $stmt = $pdo->query("
        SELECT a.id, a.label, a.pin, a.created_at, a.ended_at,
               (SELECT COUNT(*) FROM relay_archive_snippets s WHERE s.archive_id = a.id) AS snippet_count,
               (SELECT substr(s.text, 1, 140) FROM relay_archive_snippets s WHERE s.archive_id = a.id AND s.type <> 'password' ORDER BY s.created_at ASC LIMIT 1) AS preview
        FROM relay_archives a
        ORDER BY a.created_at DESC
        LIMIT 200
    ");

    $archives = array_map(static function (array $a): array {
        return [
            'id' => $a['id'],
            'label' => $a['label'],
            'pin' => $a['pin'],
            'created_at' => msToIso((int) $a['created_at']),
            'ended_at' => $a['ended_at'] !== null ? msToIso((int) $a['ended_at']) : null,
            'snippet_count' => (int) $a['snippet_count'],
            'preview' => $a['preview'],
        ];
    }, $stmt->fetchAll());

    jsonResponse(['mode' => 'list', 'archives' => $archives]);
}

function handleGetArchive(PDO $pdo, string $id): never
{
    $stmt = $pdo->prepare('SELECT id, label, pin, created_at, ended_at FROM relay_archives WHERE id = ?');
    $stmt->execute([$id]);
    $arc = $stmt->fetch();
    if (!$arc) {
        jsonResponse(['error' => 'Not found'], 404);
    }

    $snStmt = $pdo->prepare('SELECT id, text, type, created_at FROM relay_archive_snippets WHERE archive_id = ? ORDER BY created_at ASC');
    $snStmt->execute([$id]);
    $snippets = array_map(static function (array $s): array {
        return [
            'id' => $s['id'],
            'text' => $s['text'],
            'type' => $s['type'],
            'created_at' => msToIso((int) $s['created_at']),
        ];
    }, $snStmt->fetchAll());

    jsonResponse([
        'archive' => [
            'id' => $arc['id'],
            'label' => $arc['label'],
            'pin' => $arc['pin'],
            'created_at' => msToIso((int) $arc['created_at']),
            'ended_at' => $arc['ended_at'] !== null ? msToIso((int) $arc['ended_at']) : null,
        ],
        'snippets' => $snippets,
    ]);
}

function handlePatchArchive(PDO $pdo, string $id): never
{
    $body = readJsonBody();
    $label = isset($body['label']) && is_string($body['label']) ? mb_substr(trim($body['label']), 0, 200) : null;

    $stmt = $pdo->prepare('UPDATE relay_archives SET label = ? WHERE id = ?');
    $stmt->execute([$label !== '' ? $label : null, $id]);
    if ($stmt->rowCount() === 0) {
        jsonResponse(['error' => 'Not found'], 404);
    }
    jsonResponse(['ok' => true]);
}

function handleDeleteArchive(PDO $pdo, string $id): never
{
    $stmt = $pdo->prepare('DELETE FROM relay_archives WHERE id = ?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        jsonResponse(['error' => 'Not found'], 404);
    }
    jsonResponse(['ok' => true]);
}

function handleDeleteArchiveSnippet(PDO $pdo, string $snippetId): never
{
    $stmt = $pdo->prepare('DELETE FROM relay_archive_snippets WHERE id = ?');
    $stmt->execute([$snippetId]);
    if ($stmt->rowCount() === 0) {
        jsonResponse(['error' => 'Not found'], 404);
    }
    jsonResponse(['ok' => true]);
}
