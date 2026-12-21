<?php
declare(strict_types=1);

// Public resources only. Personal pages and attachments always keep no-store.
$assets = [
    'style' => ['style.css', 'text/css'],
    'icon-font' => ['Phosphor.woff2', 'font/woff2'],
    'icon-catalog' => ['icons.json', 'application/json'],
    'favicon' => ['brand.svg', 'image/svg+xml'],
    'manifest' => ['manifest.json', 'application/manifest+json'],
    'chevron' => ['chevron.svg', 'image/svg+xml'],
];
foreach (['gsa-logo', 'gsa-complet', 'gsa-compact', 'gsa-complet-fond-fonce', 'gsa-compact-fond-fonce'] as $logo) {
    $assets[$logo] = [$logo . '.svg', 'image/svg+xml'];
}
foreach ([180, 192, 512] as $size) {
    $assets["icon-$size"] = ["icon-$size.png", 'image/png'];
}
foreach (['calendar', 'entry', 'settings', 'icons', 'receipts', 'attachment', 'return', 'navigation', 'print',
    'rates', 'viewer', 'pdfjs', 'pdf-worker', 'installation', 'login'] as $script) {
    $assets[$script . '-js'] = [$script . '.js', 'text/javascript'];
}
$key = $_GET['asset'] ?? array_key_first(array_intersect_key($_GET, $assets));
if (!is_string($key) || !isset($assets[$key])) {
    http_response_code(404);
    exit;
}
[$name, $type] = $assets[$key];
$path = __DIR__ . '/' . $name;
$gzip = false;
// Réduire le transfert des deux modules PDF.js, même sans compression du serveur web.
if (in_array($key, ['pdfjs-js','pdf-worker-js'], true) && function_exists('gzencode') && !ini_get('zlib.output_compression')) {
    header('Vary: Accept-Encoding');
    $gzip = in_array('gzip', array_map('trim', explode(',', strtolower($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''))), true);
}
$tag = '"' . $key . '-' . filemtime($path) . '-' . filesize($path) . ($gzip ? '-gzip' : '') . '"';
header('Content-Type: ' . $type);
header('ETag: ' . $tag);
header('Cache-Control: public, max-age=' . ($key === 'manifest' || getenv('MSA_DEV') === '1' ? 0 : (isset($_GET['v']) ? 604800 : 86400)));
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $tag) {
    http_response_code(304);
    exit;
}
if ($gzip && ($compressed = gzencode(file_get_contents($path), 4)) !== false) {
    header('Content-Encoding: gzip');
    echo $compressed;
} else {
    readfile($path);
}
