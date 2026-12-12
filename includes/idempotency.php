<?php
/**
 * Idempotency-Key untuk POST API (F10).
 *
 * Klien yang retry POST karena timeout mengirim header `Idempotency-Key`.
 * Key yang sama dalam 24 jam mengembalikan entry_id yang sama (HTTP 200),
 * bukan membuat entri ganda.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

const IDEMPOTENCY_TTL_HOURS = 24;

/**
 * Apakah tabel idempotency_keys sudah ada (migrasi 018 diterapkan)?
 */
function idempotency_supported(): bool
{
    static $supported = null;
    if ($supported !== null) {
        return $supported;
    }
    try {
        $supported = get_db()->query('SELECT 1 FROM idempotency_keys LIMIT 1') !== false;
    } catch (Throwable $e) {
        $supported = false;
    }
    return $supported;
}

/**
 * Ambil header Idempotency-Key yang valid. Null = klien tidak memakainya.
 */
function idempotency_request_key(): ?string
{
    $key = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    if ($key === '') {
        return null;
    }
    if (!preg_match('/^[\x21-\x7E]{8,255}$/', $key)) {
        json_error(
            'validation_error',
            'Header Idempotency-Key tidak valid (8–255 karakter ASCII tanpa spasi).',
            400
        );
    }
    return $key;
}

function idempotency_hash(string $key): string
{
    return hash('sha256', $key);
}

/**
 * Cari entri yang sudah dibuat dengan key ini (dalam TTL).
 */
function idempotency_lookup(string $key, int $content_type_id): ?array
{
    if (!idempotency_supported()) {
        return null;
    }
    $stmt = get_db()->prepare(
        'SELECT entry_id FROM idempotency_keys
         WHERE key_hash = ? AND content_type_id = ?
           AND created_at > (NOW() - INTERVAL ? HOUR) LIMIT 1'
    );
    $stmt->execute([idempotency_hash($key), $content_type_id, IDEMPOTENCY_TTL_HOURS]);
    $row = $stmt->fetch();
    return $row !== false && $row['entry_id'] !== null ? $row : null;
}

/**
 * Simpan key → entry. Key pertama yang menang (COALESCE), jadi retry paralel
 * tidak menimpa pemetaan yang sudah ada.
 */
function idempotency_store(string $key, int $content_type_id, int $entry_id): void
{
    if (!idempotency_supported()) {
        return;
    }
    $stmt = get_db()->prepare(
        'INSERT INTO idempotency_keys (key_hash, content_type_id, entry_id)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE entry_id = COALESCE(entry_id, VALUES(entry_id))'
    );
    $stmt->execute([idempotency_hash($key), $content_type_id, $entry_id]);

    if (random_int(1, 50) === 1) {
        get_db()->exec('DELETE FROM idempotency_keys WHERE created_at < (NOW() - INTERVAL 7 DAY)');
    }
}
