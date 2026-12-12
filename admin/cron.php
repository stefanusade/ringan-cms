<?php
/**
 * Alternatif cron untuk shared hosting tanpa crontab:
 *   GET /admin/cron?token=<CRON_TOKEN>
 *
 * Hanya superadmin yang login ATAU token env CRON_TOKEN yang valid. Token
 * dibandingkan dengan hash_equals(); tanpa CRON_TOKEN, akses token dimatikan.
 * Semua job sama persis dengan bin/cron.php (satu sumber: includes/scheduler.php).
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__, 2));
}
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/auth.php';
require_once APP_ROOT . '/includes/response.php';
require_once APP_ROOT . '/includes/audit_log.php';
require_once APP_ROOT . '/includes/rate_limit.php';
require_once APP_ROOT . '/includes/scheduler.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_error('method_not_allowed', 'Gunakan GET.', 405);
}

$token = is_string($_GET['token'] ?? null) ? (string) $_GET['token'] : '';
$env_token = (string) env('CRON_TOKEN', '');

$authorized = $env_token !== '' && $token !== '' && hash_equals($env_token, $token);
$actor_id = null;
if (!$authorized) {
    $user = current_user();
    if ($user !== null && ($user['role'] ?? '') === 'superadmin') {
        $authorized = true;
        $actor_id = (int) $user['id'];
    }
}

if (!$authorized) {
    log_error('Percobaan akses /admin/cron tanpa otorisasi dari ' . client_ip(), 'cron');
    json_error('forbidden', 'Akses ditolak.', 403);
}

$lock = cron_lock();
if ($lock === false) {
    json_error('cron_locked', 'Cron lain masih berjalan. Coba lagi beberapa detik lagi.', 429);
}

try {
    $result = cron_run_all(true);
} catch (Throwable $e) {
    log_error('cron via HTTP gagal: ' . $e->getMessage(), 'cron');
    cron_unlock($lock);
    json_error('cron_failed', 'Cron gagal dijalankan. Lihat storage/logs/app.log.', 500);
}

cron_unlock($lock);
log_audit('cron_run_http', 'cron', null, $actor_id);

json_response([
    'success' => true,
    'data' => $result,
    'meta' => ['server_time' => date('c')],
]);
