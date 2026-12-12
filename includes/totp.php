<?php
/**
 * TOTP (RFC 6238) tanpa dependency: HMAC-SHA1, 6 digit, periode 30 detik.
 *
 * Dipakai untuk 2FA admin. Secret disimpan apa adanya (dibutuhkan untuk
 * verifikasi), recovery code disimpan sebagai hash Argon2id.
 */

declare(strict_types=1);

const TOTP_DIGITS = 6;
const TOTP_PERIOD = 30;
const TOTP_WINDOW = 1; // toleransi ±1 langkah (30 detik) untuk clock drift

/**
 * Alfabet base32 RFC 4648 (tanpa padding).
 */
function totp_base32_alphabet(): string
{
    return 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
}

function totp_base32_encode(string $data): string
{
    $alphabet = totp_base32_alphabet();
    $bits = '';
    $out = '';
    $len = strlen($data);
    for ($i = 0; $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
    }
    foreach (str_split($bits, 5) as $chunk) {
        $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        $out .= $alphabet[bindec($chunk)];
    }
    return $out;
}

function totp_base32_decode(string $encoded): string
{
    $alphabet = totp_base32_alphabet();
    $encoded = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $encoded) ?? '');
    if ($encoded === '') {
        return '';
    }
    $bits = '';
    $len = strlen($encoded);
    for ($i = 0; $i < $len; $i++) {
        $pos = strpos($alphabet, $encoded[$i]);
        if ($pos === false) {
            continue;
        }
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) < 8) {
            break;
        }
        $out .= chr(bindec($byte));
    }
    return $out;
}

/**
 * Secret acak 160-bit (standar RFC 4226), ditampilkan sebagai base32.
 */
function totp_generate_secret(): string
{
    return totp_base32_encode(random_bytes(20));
}

/**
 * Kode TOTP untuk satu langkah waktu.
 */
function totp_code_at(string $secret, int $timestamp, int $digits = TOTP_DIGITS, int $period = TOTP_PERIOD): string
{
    $key = totp_base32_decode($secret);
    if ($key === '') {
        return '';
    }
    $counter = intdiv($timestamp, $period);
    $binary = pack('N*', 0) . pack('N*', $counter);
    $hash = hash_hmac('sha1', $binary, $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $part = substr($hash, $offset, 4);
    $value = unpack('N', $part)[1] & 0x7fffffff;
    return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

/**
 * Verifikasi kode dengan toleransi clock drift.
 */
function totp_verify(string $secret, string $code, int $window = TOTP_WINDOW): bool
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($code) !== TOTP_DIGITS || $secret === '') {
        return false;
    }
    $now = time();
    for ($i = -$window; $i <= $window; $i++) {
        $expected = totp_code_at($secret, $now + ($i * TOTP_PERIOD));
        if ($expected !== '' && hash_equals($expected, $code)) {
            return true;
        }
    }
    return false;
}

/**
 * URI otpauth:// untuk dimasukkan manual ke aplikasi authenticator.
 */
function totp_uri(string $secret, string $account, string $issuer = 'Ringan CMS'): string
{
    $label = rawurlencode($issuer) . ':' . rawurlencode($account);
    return 'otpauth://totp/' . $label
        . '?secret=' . rawurlencode($secret)
        . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=' . TOTP_DIGITS . '&period=' . TOTP_PERIOD;
}

/**
 * Secret ditampilkan berkelompok 4 karakter agar mudah diketik manual.
 */
function totp_secret_display(string $secret): string
{
    return trim(chunk_split($secret, 4, ' '));
}

/**
 * 8 recovery code sekali pakai, format xxxx-xxxx.
 *
 * @return array<int,string>
 */
function totp_recovery_generate(int $count = 8): array
{
    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $raw = strtolower(bin2hex(random_bytes(4)));
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }
    return $codes;
}

/**
 * Hash semua recovery code untuk disimpan (Argon2id).
 *
 * @param array<int,string> $codes
 */
function totp_recovery_hash(array $codes): string
{
    $hashes = [];
    foreach ($codes as $code) {
        $hashes[] = password_hash(strtolower(trim($code)), PASSWORD_ARGON2ID);
    }
    return json_encode($hashes, JSON_UNESCAPED_SLASHES) ?: '[]';
}

/**
 * Cek satu recovery code. Mengembalikan sisa hash yang belum terpakai (null
 * bila kode tidak cocok) — kode yang cocok otomatis dibuang dari daftar.
 *
 * @return array{ok:bool,remaining:string}
 */
function totp_recovery_consume(string $stored, string $code): array
{
    $code = strtolower(trim($code));
    $hashes = json_decode($stored !== '' ? $stored : '[]', true);
    if (!is_array($hashes) || $code === '') {
        return ['ok' => false, 'remaining' => $stored];
    }
    foreach ($hashes as $index => $hash) {
        if (!is_string($hash)) {
            continue;
        }
        if (password_verify($code, $hash)) {
            unset($hashes[$index]);
            return [
                'ok' => true,
                'remaining' => json_encode(array_values($hashes), JSON_UNESCAPED_SLASHES) ?: '[]',
            ];
        }
    }
    return ['ok' => false, 'remaining' => $stored];
}

function totp_recovery_remaining(string $stored): int
{
    $hashes = json_decode($stored !== '' ? $stored : '[]', true);
    return is_array($hashes) ? count($hashes) : 0;
}
