<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!in_array($path, ['/', '/index.php', '/_health'], true)) {
    http_response_code(404);
    exit;
}
if ($path === '/_health') {
    header('Content-Type: application/json');
    echo '{"status":"ok","app":"msa"}';
    exit;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
require dirname(__DIR__) . '/public/index.php';
