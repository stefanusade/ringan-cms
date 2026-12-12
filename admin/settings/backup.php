<?php
/**
 * Backup & restore database (superadmin only).
 *
 * File backup disimpan di storage/backups/db (di luar webroot, gitignored).
 * Nama file divalidasi regex sebelum dipakai → tidak ada path traversal.
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__, 2));
}
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/auth.php';
require_once APP_ROOT . '/includes/response.php';
require_once APP_ROOT . '/includes/backup.php';
require_once APP_ROOT . '/includes/audit_log.php';
require_once APP_ROOT . '/admin/partials/header.php';
require_once APP_ROOT . '/admin/partials/footer.php';

$user = require_role('superadmin');

// Unduh file (GET, read-only): nama divalidasi sebelum dipakai.
$download = (string) ($_GET['download'] ?? '');
if ($download !== '') {
    $path = db_backup_path($download);
    if ($path === '' || !is_file($path)) {
        http_response_code(404);
        exit('File backup tidak ditemukan.');
    }
    log_audit('download_db_backup', 'backup', null, (int) $user['id']);
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $download . '"');
    header('Content-Length: ' . (string) filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = sanitize_text($_POST['action'] ?? '');

    if ($action === 'create') {
        $result = db_backup_create();
        if ($result['ok']) {
            log_audit('create_db_backup', 'backup', null, (int) $user['id']);
            flash_set('success', 'Backup dibuat: ' . $result['file'] . ' (' . db_backup_human_size((int) $result['bytes']) . ').');
        } else {
            flash_set('error', $result['error']);
        }
        redirect_admin('settings/backup');
    }

    if ($action === 'restore') {
        $name = sanitize_text($_POST['file'] ?? '');
        if (empty($_POST['confirmed'])) {
            flash_set('error', 'Centang konfirmasi sebelum memulihkan database.');
            redirect_admin('settings/backup');
        }
        $result = db_backup_restore($name);
        if ($result['ok']) {
            log_audit('restore_db_backup', 'backup', $name, (int) $user['id']);
            flash_set('success', 'Database dipulihkan (' . (int) $result['statements'] . ' statement).'
                . ($result['safety'] !== '' ? ' Backup pengaman: ' . $result['safety'] . '.' : ''));
        } else {
            log_audit('restore_db_backup_failed', 'backup', $name, (int) $user['id']);
            flash_set('error', $result['error']);
        }
        redirect_admin('settings/backup');
    }

    if ($action === 'delete') {
        $name = sanitize_text($_POST['file'] ?? '');
        if (db_backup_delete($name)) {
            log_audit('delete_db_backup', 'backup', $name, (int) $user['id']);
            flash_set('success', 'File backup dihapus.');
        } else {
            flash_set('error', 'File backup tidak ditemukan.');
        }
        redirect_admin('settings/backup');
    }
}

$backups = db_backup_list();
$backup_dir = db_backup_dir();

admin_header('Backup Database', 'settings-backup');
?>
<div class="card">
  <h2 class="section-title">Buat Backup</h2>
  <p class="muted">Dump seluruh tabel (struktur + data) dalam satu file <code>.sql.gz</code>, disimpan di
    <code>storage/backups/db</code>. Rotasi otomatis: 7 harian + 4 mingguan (dijalankan cron).</p>
  <?php if ($backup_dir === ''): ?>
    <div class="alert alert-error">Direktori backup tidak dapat dibuat. Periksa izin tulis <code>storage/</code>.</div>
  <?php endif; ?>
  <form method="post" action="<?= e(admin_url('settings/backup')) ?>" class="inline-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <button type="submit" class="btn btn-primary">Buat Backup Sekarang</button>
  </form>
</div>

<div class="card">
  <h2 class="section-title">File Backup (<?= count($backups) ?>)</h2>
  <?php if ($backups === []): ?>
    <p class="muted">Belum ada backup.</p>
  <?php else: ?>
  <table class="table">
    <thead><tr><th>File</th><th>Ukuran</th><th>Dibuat</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($backups as $b): ?>
      <tr>
        <td><code><?= e($b['name']) ?></code></td>
        <td><?= e(db_backup_human_size($b['size'])) ?></td>
        <td><?= e($b['created_at']) ?></td>
        <td class="actions">
          <a class="btn btn-small" href="<?= e(admin_url('settings/backup?download=' . rawurlencode($b['name']))) ?>">Unduh</a>
          <form method="post" action="<?= e(admin_url('settings/backup')) ?>" class="inline-form"
                data-confirm="Pulihkan database dari <?= e($b['name']) ?>? Data saat ini akan ditimpa (backup pengaman dibuat otomatis).">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="restore">
            <input type="hidden" name="file" value="<?= e($b['name']) ?>">
            <label class="checkbox-inline keep-file"><input type="checkbox" name="confirmed" value="1" required> Sudah diunduh</label>
            <button type="submit" class="btn btn-small btn-danger">Pulihkan</button>
          </form>
          <form method="post" action="<?= e(admin_url('settings/backup')) ?>" class="inline-form"
                data-confirm="Hapus file backup <?= e($b['name']) ?>?">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="file" value="<?= e($b['name']) ?>">
            <button type="submit" class="btn btn-small">Hapus</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2 class="section-title">Pulihkan lewat CLI</h2>
  <p class="muted">Alternatif tanpa web (disarankan untuk database besar):</p>
  <pre class="code-block">gunzip &lt; storage/backups/db/ringan-db-YYYYmmdd-HHMMSS.sql.gz | mysql -u USER -p DBNAME</pre>
</div>
<?php
admin_footer();
