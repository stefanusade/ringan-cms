<?php
/**
 * Audit log (superadmin, read-only) + ekspor CSV.
 *
 * Filter masuk ke prepared statement; ekspor CSV menetralkan sel yang dimulai
 * dengan = + - @ agar tidak dieksekusi sebagai formula di Excel/Sheets.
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
require_once APP_ROOT . '/admin/partials/pagination.php';
require_once APP_ROOT . '/admin/partials/header.php';
require_once APP_ROOT . '/admin/partials/footer.php';

$user = require_role('superadmin');

$filter = [
    'action' => sanitize_text($_GET['action'] ?? ''),
    'user_id' => (int) ($_GET['user_id'] ?? 0),
    'from' => sanitize_text($_GET['from'] ?? ''),
    'to' => sanitize_text($_GET['to'] ?? ''),
];
$page = max(1, (int) ($_GET['page'] ?? 1));

if (($_GET['export'] ?? '') === 'csv') {
    $rows = audit_log_list($filter, 1, 5000);
    log_audit('export_audit_csv', 'audit_log', null, (int) $user['id']);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit-log-' . date('Ymd-His') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'wb');
    fputcsv($out, ['id', 'waktu', 'user', 'action', 'target_table', 'target_id', 'ip_address', 'user_agent'], ',', '"', '');
    foreach ($rows['items'] as $row) {
        fputcsv($out, array_map('csv_safe_cell', [
            (string) $row['id'],
            (string) $row['created_at'],
            (string) ($row['username'] ?? ''),
            (string) $row['action'],
            (string) ($row['target_table'] ?? ''),
            (string) ($row['target_id'] ?? ''),
            (string) ($row['ip_address'] ?? ''),
            (string) ($row['user_agent'] ?? ''),
        ]), ',', '"', '');
    }
    fclose($out);
    exit;
}

$result = audit_log_list($filter, $page, 50);
$actions = audit_log_actions();
$users = audit_log_users();
$export_query = array_filter([
    'action' => $filter['action'],
    'user_id' => $filter['user_id'] > 0 ? $filter['user_id'] : '',
    'from' => $filter['from'],
    'to' => $filter['to'],
    'export' => 'csv',
], static fn($v): bool => $v !== '' && $v !== 0);

admin_header('Audit Log', 'audit');
?>
<form method="get" action="<?= e(admin_url('audit')) ?>" class="card filter-bar">
  <div class="grid-3">
    <div class="form-group">
      <label for="action">Aksi</label>
      <select id="action" name="action">
        <option value="">— Semua aksi —</option>
        <?php foreach ($actions as $act): ?>
          <option value="<?= e($act) ?>"<?= $filter['action'] === $act ? ' selected' : '' ?>><?= e($act) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group">
      <label for="user_id">User</label>
      <select id="user_id" name="user_id">
        <option value="">— Semua user —</option>
        <?php foreach ($users as $u): ?>
          <option value="<?= (int) $u['id'] ?>"<?= $filter['user_id'] === $u['id'] ? ' selected' : '' ?>>@<?= e($u['username']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group">
      <label for="from">Dari tanggal</label>
      <input type="date" id="from" name="from" value="<?= e($filter['from']) ?>">
    </div>
  </div>
  <div class="grid-2">
    <div class="form-group">
      <label for="to">Sampai tanggal</label>
      <input type="date" id="to" name="to" value="<?= e($filter['to']) ?>">
    </div>
    <div class="form-group filter-actions">
      <button type="submit" class="btn btn-primary">Terapkan</button>
      <a class="btn" href="<?= e(admin_url('audit')) ?>">Reset</a>
      <a class="btn" href="<?= e(admin_url('audit?' . http_build_query($export_query))) ?>">Ekspor CSV</a>
    </div>
  </div>
</form>

<p class="muted"><?= (int) $result['total'] ?> baris — halaman <?= (int) $result['page'] ?> dari <?= max(1, (int) $result['total_pages']) ?>.
  Ekspor CSV dibatasi 5000 baris pertama sesuai filter.</p>

<?php if ($result['items'] === []): ?>
  <p class="muted">Tidak ada aktivitas yang cocok dengan filter.</p>
<?php else: ?>
<table class="table">
  <thead><tr><th>#</th><th>Waktu</th><th>User</th><th>Aksi</th><th>Target</th><th>IP</th></tr></thead>
  <tbody>
  <?php foreach ($result['items'] as $row): ?>
    <tr>
      <td><?= (int) $row['id'] ?></td>
      <td><?= e((string) $row['created_at']) ?></td>
      <td><?= !empty($row['username']) ? '@' . e((string) $row['username']) : '<span class="muted">sistem/API</span>' ?></td>
      <td><code><?= e((string) $row['action']) ?></code></td>
      <td>
        <?php if (!empty($row['target_table'])): ?>
          <span class="muted"><?= e((string) $row['target_table']) ?></span>
          <?= !empty($row['target_id']) ? '#' . e((string) $row['target_id']) : '' ?>
        <?php else: ?>
          <span class="muted">—</span>
        <?php endif; ?>
      </td>
      <td><span class="muted"><?= e((string) ($row['ip_address'] ?? '')) ?></span></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>

<?= render_pagination(admin_url('audit'), (int) $result['page'], (int) $result['total_pages'], array_filter([
    'action' => $filter['action'],
    'user_id' => $filter['user_id'] > 0 ? $filter['user_id'] : '',
    'from' => $filter['from'],
    'to' => $filter['to'],
], static fn($v): bool => $v !== '' && $v !== 0)) ?>

<?php
admin_footer();
