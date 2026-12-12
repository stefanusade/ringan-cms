<?php
/**
 * Slug entri: pembuatan, penjaminan keunikan per content type, resolusi, backfill.
 *
 * Slug adalah kontrak URL frontend. Karena itu slug TIDAK berubah otomatis saat
 * judul diubah — hanya berubah bila user mengubahnya sendiri.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/content_types.php';
require_once __DIR__ . '/validation.php';

const ENTRY_SLUG_MAX = 100; // sesuai validate_slug(): maksimal 100 karakter

/**
 * Ubah teks bebas menjadi slug [a-z0-9-].
 */
function slugify(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (function_exists('transliterator_transliterate')) {
        $ascii = @transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $value);
        if (is_string($ascii) && $ascii !== '') {
            $value = $ascii;
        }
    }
    $value = mb_strtolower($value, 'UTF-8');
    $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
    $value = preg_replace('/-{2,}/', '-', $value) ?? $value;
    $value = trim($value, '-');
    return mb_substr($value, 0, ENTRY_SLUG_MAX);
}

/**
 * Field sumber slug untuk sebuah content type.
 * Prioritas: content_types.slug_source, lalu field teks pertama.
 */
function entry_slug_source_field(array $ct, array $fields): ?array
{
    $source = trim((string) ($ct['slug_source'] ?? ''));
    if ($source !== '') {
        foreach ($fields as $field) {
            if (($field['field_key'] ?? '') === $source) {
                return $field;
            }
        }
    }
    foreach ($fields as $field) {
        if (in_array($field['field_type'] ?? '', ['text', 'textarea'], true)) {
            return $field;
        }
    }
    return null;
}

/**
 * Nilai dasar slug dari data entri (judul/field sumber).
 */
function entry_slug_base(array $ct, array $data, array $fields): string
{
    $field = entry_slug_source_field($ct, $fields);
    if ($field === null) {
        return '';
    }
    $value = $data[$field['field_key']] ?? '';
    if (is_array($value)) {
        $value = reset($value);
    }
    return slugify((string) $value);
}

/**
 * Pastikan slug unik di dalam satu content type. Duplikat diberi sufiks -2, -3, ...
 */
function slug_unique(int $content_type_id, string $base, ?int $exclude_id = null): string
{
    $base = slugify($base);
    if ($base === '') {
        $base = 'entry';
    }
    $candidate = $base;
    $i = 2;
    while (entry_slug_exists($content_type_id, $candidate, $exclude_id)) {
        $suffix = '-' . $i;
        $candidate = mb_substr($base, 0, ENTRY_SLUG_MAX - strlen($suffix)) . $suffix;
        $i++;
        if ($i > 10000) {
            $candidate = mb_substr($base, 0, ENTRY_SLUG_MAX - 14) . '-' . bin2hex(random_bytes(5));
            break;
        }
    }
    return $candidate;
}

function entry_slug_exists(int $content_type_id, string $slug, ?int $exclude_id = null): bool
{
    $sql = 'SELECT COUNT(*) FROM content_entries WHERE content_type_id = ? AND slug = ?';
    $params = [$content_type_id, $slug];
    if ($exclude_id !== null) {
        $sql .= ' AND id <> ?';
        $params[] = $exclude_id;
    }
    $stmt = get_db()->prepare($sql);
    $stmt->execute($params);
    return ((int) $stmt->fetchColumn()) > 0;
}

/**
 * Siapkan slug final untuk disimpan.
 * $requested kosong → dibuat dari field sumber. Mengembalikan null bila tidak
 * ada dasar yang bisa dipakai (mis. judul kosong dan tidak ada field teks).
 */
function entry_slug_prepare(int $content_type_id, ?string $requested, array $data, array $fields, array $ct, ?int $exclude_id = null): ?string
{
    $requested = slugify((string) $requested);
    $base = $requested !== '' ? $requested : entry_slug_base($ct, $data, $fields);
    if ($base === '') {
        return null;
    }
    return slug_unique($content_type_id, $base, $exclude_id);
}

/**
 * Cari entri berdasarkan slug DI DALAM content type tertentu (anti-IDOR).
 */
function entry_slug_resolve(int $content_type_id, string $slug): ?array
{
    $slug = trim($slug);
    if ($slug === '') {
        return null;
    }
    $stmt = get_db()->prepare(
        'SELECT * FROM content_entries WHERE content_type_id = ? AND slug = ? LIMIT 1'
    );
    $stmt->execute([$content_type_id, $slug]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Isi slug untuk entri lama yang belum punya slug.
 *
 * @return array{updated:int,skipped:int,collisions:int}
 */
function entry_slug_backfill(?int $content_type_id = null): array
{
    $db = get_db();
    $stats = ['updated' => 0, 'skipped' => 0, 'collisions' => 0];

    if ($content_type_id !== null) {
        $stmt = $db->prepare('SELECT * FROM content_types WHERE id = ?');
        $stmt->execute([$content_type_id]);
        $types = $stmt->fetchAll();
    } else {
        $types = $db->query('SELECT * FROM content_types ORDER BY id ASC')->fetchAll();
    }

    $select = $db->prepare(
        "SELECT * FROM content_entries
         WHERE content_type_id = ? AND (slug IS NULL OR slug = '')
         ORDER BY id ASC"
    );
    $update = $db->prepare('UPDATE content_entries SET slug = ? WHERE id = ?');

    foreach ($types as $ct) {
        $fields = get_fields((int) $ct['id']);
        $select->execute([(int) $ct['id']]);
        foreach ($select->fetchAll() as $entry) {
            $data = json_decode((string) ($entry['data'] ?? '{}'), true);
            $data = is_array($data) ? $data : [];
            $base = entry_slug_base($ct, $data, $fields);
            if ($base === '') {
                $stats['skipped']++;
                continue;
            }
            $slug = slug_unique((int) $ct['id'], $base, (int) $entry['id']);
            if ($slug !== $base) {
                $stats['collisions']++;
            }
            $update->execute([$slug, (int) $entry['id']]);
            $stats['updated']++;
        }
    }
    return $stats;
}
