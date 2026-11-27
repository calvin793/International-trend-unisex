<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (str_starts_with((string)$path, '/api/')) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $https,
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
    require_once dirname(__DIR__) . '/routes/api.php';

    if ($path === '/api/health') {
        try {
            db()->query('SELECT 1');
            respond(['status' => 'ok', 'application' => getenv('APP_NAME') ?: 'International Trend Unisex', 'database' => 'connected']);
        } catch (Throwable $e) {
            error_log('Health check database error: ' . $e->getMessage());
            respond(['status' => 'error', 'database' => 'unavailable'], 503);
        }
    }

    try {
        api_dispatch();
    } catch (Throwable $e) {
        error_log('API error: ' . $e->getMessage());
        respond(['error' => 'An unexpected error occurred. Please try again or contact your administrator.'], 500);
    }
}

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
?>
<!doctype html>
<html lang="sw">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#172b3a">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="International Trend">
  <link rel="manifest" href="/manifest.webmanifest">
  <link rel="icon" href="/assets/app-icon-192.png" type="image/png">
  <link rel="apple-touch-icon" href="/assets/app-icon-192.png">
  <title>International Trend Unisex | POS & Stock</title>
  <link rel="stylesheet" href="/assets/app.css?v=<?= (string)filemtime(__DIR__ . '/assets/app.css') ?>">
  <link rel="stylesheet" href="/assets/updates.css?v=<?= (string)filemtime(__DIR__ . '/assets/updates.css') ?>">
</head>
<body>
  <div id="app"><div class="loading-screen"><span class="brand-mark">IT</span><p>Inafungua mfumo...</p></div></div>
  <div id="toast" class="toast" role="status" aria-live="polite"></div>
  <script src="/assets/app.js?v=<?= (string)filemtime(__DIR__ . '/assets/app.js') ?>" defer></script>
</body>
</html>
