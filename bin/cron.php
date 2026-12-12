<?php
/**
 * Satu-satunya worker Ringan CMS (CLI, tanpa daemon).
 *
 * Crontab yang disarankan:
 *   * * * * * php /path/ke/ringan-cms/bin/cron.php >> storage/logs/cron.log 2>&1
 *
 * Job: terbit terjadwal, retry webhook, purge Trash, pangkas revisi, bersihkan
 * log rate limit, backup harian + rotasi.
 *
 * Opsi:
 *   --no-backup   lewati job backup_daily
 *   --only=job    jalankan satu job saja
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Perintah ini hanya boleh dijalankan dari CLI.\n");
}

define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/scheduler.php';

$only = '';
$with_backup = true;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--no-backup') {
        $with_backup = false;
    } elseif (str_starts_with($arg, '--only=')) {
        $only = trim(substr($arg, strlen('--only=')));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Pemakaian: php bin/cron.php [--no-backup] [--only=job]\n";
        echo "Job: publish_due, webhook_retry, trash_purge, revision_trim, rate_log_cleanup, backup_daily\n";
        exit(0);
    }
}

$lock = cron_lock();
if ($lock === false) {
    fwrite(STDERR, 'cron: locked — proses lain masih berjalan. Keluar.' . PHP_EOL);
    exit(0);
}

try {
    if ($only !== '') {
        switch ($only) {
            case 'publish_due':
                $result = ['publish_due' => schedule_due_entries()];
                break;
            case 'webhook_retry':
                $result = ['webhook_retry' => webhook_process_queue(20)];
                break;
            case 'trash_purge':
                $result = ['trash_purge' => trash_purge_expired()];
                break;
            case 'revision_trim':
                $result = ['revision_trim' => revision_trim()];
                break;
            case 'rate_log_cleanup':
                $result = ['rate_log_cleanup' => rate_log_cleanup(24)];
                break;
            case 'backup_daily':
                $created = db_backup_create();
                $result = ['backup_daily' => $created['ok']
                    ? (string) ($created['file'] ?? '')
                    : ('gagal: ' . (string) ($created['error'] ?? ''))];
                if ($created['ok']) {
                    db_backup_rotate(7, 4);
                }
                break;
            default:
                fwrite(STDERR, 'cron: job tidak dikenal: ' . $only . PHP_EOL);
                exit(1);
        }
    } else {
        $result = cron_run_all($with_backup);
    }
} catch (Throwable $e) {
    log_error('cron gagal: ' . $e->getMessage(), 'cron');
    fwrite(STDERR, 'cron: gagal — ' . $e->getMessage() . PHP_EOL);
    cron_unlock($lock);
    exit(1);
}

cron_unlock($lock);

$stamp = date('Y-m-d H:i:s');
echo '[' . $stamp . '] cron selesai: ' . json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
