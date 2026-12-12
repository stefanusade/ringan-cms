<?php
/**
 * Halaman reset password dari tautan sekali pakai (dibuat admin).
 *
 * Token asli hanya ada di URL; database menyimpan SHA-256-nya. Tautan
 * kedaluwarsa 30 menit dan hangus setelah dipakai sekali.
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/auth.php';
require_once APP_ROOT . '/includes/password_reset.php';
require_once APP_ROOT . '/includes/settings.php';

$token = sanitize_text($_POST['token'] ?? ($_GET['token'] ?? ''));
$error = '';
$done = false;
$valid_user = password_reset_find($token);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf()) {
        $error = 'CSRF token tidak valid. Muat ulang halaman dan coba lagi.';
    } elseif ($valid_user === null) {
        $error = 'Tautan reset tidak valid atau sudah kedaluwarsa.';
    } else {
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        if (strlen($new) < PASSWORD_MIN_LENGTH) {
            $error = 'Password minimal ' . PASSWORD_MIN_LENGTH . ' karakter.';
        } elseif ($new !== $confirm) {
            $error = 'Konfirmasi password tidak cocok.';
        } else {
            $result = password_reset_apply($token, $new);
            if ($result['ok']) {
                $done = true;
            } else {
                $error = $result['error'];
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Reset Password — <?= e(get_setting('site_title', 'Ringan CMS')) ?></title>
<link rel="stylesheet" href="<?= e(BASE_URL . '/admin/assets/css/admin.css') ?>">
</head>
<body class="login-body">
<div class="login-card">
  <div class="login-brand"><?= e(get_setting('site_title', 'Ringan CMS')) ?></div>

  <?php if ($done): ?>
    <div class="alert alert-success">Password berhasil diganti. Silakan login dengan password baru.</div>
    <a class="btn btn-primary btn-block" href="<?= e(admin_url('login')) ?>">Ke Halaman Login</a>
  <?php elseif ($valid_user === null): ?>
    <div class="alert alert-error">Tautan reset tidak valid atau sudah kedaluwarsa. Minta tautan baru kepada superadmin.</div>
    <a class="btn btn-block" href="<?= e(admin_url('login')) ?>">Kembali ke Login</a>
  <?php else: ?>
    <p class="login-tagline">Reset password untuk <strong>@<?= e((string) $valid_user['username']) ?></strong></p>
    <?php if ($error !== ''): ?>
      <div class="alert alert-error"><?= e($error) ?></div>
    <?php endif; ?>
    <form method="post" action="<?= e(admin_url('reset-password')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="token" value="<?= e($token) ?>">
      <div class="form-group">
        <label for="new_password">Password Baru</label>
        <input type="password" id="new_password" name="new_password" required minlength="8" autocomplete="new-password">
      </div>
      <div class="form-group">
        <label for="confirm_password">Ulangi Password Baru</label>
        <input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password">
      </div>
      <button type="submit" class="btn btn-primary btn-block">Simpan Password Baru</button>
    </form>
  <?php endif; ?>
</div>
</body>
</html>
