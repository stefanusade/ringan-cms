<?php
/**
 * Edit content type (superadmin only).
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
require_once APP_ROOT . '/includes/audit_log.php';
require_once APP_ROOT . '/includes/settings.php';
require_once APP_ROOT . '/admin/partials/header.php';
require_once APP_ROOT . '/admin/partials/footer.php';

$user = require_role('superadmin');

$id = (int) ($_GET['id'] ?? 0);
$ct = get_content_type($id);
if ($ct === null) {
    http_response_code(404);
    exit('Content type tidak ditemukan.');
}

$errors = [];
$form = [
    'slug' => $ct['slug'],
    'label' => $ct['label'],
    'description' => (string) $ct['description'],
    'slug_source' => (string) ($ct['slug_source'] ?? ''),
    'is_api_enabled' => (int) $ct['is_api_enabled'],
];
$slug_fields = array_values(array_filter(
    get_fields($id),
    static fn(array $f): bool => in_array($f['field_type'] ?? '', ['text', 'textarea'], true)
));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $form['slug'] = sanitize_text($_POST['slug'] ?? '');
    $form['label'] = sanitize_text($_POST['label'] ?? '');
    $form['description'] = sanitize_text($_POST['description'] ?? '');
    $form['slug_source'] = sanitize_text($_POST['slug_source'] ?? '');
    $form['is_api_enabled'] = !empty($_POST['is_api_enabled']) ? 1 : 0;

    if (!validate_slug($form['slug'])) {
        $errors['slug'] = 'Slug hanya huruf kecil, angka, dan strip (contoh: artikel-berita).';
    }
    if (trim($form['label']) === '') {
        $errors['label'] = 'Label wajib diisi.';
    }
    if (content_type_slug_exists($form['slug'], $id)) {
        $errors['slug'] = 'Slug sudah dipakai content type lain.';
    }
    if ($form['slug_source'] !== '') {
        $valid_keys = array_column($slug_fields, 'field_key');
        if (!in_array($form['slug_source'], $valid_keys, true)) {
            $errors['slug_source'] = 'Field sumber slug harus field teks pada content type ini.';
        }
    }

    if ($errors === []) {
        update_content_type($id, $form['slug'], trim($form['label']), $form['description'], (bool) $form['is_api_enabled']);
        update_content_type_slug_source($id, $form['slug_source']);
        log_audit('update_content_type', 'content_types', (string) $id, (int) $user['id']);
        flash_set('success', 'Content type diperbarui.');
        redirect_admin('content-types');
    }
}

admin_header('Edit Content Type: ' . $ct['label'], 'content-types');
?>
<form method="post" action="<?= e(admin_url('content-types/edit?id=' . $id)) ?>" class="card">
  <?= csrf_field() ?>
  <?= render_errors($errors) ?>
  <div class="form-group">
    <label for="label">Label</label>
    <input type="text" id="label" name="label" value="<?= e($form['label']) ?>" required>
  </div>
  <div class="form-group">
    <label for="slug">Slug</label>
    <input type="text" id="slug" name="slug" value="<?= e($form['slug']) ?>" required>
    <small class="hint">Endpoint API: /<?= e(get_api_path()) ?>/<?= e($form['slug']) ?></small>
  </div>
  <div class="form-group">
    <label for="description">Deskripsi (opsional)</label>
    <textarea id="description" name="description" rows="3"><?= e($form['description']) ?></textarea>
  </div>
  <?php if (content_type_slug_source_supported()): ?>
  <div class="form-group">
    <label for="slug_source">Sumber Slug Entri</label>
    <select id="slug_source" name="slug_source">
      <option value="">— Otomatis (field teks pertama) —</option>
      <?php foreach ($slug_fields as $sf): ?>
        <option value="<?= e($sf['field_key']) ?>"<?= $form['slug_source'] === $sf['field_key'] ? ' selected' : '' ?>><?= e($sf['label']) ?> (<?= e($sf['field_key']) ?>)</option>
      <?php endforeach; ?>
    </select>
    <small class="hint">Dipakai saat membuat slug otomatis. Mengubah judul TIDAK mengubah slug entri yang sudah ada — URL tetap stabil.</small>
  </div>
  <?php endif; ?>
  <div class="form-group">
    <label class="checkbox-inline"><input type="checkbox" name="is_api_enabled" value="1"<?= $form['is_api_enabled'] ? ' checked' : '' ?>> Aktifkan sebagai REST API endpoint</label>
  </div>
  <button type="submit" class="btn btn-primary">Simpan</button>
  <a class="btn" href="<?= e(admin_url('content-types')) ?>">Batal</a>
</form>
<?php
admin_footer();
