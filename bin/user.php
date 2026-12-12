<?php
/**
 * Utilitas user lewat CLI (tanpa SMTP, tanpa web).
 *
 *   php bin/user.php list
 *   php bin/user.php create --username=editor --email=editor@contoh.com --role=editor
 *   php bin/user.php reset-password --email=user@contoh.com [--password=...]
 *   php bin/user.php disable-2fa --email=user@contoh.com
 *
 * reset-password mencetak password acak ke terminal dan menandai akun wajib
 * ganti password saat login berikutnya.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Perintah ini hanya boleh dijalankan dari CLI.\n");
}

define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/auth.php';
require_once APP_ROOT . '/includes/password_reset.php';
require_once APP_ROOT . '/includes/validation.php';

$args = array_slice($argv, 1);
$command = $args[0] ?? '';
$options = [];
foreach (array_slice($args, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    }
}

function user_cli_find(string $email): ?array
{
    $stmt = get_db()->prepare('SELECT id, username, email, role, is_active FROM users WHERE email = ? OR username = ? LIMIT 1');
    $stmt->execute([$email, $email]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function user_cli_usage(): void
{
    echo "Pemakaian:\n";
    echo "  php bin/user.php list\n";
    echo "  php bin/user.php create --username=NAME --email=EMAIL --role=editor [--password=PASS]\n";
    echo "  php bin/user.php reset-password --email=EMAIL [--password=PASS]\n";
    echo "  php bin/user.php disable-2fa --email=EMAIL\n";
}

switch ($command) {
    case 'list':
        $rows = get_db()->query('SELECT id, username, email, role, is_active FROM users ORDER BY id ASC')->fetchAll();
        foreach ($rows as $row) {
            printf(
                "#%d %-20s %-30s %-11s %s\n",
                (int) $row['id'],
                (string) $row['username'],
                (string) $row['email'],
                (string) $row['role'],
                $row['is_active'] ? 'aktif' : 'nonaktif'
            );
        }
        exit(0);

    case 'create':
        $username = trim((string) ($options['username'] ?? ''));
        $email = trim((string) ($options['email'] ?? ''));
        $role = trim((string) ($options['role'] ?? 'editor'));
        $password = (string) ($options['password'] ?? '');
        if ($username === '' || $email === '') {
            fwrite(STDERR, "Username dan email wajib diisi.\n");
            user_cli_usage();
            exit(1);
        }
        if (!validate_username($username)) {
            fwrite(STDERR, "Username tidak valid (huruf, angka, titik, garis bawah, strip).\n");
            exit(1);
        }
        if (!validate_email($email)) {
            fwrite(STDERR, "Email tidak valid.\n");
            exit(1);
        }
        if (!in_array($role, ['superadmin', 'editor', 'viewer'], true)) {
            fwrite(STDERR, "Role harus superadmin, editor, atau viewer.\n");
            exit(1);
        }
        $password = $password !== '' ? $password : password_generate_random();
        if (strlen($password) < PASSWORD_MIN_LENGTH) {
            fwrite(STDERR, 'Password minimal ' . PASSWORD_MIN_LENGTH . " karakter.\n");
            exit(1);
        }
        try {
            get_db()->prepare(
                'INSERT INTO users (username, email, password_hash, role, is_active) VALUES (?, ?, ?, ?, 1)'
            )->execute([$username, $email, hash_password($password), $role]);
        } catch (Throwable $e) {
            fwrite(STDERR, "Gagal membuat user: " . $e->getMessage() . "\n");
            exit(1);
        }
        echo "User dibuat: @{$username} ({$role})\n";
        echo "Password: {$password}\n";
        echo "Simpan password ini sekarang — tidak ditampilkan lagi.\n";
        exit(0);

    case 'reset-password':
        $target = trim((string) ($options['email'] ?? ''));
        if ($target === '') {
            fwrite(STDERR, "--email wajib diisi.\n");
            exit(1);
        }
        $user = user_cli_find($target);
        if ($user === null) {
            fwrite(STDERR, "User tidak ditemukan: {$target}\n");
            exit(1);
        }
        $result = password_reset_force((int) $user['id'], (string) ($options['password'] ?? ''));
        if (!$result['ok']) {
            fwrite(STDERR, 'Gagal: ' . $result['error'] . "\n");
            exit(1);
        }
        echo "Password untuk @{$user['username']} ({$user['email']}) direset.\n";
        echo "Password baru: {$result['password']}\n";
        echo "Akun wajib mengganti password saat login berikutnya.\n";
        exit(0);

    case 'disable-2fa':
        $target = trim((string) ($options['email'] ?? ''));
        if ($target === '') {
            fwrite(STDERR, "--email wajib diisi.\n");
            exit(1);
        }
        $user = user_cli_find($target);
        if ($user === null) {
            fwrite(STDERR, "User tidak ditemukan: {$target}\n");
            exit(1);
        }
        if (!user_security_supported()) {
            fwrite(STDERR, "Kolom keamanan akun belum ada. Jalankan migrasi 017.\n");
            exit(1);
        }
        get_db()->prepare('UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_recovery_hash = NULL WHERE id = ?')
            ->execute([(int) $user['id']]);
        log_audit('totp_disabled_cli', 'users', (string) $user['id'], null);
        echo "2FA dimatikan untuk @{$user['username']}. Password tetap berlaku.\n";
        exit(0);

    default:
        user_cli_usage();
        exit($command === '' ? 0 : 1);
}
