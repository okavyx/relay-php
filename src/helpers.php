<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function nowMs(): int
{
    return (int) floor(microtime(true) * 1000);
}

function sendSecurityHeaders(): void
{
    header('Content-Security-Policy: ' . RELAY_CSP);
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

function jsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function isHttpsRequest(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return ((int) ($_SERVER['SERVER_PORT'] ?? 0)) === 443;
}

function getClientIp(): string
{
    // Prefer REMOTE_ADDR so clients cannot spoof X-Forwarded-For to bypass rate limits.
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    return $ip !== '' ? $ip : '127.0.0.1';
}

function getRequestHeader(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key])) {
        return trim((string) $_SERVER[$key]);
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0) {
                return trim((string) $v);
            }
        }
    }
    return '';
}

function generateId(): string
{
    return bin2hex(random_bytes(8));
}

function generateToken(): string
{
    return bin2hex(random_bytes(16));
}

function generatePin(): string
{
    // 8-character lowercase alphanumeric PIN using rejection sampling (uniform)
    $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $len = strlen($chars);
    $pin = '';
    for ($i = 0; $i < 8; $i++) {
        $pin .= $chars[random_int(0, $len - 1)];
    }
    return $pin;
}

function normaliseSnippetType(mixed $type): string
{
    return $type === 'password' ? 'password' : 'text';
}

function isArchivableSnippet(array $snippet): bool
{
    // Passwords and burn-after-reading snippets NEVER enter the archive.
    $type = normaliseSnippetType($snippet['type'] ?? 'text');
    $burn = !empty($snippet['burn']);
    return $type !== 'password' && !$burn;
}

function sanitizeFilename(string $name): string
{
    $base = basename($name);
    $safe = preg_replace('/[^\w.\-]/', '_', $base) ?? 'file';
    $safe = preg_replace('/\.{2,}/', '.', $safe) ?? $safe;
    $safe = ltrim($safe, '.');
    return $safe !== '' ? substr($safe, 0, 180) : 'file';
}

function sanitizeMimeType(string $mime): string
{
    $clean = strtolower(trim(explode(';', $mime)[0]));
    if ($clean === '' || in_array($clean, RELAY_DANGEROUS_MIMES, true)) {
        return 'application/octet-stream';
    }
    return $clean;
}

function ensureDataDirs(): void
{
    if (!is_dir(RELAY_DATA_DIR)) {
        @mkdir(RELAY_DATA_DIR, 0750, true);
    }
    if (!is_dir(RELAY_FILES_DIR)) {
        @mkdir(RELAY_FILES_DIR, 0750, true);
    }
    $htaccess = RELAY_DATA_DIR . '/.htaccess';
    if (!file_exists($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
