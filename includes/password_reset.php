<?php
/**
 * Reset password tanpa SMTP.
 *
 * Dua jalur:
 *  1. CLI  — php bin/user.php reset-password --email=... (password acak dicetak,
 *            akun ditandai must_change_password).
 *  2. Admin — buat tautan sekali pakai (TTL 30 menit) yang dikirim manual.
 *            Yang disimpan hanya SHA-256 token, bukan token aslinya.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit_log.php';

const PASSWORD_RESET_TTL = 1800; // 30 menit
const PASSWORD_MIN_LENGTH = 8;

/**
 * Apakah kolom keamanan akun sudah ada (migrasi 017 diterapkan)?
 */
function user_security_supported(): bool
{
    static $supported = null;
    if ($supported !== null) {
        return $supported;
    }
    try {
        $stmt = get_db()->query("SHOW COLUMNS FROM users LIKE 'totp_enabled'");
        $supported = $stmt->fetch() !== false;
    } catch (Throwable $e) {
        $supported = false;
    }
    return $supported;
}

/**
 * Password acak yang mudah dibaca ulang dari terminal.
 */
function password_generate_random(int $length = 20): string
{
    $alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < max(12, $length); $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/**
 * Buat token reset sekali pakai. Token asli dikembalikan SEKALI ke pemanggil.
 *
 * @return array{ok:bool,token?:string,expires_at?:string,error?:string}
 */
function password_reset_create_token(int $user_id): array
{
    if (!user_security_supported()) {
        return ['ok' => false, 'error' => 'Kolom keamanan akun belum ada. Jalankan migrasi 017.'];
    }
    $db = get_db();
    $stmt = $db->prepare('SELECT id, username FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    if (!$user) {
        return ['ok' => false, 'error' => 'User tidak ditemukan atau nonaktif.'];
    }

    $token = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', time() + PASSWORD_RESET_TTL);
    $db->prepare('UPDATE users SET reset_token_hash = ?, reset_expires_at = ? WHERE id = ?')
        ->execute([hash('sha256', $token), $expires, $user_id]);
    log_audit('create_password_reset_link', 'users', (string) $user_id, password_actor_id());
    return ['ok' => true, 'token' => $token, 'expires_at' => $expires];
}

function password_actor_id(): ?int
{
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])) {
        return (int) $_SESSION['user_id'];
    }
    return null;
}

/**
 * Cari user dari token reset. Null bila token salah/kedaluwarsa/nonaktif.
 */
function password_reset_find(string $token): ?array
{
    $token = trim($token);
    if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token) || !user_security_supported()) {
        return null;
    }
    $stmt = get_db()->prepare(
        'SELECT id, username, email, role, must_change_password, reset_expires_at
         FROM users
         WHERE reset_token_hash = ? AND is_active = 1
           AND reset_expires_at IS NOT NULL AND reset_expires_at > ?
         LIMIT 1'
    );
    $stmt->execute([hash('sha256', $token), date('Y-m-d H:i:s')]);
    $user = $stmt->fetch();
    return $user ?: null;
}

/**
 * Simpan password baru dari token reset (token langsung dimatikan).
 *
 * @return array{ok:bool,error?:string,user?:array}
 */
function password_reset_apply(string $token, string $new_password): array
{
    if (strlen($new_password) < PASSWORD_MIN_LENGTH) {
        return ['ok' => false, 'error' => 'Password minimal ' . PASSWORD_MIN_LENGTH . ' karakter.'];
    }
    $user = password_reset_find($token);
    if ($user === null) {
        return ['ok' => false, 'error' => 'Tautan reset tidak valid atau sudah kedaluwarsa.'];
    }
    get_db()->prepare(
        'UPDATE users SET password_hash = ?, reset_token_hash = NULL, reset_expires_at = NULL,
         must_change_password = 0 WHERE id = ?'
    )->execute([hash_password($new_password), (int) $user['id']]);
    log_audit('password_reset', 'users', (string) $user['id'], (int) $user['id']);
    return ['ok' => true, 'user' => $user];
}

/**
 * Reset password langsung (CLI/superadmin): password baru + wajib ganti saat login.
 *
 * @return array{ok:bool,password?:string,error?:string,user?:array}
 */
function password_reset_force(int $user_id, ?string $password = null): array
{
    if (!user_security_supported()) {
        return ['ok' => false, 'error' => 'Kolom keamanan akun belum ada. Jalankan migrasi 017.'];
    }
    $db = get_db();
    $stmt = $db->prepare('SELECT id, username, email FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    if (!$user) {
        return ['ok' => false, 'error' => 'User tidak ditemukan.'];
    }
    $password = $password !== null && $password !== '' ? $password : password_generate_random();
    if (strlen($password) < PASSWORD_MIN_LENGTH) {
        return ['ok' => false, 'error' => 'Password minimal ' . PASSWORD_MIN_LENGTH . ' karakter.'];
    }
    $db->prepare(
        'UPDATE users SET password_hash = ?, must_change_password = 1,
         reset_token_hash = NULL, reset_expires_at = NULL WHERE id = ?'
    )->execute([hash_password($password), $user_id]);
    log_audit('password_reset_force', 'users', (string) $user_id, password_actor_id());
    return ['ok' => true, 'password' => $password, 'user' => $user];
}

/**
 * Ganti password sendiri (wajib password lama).
 *
 * @return array{ok:bool,error?:string}
 */
function password_change_self(int $user_id, string $current, string $new_password): array
{
    $stmt = get_db()->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$user_id]);
    $hash = $stmt->fetchColumn();
    if (!is_string($hash) || !password_verify($current, $hash)) {
        return ['ok' => false, 'error' => 'Password saat ini salah.'];
    }
    if (strlen($new_password) < PASSWORD_MIN_LENGTH) {
        return ['ok' => false, 'error' => 'Password baru minimal ' . PASSWORD_MIN_LENGTH . ' karakter.'];
    }
    if ($new_password === $current) {
        return ['ok' => false, 'error' => 'Password baru harus berbeda dari password saat ini.'];
    }
    get_db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
        ->execute([hash_password($new_password), $user_id]);
    log_audit('password_change', 'users', (string) $user_id, $user_id);
    return ['ok' => true];
}
