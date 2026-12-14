<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/auth.php';
require_once __DIR__ . '/../src/sessions.php';
require_once __DIR__ . '/../src/share.php';
require_once __DIR__ . '/../src/archive.php';

sendSecurityHeaders();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

// Support hosting under a subdirectory if needed by stripping script directory prefix
$scriptDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
if ($scriptDir !== '' && $scriptDir !== '/' && str_starts_with($uriPath, $scriptDir . '/')) {
    $uriPath = substr($uriPath, strlen($scriptDir));
}

// Health check (lightweight, no auth)
if ($method === 'GET' && $uriPath === '/health') {
    try {
        $pdo = getDb();
        $pdo->query('SELECT 1');
        jsonResponse(['status' => 'ok', 'php' => PHP_VERSION]);
    } catch (Throwable $e) {
        jsonResponse(['status' => 'error', 'error' => 'Database unavailable'], 503);
    }
}

// Convenience redirects for /auth/login and /auth/logout
if ($uriPath === '/auth/login') {
    $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: /login.php' . ($qs !== '' ? '?' . $qs : ''), true, 302);
    exit;
}
if ($uriPath === '/auth/logout') {
    require __DIR__ . '/logout.php';
    exit;
}

try {
    $pdo = getDb();
    pruneExpired($pdo);

    // Auth status
    if ($method === 'GET' && $uriPath === '/api/auth-status') {
        $owner = getOwnerSession($pdo);
        jsonResponse([
            'authenticated' => $owner !== null,
            'setupRequired' => !isPasswordSet(),
        ]);
    }

    // --- Owner routes ---
    if ($method === 'POST' && $uriPath === '/api/sessions') {
        requireOwnerAuth($pdo);
        requireAjaxCsrf();
        handleCreateSession($pdo);
    }
    if ($method === 'GET' && $uriPath === '/api/sessions') {
        requireOwnerAuth($pdo);
        handleListSessions($pdo);
    }
    if ($method === 'DELETE' && preg_match('#^/api/sessions/([a-f0-9]{16})$#', $uriPath, $m)) {
        requireOwnerAuth($pdo);
        requireAjaxCsrf();
        handleDeleteSession($pdo, $m[1]);
    }
    if ($method === 'PATCH' && preg_match('#^/api/sessions/([a-f0-9]{16})/archive$#', $uriPath, $m)) {
        requireOwnerAuth($pdo);
        requireAjaxCsrf();
        handleToggleSessionArchive($pdo, $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/api/sessions/([a-f0-9]{16})/extend$#', $uriPath, $m)) {
        requireOwnerAuth($pdo);
        requireAjaxCsrf();
        handleExtendSession($pdo, $m[1]);
    }

    // --- Owner archive routes ---
    if ($method === 'GET' && $uriPath === '/api/archive') {
        requireOwnerAuth($pdo);
        handleListOrSearchArchive($pdo);
    }
    if ($method === 'DELETE' && preg_match('#^/api/archive/snippet/([a-f0-9]{16})$#', $uriPath, $m)) {
        requireOwnerAuth($pdo);
        requireAjaxCsrf();
        handleDeleteArchiveSnippet($pdo, $m[1]);
    }
    if ($method === 'GET' && preg_match('#^/api/archive/([a-f0-9]{16})$#', $uriPath, $m)) {
        requireOwnerAuth($pdo);
        handleGetArchive($pdo, $m[1]);
    }
    if ($method === 'PATCH' && preg_match('#^/api/archive/([a-f0-9]{16})$#', $uriPath, $m)) {
        requireOwnerAuth($pdo);
        requireAjaxCsrf();
        handlePatchArchive($pdo, $m[1]);
    }
    if ($method === 'DELETE' && preg_match('#^/api/archive/([a-f0-9]{16})$#', $uriPath, $m)) {
        requireOwnerAuth($pdo);
        requireAjaxCsrf();
        handleDeleteArchive($pdo, $m[1]);
    }

    // --- Guest + Owner shared routes ---
    if ($method === 'POST' && $uriPath === '/api/join') {
        handleJoin($pdo);
    }
    if ($method === 'GET' && preg_match('#^/api/share/([a-f0-9]{16})$#', $uriPath, $m)) {
        handleGetShare($pdo, $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/api/share/([a-f0-9]{16})/snippet$#', $uriPath, $m)) {
        handleAddSnippet($pdo, $m[1]);
    }
    if ($method === 'POST' && preg_match('#^/api/share/([a-f0-9]{16})/snippet/([a-f0-9]{16})/receive$#', $uriPath, $m)) {
        handleReceiveBurn($pdo, $m[1], $m[2]);
    }
    if ($method === 'DELETE' && preg_match('#^/api/share/([a-f0-9]{16})/snippet/([a-f0-9]{16})$#', $uriPath, $m)) {
        handleDeleteSnippet($pdo, $m[1], $m[2]);
    }
    if ($method === 'POST' && preg_match('#^/api/share/([a-f0-9]{16})/upload$#', $uriPath, $m)) {
        handleUploadFile($pdo, $m[1]);
    }
    if ($method === 'GET' && preg_match('#^/api/share/([a-f0-9]{16})/file/([a-f0-9]{16})$#', $uriPath, $m)) {
        handleDownloadFile($pdo, $m[1], $m[2]);
    }
    if ($method === 'DELETE' && preg_match('#^/api/share/([a-f0-9]{16})/file/([a-f0-9]{16})$#', $uriPath, $m)) {
        handleDeleteFile($pdo, $m[1], $m[2]);
    }

    jsonResponse(['error' => 'Not found'], 404);
} catch (Throwable $e) {
    error_log('Relay API error: ' . $e->getMessage());
    jsonResponse(['error' => 'Internal server error'], 500);
}
