<?php
/**
 * Pekerjaan periodik: terbit terjadwal, purge Trash, pembersihan log rate limit,
 * dan lock agar dua cron tidak berjalan bersamaan.
 *
 * Semua fungsi di sini dipanggil dari bin/cron.php (CLI) atau endpoint
 * /admin/cron (token) — tidak ada daemon dan tidak ada proses latar.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/content_types.php';
require_once __DIR__ . '/content_entries.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/webhooks.php';
require_once __DIR__ . '/revisions.php';
require_once __DIR__ . '/backup.php';

/**
 * Apakah kolom publish_at sudah ada (migrasi 014 diterapkan)?
 */
function schedule_supported(): bool
{
    static $supported = null;
    if ($supported !== null) {
        return $supported;
    }
    try {
        $stmt = get_db()->query("SHOW COLUMNS FROM content_entries LIKE 'publish_at'");
        $supported = $stmt->fetch() !== false;
    } catch (Throwable $e) {
        $supported = false;
    }
    return $supported;
}

/**
 * Simpan/ubah jadwal terbit. NULL = tanpa jadwal.
 */
function set_entry_publish_at(int $id, ?string $publish_at): void
{
    if (!schedule_supported()) {
        return;
    }
    $value = $publish_at !== null ? trim($publish_at) : '';
    $stmt = get_db()->prepare('UPDATE content_entries SET publish_at = ? WHERE id = ?');
    $stmt->execute([$value !== '' ? $value : null, $id]);
}

/**
 * Normalisasi input jadwal (`datetime-local` atau ISO 8601) ke DATETIME MySQL.
 * Mengembalikan null bila kosong; string kosong dilempar ke pemanggil sebagai
 * nilai tidak valid lewat pemeriksaan terpisah.
 */
function publish_at_normalize(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return null;
    }
    return date('Y-m-d H:i:s', $ts);
}

/**
 * Nilai untuk <input type="datetime-local"> dari DATETIME MySQL.
 */
function publish_at_input_value(?string $db_value): string
{
    if ($db_value === null || $db_value === '') {
        return '';
    }
    $ts = strtotime($db_value);
    return $ts === false ? '' : date('Y-m-d\TH:i', $ts);
}

/**
 * Terbitkan entri draft yang jadwalnya sudah lewat.
 *
 * Entri yang field wajibnya kosong TIDAK diterbitkan setengah jadi: statusnya
 * diubah menjadi archived dan alasannya dicatat di audit log.
 *
 * @return array{published:int,archived:int}
 */
function schedule_due_entries(int $limit = 100): array
{
    $stats = ['published' => 0, 'archived' => 0];
    if (!schedule_supported()) {
        return $stats;
    }

    $db = get_db();
    $stmt = $db->prepare(
        "SELECT * FROM content_entries
         WHERE status = 'draft' AND publish_at IS NOT NULL AND publish_at <= ?
         ORDER BY publish_at ASC LIMIT " . max(1, min(500, $limit))
    );
    $stmt->execute([date('Y-m-d H:i:s')]);
    $due = $stmt->fetchAll();
    if ($due === []) {
        return $stats;
    }

    $fields_cache = [];
    foreach ($due as $entry) {
        $entry_id = (int) $entry['id'];
        $ct_id = (int) $entry['content_type_id'];
        $ct = get_content_type($ct_id);
        if ($ct === null) {
            continue;
        }
        if (!array_key_exists($ct_id, $fields_cache)) {
            $fields_cache[$ct_id] = get_fields($ct_id);
        }
        $fields = $fields_cache[$ct_id];
        $data = decode_entry_data($entry);

        if (entry_missing_required_fields($data, $fields) !== []) {
            $db->prepare("UPDATE content_entries SET status = 'archived', publish_at = NULL WHERE id = ?")
                ->execute([$entry_id]);
            log_audit('schedule_publish_blocked', 'content_entries', (string) $entry_id, null);
            $stats['archived']++;
            continue;
        }

        $db->prepare("UPDATE content_entries SET status = 'published', publish_at = NULL WHERE id = ?")
            ->execute([$entry_id]);
        log_audit('schedule_publish', 'content_entries', (string) $entry_id, null);
        webhook_queue_event('entry.published', $ct, $entry_id, null, ['status' => 'published', 'via' => 'cron']);
        $stats['published']++;
    }

    return $stats;
}

/**
 * Hapus permanen entri Trash yang lebih tua dari retensi (default 30 hari).
 *
 * @return int jumlah entri yang dihapus
 */
function trash_purge_expired(?int $days = null): int
{
    $days = $days ?? (int) get_setting('trash_retention_days', '30');
    $days = max(1, min(3650, $days));
    $cutoff = date('Y-m-d H:i:s', time() - ($days * 86400));

    $db = get_db();
    $stmt = $db->prepare("SELECT id FROM content_entries WHERE status = 'trash' AND updated_at < ?");
    $stmt->execute([$cutoff]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if ($ids === []) {
        return 0;
    }
    $delete = $db->prepare('DELETE FROM content_entries WHERE id = ?');
    foreach ($ids as $id) {
        $delete->execute([$id]);
        log_audit('trash_purge', 'content_entries', (string) $id, null);
    }
    return count($ids);
}

/**
 * Bersihkan log rate limit yang sudah tidak relevan.
 *
 * @return int jumlah baris yang dihapus
 */
function rate_log_cleanup(int $hours = 24): int
{
    $cutoff = date('Y-m-d H:i:s', time() - (max(1, $hours) * 3600));
    $db = get_db();
    $total = 0;
    foreach (['api_rate_log', 'login_attempts'] as $table) {
        try {
            $stmt = $db->prepare('DELETE FROM ' . $table . ' WHERE ' . ($table === 'api_rate_log' ? 'requested_at' : 'attempted_at') . ' < ?');
            $stmt->execute([$cutoff]);
            $total += $stmt->rowCount();
        } catch (Throwable $e) {
            log_error('Bersih log ' . $table . ' gagal: ' . $e->getMessage(), 'cron');
        }
    }
    // Idempotency key hanya berlaku 24 jam; simpan 7 hari untuk diagnosis retry.
    try {
        $stmt = $db->prepare('DELETE FROM idempotency_keys WHERE created_at < ?');
        $stmt->execute([date('Y-m-d H:i:s', time() - (7 * 86400))]);
        $total += $stmt->rowCount();
    } catch (Throwable $e) {
        log_error('Bersih idempotency_keys gagal: ' . $e->getMessage(), 'cron');
    }
    return $total;
}

/**
 * Lock file agar dua cron tidak berjalan bersamaan.
 * Lock lebih tua dari 1 jam dianggap basi (proses sebelumnya mati).
 *
 * @return resource|false
 */
function cron_lock()
{
    $dir = dirname(UPLOAD_DIR) . '/tmp';
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        return false;
    }
    $path = $dir . '/cron.lock';

    $handle = @fopen($path, 'x');
    if ($handle === false) {
        $mtime = (int) @filemtime($path);
        if ($mtime > 0 && (time() - $mtime) > 3600) {
            @unlink($path);
            $handle = @fopen($path, 'x');
        }
    }
    if ($handle === false) {
        return false;
    }
    fwrite($handle, (string) getmypid() . ' ' . date('c'));
    fflush($handle);
    return $handle;
}

/**
 * @param resource|false $handle
 */
function cron_unlock($handle): void
{
    if (is_resource($handle)) {
        fclose($handle);
    }
    @unlink(dirname(UPLOAD_DIR) . '/tmp/cron.lock');
}

/**
 * Jalankan semua job periodik. Mengembalikan ringkasan per job.
 *
 * @return array<string,mixed>
 */
function cron_run_all(bool $with_backup = true): array
{
    $result = [];

    $result['publish_due'] = schedule_due_entries();
    $result['webhook_retry'] = webhook_process_queue(20);
    $result['trash_purge'] = trash_purge_expired();
    $result['revision_trim'] = revision_trim();
    $result['rate_log_cleanup'] = rate_log_cleanup(24);

    if ($with_backup && (string) get_setting('backup_daily', '1') === '1') {
        $last = db_backup_list();
        $today = date('Y-m-d');
        $already = false;
        foreach ($last as $item) {
            if (str_starts_with($item['name'], 'ringan-db-' . date('Ymd'))) {
                $already = true;
                break;
            }
        }
        if (!$already) {
            $created = db_backup_create();
            $result['backup_daily'] = $created['ok'] ? (string) ($created['file'] ?? '') : ('gagal: ' . (string) ($created['error'] ?? ''));
            if ($created['ok']) {
                db_backup_rotate(7, 4);
            }
        } else {
            $result['backup_daily'] = 'sudah ada backup hari ini (' . $today . ')';
        }
    }

    return $result;
}
