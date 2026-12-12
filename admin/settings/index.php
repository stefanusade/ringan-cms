<?php
/**
 * Pengaturan situs: judul, tagline, deskripsi, favicon, zona waktu, path API.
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
require_once APP_ROOT . '/includes/settings.php';
require_once APP_ROOT . '/includes/upload.php';
require_once APP_ROOT . '/includes/audit_log.php';
require_once APP_ROOT . '/admin/partials/header.php';
require_once APP_ROOT . '/admin/partials/footer.php';

$user = require_role('superadmin');

$errors = [];
$form = get_site_settings();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $form['site_title'] = sanitize_text($_POST['site_title'] ?? '');
    $form['site_tagline'] = sanitize_text($_POST['site_tagline'] ?? '');
    $form['site_description'] = sanitize_text($_POST['site_description'] ?? '');
    $form['site_timezone'] = sanitize_text($_POST['site_timezone'] ?? 'Asia/Jakarta');
    $form['api_path'] = strtolower(trim(sanitize_text($_POST['api_path'] ?? 'api/v1')));
    $form['preview_base_url'] = trim(sanitize_text($_POST['preview_base_url'] ?? ''));
    $form['preview_ttl'] = (string) max(60, min(604800, (int) ($_POST['preview_ttl'] ?? 3600)));
    $form['update_url'] = trim(sanitize_text($_POST['update_url'] ?? ''));
    $delete_favicon = !empty($_POST['delete_favicon']);
    $has_file = !empty($_FILES['favicon']['name']);

    if (trim($form['site_title']) === '') {
        $errors['site_title'] = 'Judul situs wajib diisi.';
    }

    if (!in_array($form['site_timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
        $errors['site_timezone'] = 'Zona waktu tidak valid.';
    }

    if (!preg_match('#^[a-z0-9-]+(?:/[a-z0-9-]+)*$#', $form['api_path'])) {
        $errors['api_path'] = 'Path API hanya huruf kecil, angka, dan tanda hubung, dipisah "/" (contoh: api/v1 atau content-api).';
    } else {
        $first = explode('/', $form['api_path'])[0];
        if (in_array($first, ['admin', 'install', 'files', 'public'], true)) {
            $errors['api_path'] = 'Segment pertama path API tidak boleh: admin, install, files, public.';
        }
    }

    if ($form['update_url'] !== '' && !filter_var($form['update_url'], FILTER_VALIDATE_URL)) {
        $errors['update_url'] = 'URL manifest pembaruan tidak valid (harus http/https).';
    }

    if ($form['preview_base_url'] !== '') {
        $scheme = strtolower((string) parse_url($form['preview_base_url'], PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            $errors['preview_base_url'] = 'URL preview harus diawali http:// atau https://.';
        }
    }

    if ($has_file) {
        $upload = handle_upload($_FILES['favicon'], true, (int) $user['id']);
        if ($upload['ok']) {
            if ($form['site_favicon'] !== '') {
                delete_upload($form['site_favicon']);
            }
            $form['site_favicon'] = $upload['path'];
        } else {
            $errors['favicon'] = $upload['error'];
        }
    } elseif ($delete_favicon) {
        if ($form['site_favicon'] !== '') {
            delete_upload($form['site_favicon']);
        }
        $form['site_favicon'] = '';
    }

    // Hanya simpan key milik halaman ini (jangan menimpa key Media).
    $general_keys = ['site_title', 'site_tagline', 'site_description', 'site_favicon', 'site_timezone', 'api_path', 'preview_base_url', 'preview_ttl', 'update_url'];
    if ($errors === []) {
        foreach ($general_keys as $key) {
            if (array_key_exists($key, $form)) {
                set_setting($key, (string) $form[$key]);
            }
        }
        log_audit('update_settings', 'settings', null, (int) $user['id']);
        flash_set('success', 'Pengaturan situs disimpan.');
        redirect_admin('settings');
    }
}

admin_header('Pengaturan Umum', 'settings');
?>
<form method="post" action="<?= e(admin_url('settings')) ?>" enctype="multipart/form-data" class="card">
  <?= csrf_field() ?>
  <?= render_errors($errors) ?>
  <div class="form-group">
    <label for="site_title">Judul Situs</label>
    <input type="text" id="site_title" name="site_title" value="<?= e($form['site_title']) ?>" required>
    <small class="hint">Nama situs/website Anda.</small>
  </div>
  <div class="form-group">
    <label for="site_tagline">Tagline</label>
    <input type="text" id="site_tagline" name="site_tagline" value="<?= e($form['site_tagline']) ?>" placeholder="mis. CMS ringan untuk konten Anda">
    <small class="hint">Slogan singkat; tampil di halaman login dan tersedia via API.</small>
  </div>
  <div class="form-group">
    <label for="site_description">Deskripsi Situs</label>
    <textarea id="site_description" name="site_description" rows="3"><?= e($form['site_description']) ?></textarea>
    <small class="hint">Deskripsi umum; bisa dipakai frontend untuk meta description.</small>
  </div>
  <div class="grid-2">
    <div class="form-group">
      <label for="site_timezone">Zona Waktu</label>
      <select id="site_timezone" name="site_timezone">
        <?php foreach (timezone_options() as $tz): ?>
          <option value="<?= e($tz) ?>"<?= $form['site_timezone'] === $tz ? ' selected' : '' ?>><?= e($tz) ?></option>
        <?php endforeach; ?>
      </select>
      <small class="hint">Dipakai untuk tanggal/waktu di sisi aplikasi (log, nama folder upload, tampilan). Waktu saat ini: <?= e(date('Y-m-d H:i')) ?></small>
    </div>
    <div class="form-group">
      <label for="api_path">Path REST API</label>
      <input type="text" id="api_path" name="api_path" value="<?= e($form['api_path']) ?>" placeholder="api/v1">
      <small class="hint">Prefix endpoint API — contoh: <code>content-api</code> → <code><?= e(BASE_URL . '/' . ltrim($form['api_path'], '/')) ?></code>. Mengubahnya membuat URL API lama tidak berlaku (frontend perlu diperbarui). Catatan: ini lapisan obscurity — otentikasi sesungguhnya tetap API key / JWT.</small>
    </div>
  </div>
  <div class="grid-2">
    <div class="form-group">
      <label for="preview_base_url">URL Preview Frontend</label>
      <input type="url" id="preview_base_url" name="preview_base_url" value="<?= e($form['preview_base_url']) ?>" placeholder="https://situs.test/preview">
      <small class="hint">Halaman preview di frontend yang menerima <code>?token=…&amp;type=…&amp;id=…</code>. Kosongkan untuk menyembunyikan tombol Preview.</small>
    </div>
    <div class="form-group">
      <label for="preview_ttl">Masa Berlaku Token Preview (detik)</label>
      <input type="number" id="preview_ttl" name="preview_ttl" value="<?= e($form['preview_ttl']) ?>" min="60" max="604800" step="60">
      <small class="hint">Default 3600 (1 jam). Token hanya membuka satu entri dan tidak pernah membuka Trash.</small>
    </div>
  </div>
  <div class="form-group">
    <label for="update_url">Update URL (manifest pembaruan)</label>
    <input type="url" id="update_url" name="update_url" value="<?= e($form['update_url']) ?>" placeholder="https://contoh.com/ringan-cms-manifest.json">
    <small class="hint">JSON: <code>{ "version": "1.2.0", "url": "https://…/paket.zip", "checksum": "sha256-hex", "changelog": "…" }</code>. Kosongkan untuk menonaktifkan pemeriksaan update.</small>
  </div>
  <div class="form-group">
    <label for="favicon">Favicon</label>
    <input type="file" id="favicon" name="favicon" accept="image/png,image/jpeg,image/gif,image/webp,image/x-icon,image/vnd.microsoft.icon">
    <?php if ($form['site_favicon'] !== ''): ?>
      <div class="current-file">
        <img src="<?= e(BASE_URL . '/files/' . ltrim($form['site_favicon'], '/')) ?>" alt="favicon" width="32" height="32">
        <label class="keep-file"><input type="checkbox" name="delete_favicon" value="1"> Hapus favicon saat ini</label>
      </div>
    <?php endif; ?>
    <small class="hint">PNG, JPG, GIF, WebP, atau ICO.</small>
  </div>
  <button type="submit" class="btn btn-primary">Simpan Pengaturan</button>
</form>
<?php
admin_footer();
