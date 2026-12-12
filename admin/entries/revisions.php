<?php
/**
 * Riwayat revisi entri + pemulihan (rollback).
 *
 * Revisi hanya bisa dibaca/dipulihkan lewat admin oleh user yang boleh menulis
 * entri. Data revisi tidak pernah diekspos ke API publik.
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__, 2));
}
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/auth.php';
require_once APP_ROOT . '/includes/permissions.php';
require_once APP_ROOT . '/includes/response.php';
require_once APP_ROOT . '/includes/content_types.php';
require_once APP_ROOT . '/includes/content_entries.php';
require_once APP_ROOT . '/includes/revisions.php';
require_once APP_ROOT . '/includes/render.php';
require_once APP_ROOT . '/includes/audit_log.php';
require_once APP_ROOT . '/admin/partials/header.php';
require_once APP_ROOT . '/admin/partials/footer.php';

$user = require_login();
if (!can_write_entries($user)) {
    http_response_code(403);
    exit('403 — Anda tidak memiliki akses ke riwayat entri.');
}

$id = (int) ($_GET['id'] ?? 0);
$ct_id = (int) ($_GET['content_type'] ?? 0);
$ct = get_content_type($ct_id);
if ($ct === null) {
    http_response_code(404);
    exit('Content type tidak ditemukan.');
}
$entry = get_entry_for_content_type($id, $ct_id);
if ($entry === null) {
    http_response_code(404);
    exit('Entri tidak ditemukan.');
}
$fields = get_fields($ct_id);
$back_url = admin_url('entries/edit?id=' . $id . '&content_type=' . $ct_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $revision_id = (int) ($_POST['revision_id'] ?? 0);
    $result = revision_restore($revision_id, $id, $fields);
    if (!$result['ok']) {
        $messages = [];
        foreach ($result['errors'] as $msgs) {
            foreach ((array) $msgs as $msg) {
                $messages[] = $msg;
            }
        }
        flash_set('error', 'Gagal memulihkan revisi: ' . implode(' ', $messages));
    } else {
        log_audit('restore_entry_revision', 'content_entries', (string) $id, (int) $user['id']);
        flash_set('success', 'Entri dipulihkan ke revisi #' . $revision_id . '. Riwayat tetap tersimpan.');
    }
    redirect_admin('entries/revisions?id=' . $id . '&content_type=' . $ct_id);
}

$revisions = revision_list($id, 100);
$current = decode_entry_data($entry);

admin_header('Riwayat Entri #' . $id, 'entries');
?>
<p class="muted">
  Content Type: <strong><?= e($ct['label']) ?></strong> ·
  <a href="<?= e($back_url) ?>">kembali ke edit</a>
</p>

<?php if (!revisions_supported()): ?>
  <p class="muted">Tabel revisi belum tersedia. Jalankan migrasi 013 lewat menu <strong>Updates</strong>.</p>
<?php elseif ($revisions === []): ?>
  <p class="muted">Belum ada revisi. Revisi dibuat otomatis saat isi entri berubah.</p>
<?php else: ?>
  <p class="muted"><?= count($revisions) ?> revisi tersimpan (maks <?= (int) revision_limit() ?> per entri, dipangkas oleh cron).</p>
  <table class="table">
    <thead><tr><th>#</th><th>Waktu</th><th>User</th><th>Status</th><th>Perubahan</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($revisions as $rev): ?>
      <?php
      $old = json_decode((string) $rev['data'], true);
      $old = is_array($old) ? $old : [];
      $changes = revision_changed_fields($old, $current, $fields);
      ?>
      <tr>
        <td><?= (int) $rev['id'] ?></td>
        <td><?= e((string) $rev['created_at']) ?></td>
        <td><?= !empty($rev['username']) ? '@' . e((string) $rev['username']) : '<span class="muted">API</span>' ?></td>
        <td><?= status_badge((string) $rev['status']) ?></td>
        <td>
          <?php if ($changes === []): ?>
            <span class="muted">—</span>
          <?php else: ?>
            <?php foreach ($changes as $change): ?>
              <div class="revision-change">
                <strong><?= e($change['label']) ?></strong>:
                <span class="muted"><?= e($change['old'] !== '' ? $change['old'] : '(kosong)') ?></span>
                → <?= e($change['new'] !== '' ? $change['new'] : '(kosong)') ?>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </td>
        <td class="actions">
          <form method="post" action="<?= e(admin_url('entries/revisions?id=' . $id . '&content_type=' . $ct_id)) ?>"
                data-confirm="Pulihkan entri ke revisi #<?= (int) $rev['id'] ?>? Isi saat ini tetap tersimpan sebagai revisi baru." class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="revision_id" value="<?= (int) $rev['id'] ?>">
            <button type="submit" class="btn btn-small">Pulihkan</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
<?php
admin_footer();
