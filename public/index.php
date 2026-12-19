<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header_remove('X-Powered-By');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

try {
    if (!isset($_GET['style']) && !isset($_GET['entry-js']) && !isset($_GET['calendar-js'])) {
        // Acquire the session before the release lock, including during installation.
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        $path = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/';
        session_name('msa_' . substr(hash('sha256', __DIR__ . $path . getenv('MSA_STORAGE_DIR')), 0, 12));
        session_set_cookie_params([
            'path' => $path, 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        if (!session_start()) {
            throw new RuntimeException('Session indisponible.');
        }
        if (isset($_SESSION['last']) && time() - $_SESSION['last'] > 1800) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['last'] = time();
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }
    require dirname(__DIR__) . '/bootstrap.php';
    require $app . '/index.php';
} catch (Throwable $exception) {
    error_log('MSA: ' . $exception->getMessage());
    http_response_code(503);
    echo 'MSA est indisponible. Consultez le journal du serveur.';
}
