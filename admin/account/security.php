<?php
/**
 * Keamanan akun: aktifkan / matikan 2FA TOTP + recovery code.
 *
 * Alur enroll: minta secret → tampilkan otpauth:// + secret (dikelompokkan) →
 * user memasukkan satu kode → baru totp_enabled = 1. Recovery code ditampilkan
 * SEKALI dan hanya hash-nya yang disimpan.
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__, 2));
}
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/auth.php';
require_once APP_ROOT . '/includes/response.php';
require_once APP_ROOT . '/includes/totp.php';
require_once APP_ROOT . '/includes/password_reset.php';
require_once APP_ROOT . '/includes/audit_log.php';
require_once APP_ROOT . '/admin/partials/header.php';
require_once APP_ROOT . '/admin/partials/footer.php';

$user = require_login();
$user_id = (int) $user['id'];
$supported = user_security_supported();

$errors = [];
$pending_secret = (string) ($_SESSION['totp_pending_secret'] ?? '');
$show_recovery = $_SESSION['totp_show_recovery'] ?? null;
unset($_SESSION['totp_show_recovery']);

function security_load_user(int $user_id): ?array
{
    $stmt = get_db()->prepare(
        'SELECT id, username, totp_secret, totp_enabled, totp_recovery_hash FROM users WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$user_id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $supported) {
    require_csrf();
    $action = sanitize_text($_POST['action'] ?? '');
    $current = security_load_user($user_id);

    if ($action === 'start' && $current !== null && (int) $current['totp_enabled'] === 0) {
        $_SESSION['totp_pending_secret'] = totp_generate_secret();
        redirect_admin('account/security');
    }

    if ($action === 'confirm' && $pending_secret !== '') {
        $code = sanitize_text($_POST['code'] ?? '');
        if (!totp_verify($pending_secret, $code)) {
            $errors['code'] = 'Kode tidak cocok. Pastikan jam perangkat benar, lalu coba lagi.';
        } else {
            $codes = totp_recovery_generate(8);
            get_db()->prepare(
                'UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_recovery_hash = ? WHERE id = ?'
            )->execute([$pending_secret, totp_recovery_hash($codes), $user_id]);
            unset($_SESSION['totp_pending_secret']);
            $_SESSION['totp_show_recovery'] = $codes;
            log_audit('totp_enabled', 'users', (string) $user_id, $user_id);
            flash_set('success', '2FA aktif. Simpan recovery code di tempat aman — hanya ditampilkan sekali.');
            redirect_admin('account/security');
        }
    }

    if ($action === 'disable' && $current !== null) {
        // Matikan 2FA wajib konfirmasi password (anti session hijack).
        $password = (string) ($_POST['password'] ?? '');
        $stmt = get_db()->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$user_id]);
        $hash = $stmt->fetchColumn();
        if (!is_string($hash) || !password_verify($password, $hash)) {
            $errors['password'] = 'Password salah. 2FA tidak dimatikan.';
        } else {
            get_db()->prepare(
                'UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_recovery_hash = NULL WHERE id = ?'
            )->execute([$user_id]);
            log_audit('totp_disabled', 'users', (string) $user_id, $user_id);
            flash_set('success', '2FA dimatikan.');
            redirect_admin('account/security');
        }
    }

    if ($action === 'recovery' && $current !== null && (int) $current['totp_enabled'] === 1) {
        $password = (string) ($_POST['password'] ?? '');
        $stmt = get_db()->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$user_id]);
        $hash = $stmt->fetchColumn();
        if (!is_string($hash) || !password_verify($password, $hash)) {
            $errors['password'] = 'Password salah. Recovery code tidak dibuat ulang.';
        } else {
            $codes = totp_recovery_generate(8);
            get_db()->prepare('UPDATE users SET totp_recovery_hash = ? WHERE id = ?')
                ->execute([totp_recovery_hash($codes), $user_id]);
            $_SESSION['totp_show_recovery'] = $codes;
            log_audit('totp_recovery_regenerated', 'users', (string) $user_id, $user_id);
            flash_set('success', 'Recovery code baru dibuat. Yang lama tidak berlaku lagi.');
            redirect_admin('account/security');
        }
    }
}

$row = $supported ? security_load_user($user_id) : null;
$enabled = $row !== null && (int) $row['totp_enabled'] === 1;
$remaining = $row !== null ? totp_recovery_remaining((string) ($row['totp_recovery_hash'] ?? '')) : 0;

admin_header('Akun: Keamanan (2FA)', 'account');
?>
<?php if (!$supported): ?>
  <div class="alert alert-error">Kolom keamanan akun belum ada. Jalankan migrasi 017 lewat menu <strong>Updates</strong>.</div>
<?php endif; ?>

<?php if (is_array($show_recovery) && $show_recovery !== []): ?>
  <div class="card">
    <h2 class="section-title">Recovery Code (tampil sekali)</h2>
    <p class="muted">Simpan 8 kode ini di tempat aman. Setiap kode hanya bisa dipakai satu kali untuk login bila
      aplikasi authenticator tidak tersedia.</p>
    <pre class="code-block"><?php foreach ($show_recovery as $rc): ?><?= e((string) $rc) . "\n" ?><?php endforeach; ?></pre>
  </div>
<?php endif; ?>

<?php if ($supported && !$enabled && $pending_secret === ''): ?>
  <div class="card">
    <h2 class="section-title">2FA Belum Aktif</h2>
    <p class="muted">Dengan 2FA, login membutuhkan password <em>dan</em> kode 6 digit dari aplikasi
      authenticator (Google Authenticator, Aegis, 1Password, dsb).</p>
    <form method="post" action="<?= e(admin_url('account/security')) ?>" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="start">
      <button type="submit" class="btn btn-primary">Mulai Aktifkan 2FA</button>
    </form>
  </div>
<?php endif; ?>

<?php if ($supported && !$enabled && $pending_secret !== ''): ?>
  <div class="card">
    <h2 class="section-title">Langkah 2: Konfirmasi Kode</h2>
    <?= render_errors($errors) ?>
    <p class="muted">Tambahkan akun ini di aplikasi authenticator dengan secret berikut (masukkan manual,
      tanpa spasi):</p>
    <pre class="code-block"><?= e(totp_secret_display($pending_secret)) ?></pre>
    <p class="muted">Atau gunakan URI berikut bila aplikasi mendukung tempel URI:</p>
    <pre class="code-block"><?= e(totp_uri($pending_secret, (string) $user['username'])) ?></pre>
    <form method="post" action="<?= e(admin_url('account/security')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="confirm">
      <div class="form-group">
        <label for="code">Kode 6 digit dari aplikasi</label>
        <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required
               maxlength="6" pattern="[0-9]{6}" placeholder="123456">
      </div>
      <button type="submit" class="btn btn-primary">Aktifkan 2FA</button>
      <a class="btn" href="<?= e(admin_url('account/security')) ?>">Batal</a>
    </form>
  </div>
<?php endif; ?>

<?php if ($supported && $enabled): ?>
  <div class="card">
    <h2 class="section-title">2FA Aktif</h2>
    <p class="muted">Login membutuhkan kode dari aplikasi authenticator. Recovery code tersisa:
      <strong><?= (int) $remaining ?></strong> dari 8.</p>
    <?= render_errors($errors) ?>
    <div class="grid-2">
      <form method="post" action="<?= e(admin_url('account/security')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="recovery">
        <div class="form-group">
          <label for="password_recovery">Password (untuk membuat recovery code baru)</label>
          <input type="password" id="password_recovery" name="password" required autocomplete="current-password">
        </div>
        <button type="submit" class="btn">Buat Ulang Recovery Code</button>
      </form>
      <form method="post" action="<?= e(admin_url('account/security')) ?>"
            data-confirm="Matikan 2FA? Akun hanya akan dilindungi password.">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="disable">
        <div class="form-group">
          <label for="password_disable">Password (untuk mematikan 2FA)</label>
          <input type="password" id="password_disable" name="password" required autocomplete="current-password">
        </div>
        <button type="submit" class="btn btn-danger">Matikan 2FA</button>
      </form>
    </div>
  </div>
<?php endif; ?>

<div class="card">
  <h2 class="section-title">Catatan</h2>
  <ul class="muted">
    <li>Secret TOTP tidak pernah dikirim ke API dan tidak ikut tampil di halaman lain.</li>
    <li>Recovery code disimpan sebagai hash Argon2id dan hangus setelah dipakai.</li>
    <li>Kode salah berulang mengikuti batas percobaan login yang sama (anti brute-force).</li>
    <li>Semua perubahan dicatat di audit log.</li>
  </ul>
</div>
<?php
admin_footer();
