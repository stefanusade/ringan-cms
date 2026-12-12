<?php
/**
 * Revisi entri: snapshot sebelum update + rollback.
 *
 * Snapshot diambil SEBELUM data ditimpa, hanya bila isi data benar-benar
 * berubah. Revisi tidak pernah diekspos ke API publik (data lama bisa berisi
 * konten yang sudah ditarik dari publikasi).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/content_entries.php';

/**
 * Apakah tabel entry_revisions sudah ada (migrasi 013 diterapkan)?
 */
function revisions_supported(): bool
{
    static $supported = null;
    if ($supported !== null) {
        return $supported;
    }
    try {
        get_db()->query('SELECT 1 FROM entry_revisions LIMIT 1');
        $supported = true;
    } catch (Throwable $e) {
        $supported = false;
    }
    return $supported;
}

function revision_limit(): int
{
    $limit = (int) get_setting('revision_limit', '20');
    return max(1, min(200, $limit > 0 ? $limit : 20));
}

/**
 * User yang sedang login (bila ada). API key tidak punya user → null.
 */
function revision_actor_id(): ?int
{
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])) {
        return (int) $_SESSION['user_id'];
    }
    return null;
}

/**
 * Simpan snapshot kondisi SEBELUM perubahan.
 */
function revision_snapshot(int $entry_id, ?string $note = null, ?int $user_id = null): bool
{
    if (!revisions_supported()) {
        return false;
    }
    $stmt = get_db()->prepare('SELECT * FROM content_entries WHERE id = ? LIMIT 1');
    $stmt->execute([$entry_id]);
    $entry = $stmt->fetch() ?: null;
    if ($entry === null) {
        return false;
    }
    try {
        $stmt = get_db()->prepare(
            'INSERT INTO entry_revisions (entry_id, status, slug, data, revision_note, created_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $entry_id,
            (string) $entry['status'],
            ($entry['slug'] ?? '') !== '' ? (string) $entry['slug'] : null,
            (string) $entry['data'],
            $note !== null ? mb_substr($note, 0, 190) : null,
            $user_id ?? revision_actor_id(),
        ]);
        return true;
    } catch (Throwable $e) {
        if (function_exists('log_error')) {
            log_error('Gagal menyimpan revisi entri #' . $entry_id . ': ' . $e->getMessage(), 'revision');
        }
        return false;
    }
}

/**
 * @return array<int,array<string,mixed>>
 */
function revision_list(int $entry_id, int $limit = 50): array
{
    if (!revisions_supported()) {
        return [];
    }
    $limit = max(1, min(200, $limit));
    $stmt = get_db()->prepare(
        "SELECT r.id, r.entry_id, r.status, r.slug, r.revision_note, r.created_at, r.created_by,
                u.username
         FROM entry_revisions r
         LEFT JOIN users u ON u.id = r.created_by
         WHERE r.entry_id = ?
         ORDER BY r.id DESC LIMIT $limit"
    );
    $stmt->execute([$entry_id]);
    return $stmt->fetchAll();
}

function revision_count(int $entry_id): int
{
    if (!revisions_supported()) {
        return 0;
    }
    $stmt = get_db()->prepare('SELECT COUNT(*) FROM entry_revisions WHERE entry_id = ?');
    $stmt->execute([$entry_id]);
    return (int) $stmt->fetchColumn();
}

function revision_get(int $revision_id, int $entry_id): ?array
{
    if (!revisions_supported()) {
        return null;
    }
    $stmt = get_db()->prepare(
        'SELECT * FROM entry_revisions WHERE id = ? AND entry_id = ? LIMIT 1'
    );
    $stmt->execute([$revision_id, $entry_id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Pulihkan satu revisi: buat revisi baru dari kondisi sekarang, lalu tulis
 * isi revisi lama. Riwayat bertambah, tidak pernah berkurang.
 *
 * @return array{ok:bool,errors:array}
 */
function revision_restore(int $revision_id, int $entry_id, array $fields): array
{
    $revision = revision_get($revision_id, $entry_id);
    if ($revision === null) {
        return ['ok' => false, 'errors' => ['revision' => ['Revisi tidak ditemukan.']]];
    }
    $entry = get_entry($entry_id);
    if ($entry === null) {
        return ['ok' => false, 'errors' => ['entry' => ['Entri tidak ditemukan.']]];
    }

    $data = json_decode((string) $revision['data'], true);
    if (!is_array($data)) {
        return ['ok' => false, 'errors' => ['revision' => ['Isi revisi tidak dapat dibaca.']]];
    }

    // Revalidasi: field yang sudah dihapus dari definisi tidak boleh masuk lagi.
    $check = validate_entry_payload($data, $fields, false, false);
    if (!$check['ok']) {
        return ['ok' => false, 'errors' => $check['errors']];
    }

    // Snapshot kondisi sekarang dilakukan otomatis oleh update_entry() karena
    // isi data berubah — riwayat bertambah, tidak pernah berkurang.
    $status = (string) $revision['status'];
    if (!in_array($status, entry_filter_statuses(), true)) {
        $status = (string) $entry['status'];
    }
    $slug = $revision['slug'] !== null ? (string) $revision['slug'] : null;
    update_entry($entry_id, $check['data'], $status, $slug);
    revision_trim($entry_id);
    return ['ok' => true, 'errors' => []];
}

/**
 * Field teks yang berbeda antara dua versi data (maks $limit baris).
 *
 * @return array<int,array{label:string,old:string,new:string}>
 */
function revision_changed_fields(array $old, array $new, array $fields, int $limit = 5): array
{
    $changes = [];
    foreach ($fields as $field) {
        if (count($changes) >= $limit) {
            break;
        }
        if (!in_array($field['field_type'] ?? '', ['text', 'textarea', 'richtext', 'number', 'select', 'date'], true)) {
            continue;
        }
        $key = (string) $field['field_key'];
        $before = $old[$key] ?? null;
        $after = $new[$key] ?? null;
        if (is_array($before) || is_array($after)) {
            continue;
        }
        $before = (string) ($before ?? '');
        $after = (string) ($after ?? '');
        if ($before === $after) {
            continue;
        }
        $changes[] = [
            'label' => (string) ($field['label'] ?? $key),
            'old' => mb_substr(trim(strip_tags($before)), 0, 80),
            'new' => mb_substr(trim(strip_tags($after)), 0, 80),
        ];
    }
    return $changes;
}

/**
 * Pangkas revisi lama sehingga hanya tersisa $limit terbaru per entri.
 *
 * @return int jumlah baris yang dihapus
 */
function revision_trim(?int $entry_id = null, ?int $limit = null): int
{
    if (!revisions_supported()) {
        return 0;
    }
    $limit = $limit ?? revision_limit();
    $db = get_db();

    if ($entry_id !== null) {
        $ids = [$entry_id];
    } else {
        $ids = array_map('intval', $db->query(
            'SELECT DISTINCT entry_id FROM entry_revisions'
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    $deleted = 0;
    $keep = $db->prepare('SELECT id FROM entry_revisions WHERE entry_id = ? ORDER BY id DESC LIMIT ' . $limit);
    $del = $db->prepare('DELETE FROM entry_revisions WHERE entry_id = ? AND id < ?');
    foreach ($ids as $id) {
        $keep->execute([$id]);
        $rows = $keep->fetchAll(PDO::FETCH_COLUMN);
        if (count($rows) < $limit) {
            continue;
        }
        $oldest_kept = (int) end($rows);
        $del->execute([$id, $oldest_kept]);
        $deleted += $del->rowCount();
    }
    return $deleted;
}
