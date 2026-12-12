<?php
/**
 * Akun sendiri: ganti password.
 *
 * Dipakai juga sebagai halaman paksa setelah password direset lewat CLI/admin
 * (users.must_change_password = 1).
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__, 2));
}
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/auth.php';
require_once APP_ROOT . '/includes/response.php';
require_once APP_ROOT . '/includes/password_reset.php';
require_once APP_ROOT . '/admin/partials/header.php';
require_once APP_ROOT . '/admin/partials/footer.php';

$user = require_login();

$errors = [];
$force = !empty($user['must_change_password']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $current = (string) ($_POST['current_password'] ?? '');
    $new = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if ($current === '') {
        $errors['current_password'] = 'Password saat ini wajib diisi.';
    }
    if (strlen($new) < PASSWORD_MIN_LENGTH) {
        $errors['new_password'] = 'Password baru minimal ' . PASSWORD_MIN_LENGTH . ' karakter.';
    }
    if ($new !== $confirm) {
        $errors['confirm_password'] = 'Konfirmasi password tidak cocok.';
    }

    if ($errors === []) {
        $result = password_change_self((int) $user['id'], $current, $new);
        if ($result['ok']) {
            flash_set('success', 'Password berhasil diganti.');
            redirect_admin('');
        }
        $errors['current_password'] = $result['error'];
    }
}

admin_header('Akun: Ganti Password', 'account');
?>
<?php if ($force): ?>
  <div class="alert alert-error">Password Anda direset. Ganti password sekarang sebelum melanjutkan.</div>
<?php endif; ?>

<div class="card">
  <h2 class="section-title">Ganti Password</h2>
  <p class="muted">Login sebagai <strong>@<?= e($user['username']) ?></strong> (<?= e($user['role']) ?>).</p>
  <?= render_errors($errors) ?>
  <form method="post" action="<?= e(admin_url('account/password')) ?>">
    <?= csrf_field() ?>
    <div class="form-group">
      <label for="current_password">Password Saat Ini</label>
      <input type="password" id="current_password" name="current_password" required autocomplete="current-password">
    </div>
    <div class="grid-2">
      <div class="form-group">
        <label for="new_password">Password Baru</label>
        <input type="password" id="new_password" name="new_password" required autocomplete="new-password" minlength="8">
      </div>
      <div class="form-group">
        <label for="confirm_password">Ulangi Password Baru</label>
        <input type="password" id="confirm_password" name="confirm_password" required autocomplete="new-password" minlength="8">
      </div>
    </div>
    <button type="submit" class="btn btn-primary">Simpan Password</button>
    <?php if (!$force): ?>
      <a class="btn" href="<?= e(admin_url('')) ?>">Batal</a>
    <?php endif; ?>
  </form>
</div>

<div class="card">
  <h2 class="section-title">Keamanan Tambahan</h2>
  <p class="muted">Lindungi akun dengan kode verifikasi (TOTP) dari aplikasi authenticator.</p>
  <a class="btn" href="<?= e(admin_url('account/security')) ?>">Kelola 2FA</a>
</div>
<?php
admin_footer();
