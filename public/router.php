<?php
declare(strict_types=1);

// Router for PHP's built-in development/test server:
//   php -S 127.0.0.1:8787 -t public public/router.php

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if ($path === '/' || $path === '/index.php') {
    require __DIR__ . '/index.php';
    return true;
}
if ($path === '/login.php') {
    require __DIR__ . '/login.php';
    return true;
}
if ($path === '/logout.php') {
    require __DIR__ . '/logout.php';
    return true;
}
if ($path === '/health' || str_starts_with($path, '/api/') || str_starts_with($path, '/auth/')) {
    require __DIR__ . '/api.php';
    return true;
}

// Serve allowlisted static assets only
$allowedStatic = [
    '/app.js' => ['file' => __DIR__ . '/app.js', 'mime' => 'application/javascript; charset=utf-8'],
    '/vendor/qrcode.js' => ['file' => __DIR__ . '/vendor/qrcode.js', 'mime' => 'application/javascript; charset=utf-8'],
];
if (isset($allowedStatic[$path]) && is_file($allowedStatic[$path]['file'])) {
    header('Content-Type: ' . $allowedStatic[$path]['mime']);
    header('X-Content-Type-Options: nosniff');
    readfile($allowedStatic[$path]['file']);
    return true;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Not found';
return true;
