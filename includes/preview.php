<?php
/**
 * Preview token untuk entri yang belum terbit.
 *
 * Token bertanda tangan HMAC-SHA256, tanpa tabel/kolom database:
 *   base64url("<entry_id>.<exp>") . "." . base64url(HMAC(payload, JWT_SECRET))
 *
 * Token hanya membuka SATU entri, hanya untuk GET, dan tidak pernah membuka
 * entri di Trash. Karena tidak disimpan, tidak ada data token yang bisa bocor
 * lewat backup atau query yang lupa memfilter.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/validation.php';

const PREVIEW_TTL_MAX = 604800; // 7 hari

function preview_ttl(): int
{
    $raw = env('PREVIEW_TTL', '');
    if ($raw === '') {
        $raw = get_setting('preview_ttl', '3600');
    }
    $ttl = (int) $raw;
    return max(60, min(PREVIEW_TTL_MAX, $ttl > 0 ? $ttl : 3600));
}

function preview_b64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function preview_b64url_decode(string $data): string|false
{
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function preview_signature(string $payload): string
{
    return hash_hmac('sha256', $payload, JWT_SECRET, true);
}

/**
 * Buat token preview. Mengembalikan string kosong bila JWT_SECRET belum diisi
 * (tanpa secret, tanda tangan tidak bermakna).
 */
function preview_token_create(int $entry_id, ?int $ttl = null): string
{
    if (JWT_SECRET === '' || $entry_id <= 0) {
        return '';
    }
    $ttl = $ttl ?? preview_ttl();
    $ttl = max(60, min(PREVIEW_TTL_MAX, $ttl));
    $payload = $entry_id . '.' . (time() + $ttl);
    return preview_b64url_encode($payload) . '.' . preview_b64url_encode(preview_signature($payload));
}

/**
 * Verifikasi token untuk satu entri.
 *
 * @return string 'ok' | 'expired' | 'invalid'
 */
function preview_token_check(string $token, int $entry_id): string
{
    if (JWT_SECRET === '' || $token === '' || $entry_id <= 0) {
        return 'invalid';
    }
    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return 'invalid';
    }
    $payload = preview_b64url_decode($parts[0]);
    $signature = preview_b64url_decode($parts[1]);
    if ($payload === false || $signature === false || $payload === '') {
        return 'invalid';
    }
    if (!hash_equals(preview_signature($payload), $signature)) {
        return 'invalid';
    }
    $claims = explode('.', $payload);
    if (count($claims) !== 2 || !ctype_digit($claims[0]) || !ctype_digit($claims[1])) {
        return 'invalid';
    }
    if ((int) $claims[0] !== $entry_id) {
        return 'invalid';
    }
    if ((int) $claims[1] < time()) {
        return 'expired';
    }
    return 'ok';
}

/**
 * URL preview untuk frontend: {preview_base_url}?token=...&type=...&id=...
 * Mengembalikan string kosong bila belum dikonfigurasi.
 */
function preview_url_for(array $entry, array $ct): string
{
    $base = trim(get_setting('preview_base_url', ''));
    if ($base === '') {
        return '';
    }
    $token = preview_token_create((int) ($entry['id'] ?? 0));
    if ($token === '') {
        return '';
    }
    $sep = str_contains($base, '?') ? '&' : '?';
    return $base . $sep
        . 'token=' . rawurlencode($token)
        . '&type=' . rawurlencode((string) ($ct['slug'] ?? ''))
        . '&id=' . (int) ($entry['id'] ?? 0);
}
