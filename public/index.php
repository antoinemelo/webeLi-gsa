<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header_remove('X-Powered-By');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; worker-src 'self'; style-src 'self'; img-src 'self' blob:; font-src 'self'; connect-src 'self'; manifest-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

try {
    if (!isset($_GET['asset']) && !isset($_GET['style']) && !isset($_GET['entry-js']) && !isset($_GET['calendar-js'])) {
        // Acquire the session before the release lock, including during installation.
        $sessions = (getenv('MSA_STORAGE_DIR') ?: dirname(__DIR__) . '/storage') . '/sessions';
        if (!str_starts_with($sessions, '/') || (!is_dir($sessions) && !mkdir($sessions, 0700, true) && !is_dir($sessions))) {
            throw new RuntimeException('Dossier de sessions indisponible.');
        }
        session_save_path($sessions);
        ini_set('session.gc_maxlifetime', '604800');
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        $path = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/';
        session_name('gsa_' . substr(hash('sha256', __DIR__ . $path . getenv('MSA_STORAGE_DIR')), 0, 12));
        session_set_cookie_params([
            'path' => $path, 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        if (!session_start()) {
            throw new RuntimeException('Session indisponible.');
        }
        // A remembered login has a fixed deadline, even if the app stays open.
        if (time() >= ($_SESSION['expires'] ?? (($_SESSION['last'] ?? time()) + 1800))) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['last'] = time();
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }
    require dirname(__DIR__) . '/bootstrap.php';
    require $app . '/index.php';
} catch (Throwable $exception) {
    error_log('GSA: ' . $exception->getMessage());
    http_response_code(503);
    echo 'GSA est indisponible. Consultez le journal du serveur.';
}
