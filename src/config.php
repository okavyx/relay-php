<?php
declare(strict_types=1);

// Core paths (code and data sit outside public/ web root)
define('RELAY_ROOT', dirname(__DIR__));
define('RELAY_DATA_DIR', getenv('RELAY_DATA_DIR') ?: (RELAY_ROOT . '/data'));
define('RELAY_DB_PATH', RELAY_DATA_DIR . '/relay.sqlite');
define('RELAY_FILES_DIR', RELAY_DATA_DIR . '/files');
define('RELAY_PASSWORD_FILE', RELAY_DATA_DIR . '/admin-password.hash');
define('RELAY_SETUP_CODE_FILE', RELAY_DATA_DIR . '/setup-code.txt');

// Auth & session settings
define('AUTH_MIN_PASSWORD_LEN', 12);
define('AUTH_COOKIE_NAME', 'relay_owner_session');
define('AUTH_SESSION_MAX_SEC', 12 * 3600);  // 12 hours max
define('AUTH_SESSION_IDLE_SEC', 2 * 3600);  // 2 hours idle
define('AUTH_IP_MAX_ATTEMPTS', 5);
define('AUTH_IP_LOCKOUT_SEC', 15 * 60);     // 15 minutes
define('AUTH_GLOBAL_MAX_ATTEMPTS', 50);
define('AUTH_GLOBAL_WINDOW_SEC', 3600);     // 1 hour

// Relay limits (matching Relay v1)
define('RELAY_MAX_SESSIONS', 10);
define('RELAY_SESSION_TTL_MS', 2 * 60 * 60 * 1000);     // 2 hours
define('RELAY_ACTIVITY_EXTEND_MS', 60 * 60 * 1000);     // floor at >=60 min on activity
define('RELAY_MANUAL_EXTEND_MS', 60 * 60 * 1000);       // +1 hour on Extend
define('RELAY_MAX_SNIPPETS', 20);
define('RELAY_MAX_SNIPPET_BYTES', 100 * 1024);          // 100 KB
define('RELAY_MAX_PASSWORD_BYTES', 1024);               // 1 KB
define('RELAY_MAX_FILES', 10);
define('RELAY_MAX_FILE_BYTES', 50 * 1024 * 1024);       // 50 MB per file
define('RELAY_MAX_TOTAL_FILE_BYTES', 50 * 1024 * 1024); // 50 MB per session
define('RELAY_PIN_MAX_ATTEMPTS', 5);
define('RELAY_PIN_WINDOW_MS', 60 * 1000);               // 5 attempts / minute / IP

// Strict Content Security Policy (no inline script, no external script CDN, no framing)
define('RELAY_CSP', implode('; ', [
    "default-src 'none'",
    "script-src 'self'",
    "connect-src 'self'",
    "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
    "font-src 'self' https://fonts.gstatic.com",
    "img-src 'self' data: blob:",
    "object-src 'none'",
    "base-uri 'none'",
    "form-action 'self'",
    "frame-ancestors 'none'",
]));

define('RELAY_DANGEROUS_MIMES', [
    'text/html',
    'application/xhtml+xml',
    'text/xml',
    'application/xml',
    'image/svg+xml',
    'application/javascript',
    'text/javascript',
    'application/x-httpd-php',
    'text/x-php',
]);
