<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/config.php';
require_once __DIR__ . '/../src/helpers.php';

sendSecurityHeaders();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

readfile(__DIR__ . '/app.html');
