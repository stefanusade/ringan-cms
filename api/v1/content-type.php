<?php
/**
 * Handler generik per content type.
 * Di-include oleh api/v1/index.php — variabel $auth, $slug, $id sudah tersedia.
 *
 * Endpoint: /api/v1/{content_type_slug}[/{id}]
 * Method: GET (list & detail), POST (create), PUT/PATCH (update), DELETE.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/content_types.php';
require_once dirname(__DIR__, 2) . '/includes/content_entries.php';
require_once dirname(__DIR__, 2) . '/includes/slug.php';
require_once dirname(__DIR__, 2) . '/includes/preview.php';
require_once dirname(__DIR__, 2) . '/includes/scheduler.php';
require_once dirname(__DIR__, 2) . '/includes/upload.php';
require_once dirname(__DIR__, 2) . '/includes/audit_log.php';
require_once dirname(__DIR__, 2) . '/includes/taxonomies.php';
require_once dirname(__DIR__, 2) . '/includes/webhooks.php';
require_once dirname(__DIR__, 2) . '/includes/api_query.php';
require_once dirname(__DIR__, 2) . '/includes/media.php';
require_once dirname(__DIR__, 2) . '/includes/idempotency.php';

$ct = get_content_type_by_slug($slug);
if ($ct === null || !(int) $ct['is_api_enabled']) {
    json_error('not_found', 'Content type tidak ditemukan.', 404);
}

// Batasan content type dari API key
if (($auth['type'] ?? '') === 'api_key') {
    $restriction = json_decode($auth['api_key']['content_type_restriction'] ?? 'null', true);
    if (is_array($restriction) && $restriction !== [] && !in_array($ct['slug'], $restriction, true)) {
        json_error('forbidden', 'API key tidak memiliki akses ke content type ini.', 403);
    }
}

// GET /{slug}/profile — profil ekspor/impor untuk plugin Ringan Export (read)
if (!empty($profile_request)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        json_error('method_not_allowed', 'Method tidak diizinkan.', 405);
    }
    require_once dirname(__DIR__, 2) . '/includes/export_profile.php';
    $profile = export_profile_effective((int) $ct['id']);
    if ($profile === null) {
        json_error('not_found', 'Profil ekspor tidak tersedia.', 404);
    }
    json_response([
        'success' => true,
        'data' => $profile,
        'meta' => [
            'site_url' => BASE_URL,
            'stored' => export_profile_get_saved((int) $ct['id']) !== null,
        ],
    ]);
}

// GET /{slug}/taxonomies — daftar taksonomi + term (read)
if (!empty($taxonomies_request)) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        json_error('method_not_allowed', 'Method tidak diizinkan.', 405);
    }
    $taxonomies = get_taxonomies_with_terms((int) $ct['id']);
    $data = [];
    foreach ($taxonomies as $tax) {
        $terms = [];
        foreach ($tax['terms'] as $term) {
            $terms[] = [
                'id' => (int) $term['id'],
                'name' => $term['name'],
                'slug' => $term['slug'],
                'parent_id' => $term['parent_id'] !== null ? (int) $term['parent_id'] : null,
            ];
        }
        $data[] = [
            'id' => (int) $tax['id'],
            'slug' => $tax['slug'],
            'label' => $tax['label'],
            'is_hierarchical' => (bool) $tax['is_hierarchical'],
            'terms' => $terms,
        ];
    }
    json_response(['success' => true, 'data' => $data]);
}

$is_write = ($auth['type'] ?? '') === 'jwt'
    ? in_array($auth['user']['role'] ?? '', ['superadmin', 'editor'], true)
    : (($auth['api_key']['scope'] ?? '') === 'read_write');

function api_entry_payload(array $entry): array
{
    $slug = (string) ($entry['slug'] ?? '');
    return [
        'id' => (int) $entry['id'],
        'slug' => $slug !== '' ? $slug : null,
        'status' => $entry['status'],
        'publish_at' => $entry['publish_at'] ?? null,
        'created_at' => $entry['created_at'],
        'updated_at' => $entry['updated_at'],
        'fields' => decode_entry_data($entry),
        'terms' => entry_terms_map((int) $entry['id']),
    ];
}

/**
 * Lampirkan metadata media (path, url, alt, width, height) untuk field
 * image/file/gallery — satu query untuk semua item, bukan N+1.
 *
 * Nilai field tetap path string (kontrak lama), metadata ada di `media`.
 *
 * @param array<int,array> $items payload entri
 * @param array<int,array> $fields definisi field
 * @return array<int,array>
 */
function api_attach_media(array $items, array $fields): array
{
    if ($items === []) {
        return $items;
    }
    $keys = [];
    foreach ($fields as $field) {
        if (in_array((string) $field['field_type'], ['image', 'file', 'gallery'], true)) {
            $keys[] = (string) $field['field_key'];
        }
    }
    if ($keys === []) {
        return $items;
    }

    $paths = [];
    foreach ($items as $item) {
        foreach ($keys as $key) {
            foreach ((array) ($item['fields'][$key] ?? []) as $value) {
                if (is_string($value) && $value !== '') {
                    $paths[] = $value;
                }
            }
        }
    }
    $map = media_meta_map($paths);
    if ($map === []) {
        return $items;
    }

    foreach ($items as $index => $item) {
        $own = [];
        foreach ($keys as $key) {
            foreach ((array) ($item['fields'][$key] ?? []) as $value) {
                if (is_string($value) && isset($map[$value])) {
                    $own[$value] = $map[$value];
                }
            }
        }
        if ($own !== []) {
            $items[$index]['media'] = $own;
        }
    }
    return $items;
}

/**
 * API key read_write dan semua JWT boleh membaca semua status.
 */
function api_scope_can_read_all(array $auth): bool
{
    if (($auth['type'] ?? '') === 'jwt') {
        return true;
    }
    return ($auth['api_key']['scope'] ?? '') === 'read_write';
}

/**
 * Isolasi status: key `read` hanya boleh melihat entri published.
 */
function api_can_read_entry(array $entry, array $auth): bool
{
    if (api_scope_can_read_all($auth)) {
        return true;
    }
    return (string) ($entry['status'] ?? '') === 'published';
}

function api_preview_token(): string
{
    $token = $_GET['preview'] ?? ($_SERVER['HTTP_X_PREVIEW_TOKEN'] ?? '');
    return is_string($token) ? trim($token) : '';
}

/**
 * Kirim satu entri ke klien setelah memeriksa status, Trash, dan token preview.
 * Draft tanpa preview token → 404 (bukan 403) agar keberadaannya tidak bocor.
 *
 * @param array<string,mixed> $query hasil api_query_parse (untuk fields/embed)
 * @param array<int,array>    $fields definisi field content type
 */
function api_serve_entry(array $entry, array $auth, array $query = [], array $fields = []): void
{
    if (entry_is_trashed($entry)) {
        json_error('not_found', 'Entry tidak ditemukan.', 404);
    }

    if (!api_can_read_entry($entry, $auth)) {
        $token = api_preview_token();
        if ($token === '') {
            json_error('not_found', 'Entry tidak ditemukan.', 404);
        }
        $check = preview_token_check($token, (int) $entry['id']);
        if ($check === 'expired') {
            json_error('preview_expired', 'Token preview sudah kedaluwarsa.', 401);
        }
        if ($check !== 'ok') {
            json_error('preview_invalid', 'Token preview tidak valid untuk entri ini.', 401);
        }
    }

    $payload = api_entry_payload($entry);
    if ($fields !== []) {
        $payload = api_attach_media([$payload], $fields)[0];
    }
    if ($query !== [] && $fields !== []) {
        $payload = api_query_apply($payload, $query, $fields);
    }
    json_response([
        'success' => true,
        'data' => $payload,
        'meta' => [
            'slug' => api_entry_payload($entry)['slug'],
            'server_time' => gmdate('c'),
        ],
    ]);
}

function api_read_body(): array
{
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($body)) {
        json_error('validation_error', 'Body harus berupa JSON object.', 400);
    }
    return $body;
}

/**
 * Resolusi terms dari body API: { "terms": { "category": ["berita"], "tag": ["a"] } }.
 * Slug taksonomi & term divalidasi; tak dikenal → 422 (anti mass-assignment).
 */
function api_resolve_terms(array $body, array $ct): array
{
    if (!isset($body['terms'])) {
        return [];
    }
    $terms_payload = $body['terms'];
    if (!is_array($terms_payload)) {
        json_error('validation_error', 'terms harus berupa object { "slug_taksonomi": ["slug_term"] }.', 400);
    }
    $all = [];
    foreach ($terms_payload as $tax_slug => $slugs) {
        $tax_row = get_taxonomy_by_slug((int) $ct['id'], (string) $tax_slug);
        if ($tax_row === null) {
            json_error('validation_error', sprintf('Taksonomi "%s" tidak ditemukan pada content type ini.', $tax_slug), 422);
        }
        $slugs = is_array($slugs) ? array_map('strval', $slugs) : [(string) $slugs];
        $ids = resolve_term_ids_by_slug($slugs, (int) $tax_row['id']);
        if (count($ids) !== count(array_unique(array_map('trim', $slugs)))) {
            json_error('validation_error', sprintf('Satu atau lebih term pada taksonomi "%s" tidak ditemukan.', $tax_slug), 422);
        }
        $all = array_merge($all, $ids);
    }
    return $all;
}

/**
 * Proses payload: tangani image/file (path relatif atau data URI base64)
 * lalu kembalikan payload siap divalidasi.
 */
/**
 * Ambil & validasi `publish_at` dari body (ISO 8601 / datetime-local).
 * Mengembalikan [bool $present, ?string $value].
 *
 * @return array{0:bool,1:?string}
 */
function api_publish_at_from_body(array $body): array
{
    if (!array_key_exists('publish_at', $body)) {
        return [false, null];
    }
    $raw = $body['publish_at'];
    if ($raw === null || $raw === '') {
        return [true, null];
    }
    if (!is_string($raw)) {
        json_error('validation_error', 'publish_at harus berupa string ISO 8601.', 400);
    }
    $value = publish_at_normalize($raw);
    if ($value === null) {
        json_error('validation_error', 'publish_at tidak valid (contoh: 2026-12-31T08:00:00Z).', 400);
    }
    return [true, $value];
}

function api_prepare_payload(array $body, array $fields): array
{
    $payload = [];
    foreach ($fields as $field) {
        $key = $field['field_key'];
        if (!array_key_exists($key, $body)) {
            continue;
        }
        $raw = $body[$key];
        $ftype = $field['field_type'] ?? '';
        if (in_array($ftype, ['image', 'file'], true) && is_string($raw)) {
            if (str_starts_with($raw, 'data:')) {
                $res = save_base64_upload($raw, $ftype === 'image', $GLOBALS['api_user_id'] ?? null);
                if (!$res['ok']) {
                    json_error('validation_error', 'Gagal memproses upload: ' . $res['error'], 400);
                }
                $raw = $res['path'];
            } elseif ($raw !== '' && !valid_upload_path($raw)) {
                json_error('validation_error', sprintf('Field "%s": path file tidak valid.', $key), 400);
            }
        }
        if ($ftype === 'gallery') {
            if (!is_array($raw)) {
                json_error('validation_error', sprintf('Field "%s" harus berupa array path gambar.', $key), 400);
            }
            $clean_items = [];
            foreach ($raw as $item) {
                if (!is_string($item)) {
                    json_error('validation_error', sprintf('Field "%s": item galeri tidak valid.', $key), 400);
                }
                if (str_starts_with($item, 'data:')) {
                    $res = save_base64_upload($item, true, $GLOBALS['api_user_id'] ?? null);
                    if (!$res['ok']) {
                        json_error('validation_error', 'Gagal memproses upload: ' . $res['error'], 400);
                    }
                    $clean_items[] = $res['path'];
                } elseif ($item !== '' && !valid_upload_path($item)) {
                    json_error('validation_error', sprintf('Field "%s": path file tidak valid.', $key), 400);
                } else {
                    $clean_items[] = $item;
                }
            }
            $payload[$key] = $clean_items;
            continue;
        }
        $payload[$key] = $raw;
    }
    return $payload;
}

function handle_api_get(array $ct, ?int $id, ?string $slug_lookup, array $auth): void
{
    $fields = get_fields((int) $ct['id']);
    $query = api_query_parse($_GET, $fields);

    if ($slug_lookup !== null) {
        $entry = $slug_lookup !== '' ? get_entry_by_slug((int) $ct['id'], $slug_lookup) : null;
        if ($entry === null) {
            json_error('not_found', 'Entry tidak ditemukan.', 404);
        }
        api_serve_entry($entry, $auth, $query, $fields);
    }

    if ($id !== null) {
        $entry = get_entry_for_content_type($id, (int) $ct['id']);
        if ($entry === null) {
            json_error('not_found', 'Entry tidak ditemukan.', 404);
        }
        api_serve_entry($entry, $auth, $query, $fields);
    }

    $status = (string) ($_GET['status'] ?? 'published');
    if ($status !== '' && !in_array($status, entry_statuses(), true)) {
        json_error('validation_error', 'Status tidak valid.', 400);
    }
    // Key `read` hanya boleh melihat published. Meminta status lain = 403.
    if (!api_scope_can_read_all($auth) && $status !== 'published') {
        json_error('forbidden', 'API key read hanya dapat membaca entri published.', 403);
    }
    $filter_taxonomy_id = null;
    $filter_term_slug = null;
    if (isset($_GET['tax']) && isset($_GET['term'])) {
        $tax_row = get_taxonomy_by_slug((int) $ct['id'], sanitize_text((string) $_GET['tax']));
        if ($tax_row === null) {
            json_error('validation_error', 'Taksonomi tidak ditemukan.', 400);
        }
        $filter_taxonomy_id = (int) $tax_row['id'];
        $filter_term_slug = sanitize_text((string) $_GET['term']);
    }

    $result = get_entries(
        (int) $ct['id'],
        $status,
        (int) $query['page'],
        (int) $query['per_page'],
        'created_at',
        'DESC',
        $filter_taxonomy_id,
        $filter_term_slug,
        $query
    );
    $items = array_map('api_entry_payload', $result['items']);
    $items = api_attach_media($items, $fields);
    $items = api_embed_relations($items, $query['embed'], $fields);
    if ($query['fields'] !== null) {
        $field_keys = array_keys(api_query_field_map($fields));
        $items = array_map(
            static fn(array $item): array => api_shape_fields($item, $query['fields'], $field_keys),
            $items
        );
    }

    json_response([
        'success' => true,
        'data' => $items,
        'meta' => [
            'total' => $result['total'],
            'page' => $result['page'],
            'per_page' => $result['per_page'],
            'total_pages' => $result['total_pages'],
            'server_time' => gmdate('c'),
        ],
    ]);
}

function handle_api_post(array $ct): void
{
    // Idempotency-Key: retry POST yang sama dalam 24 jam mengembalikan id yang
    // sama (HTTP 200), bukan membuat entri ganda.
    $idem_key = idempotency_request_key();
    if ($idem_key !== null) {
        $existing = idempotency_lookup($idem_key, (int) $ct['id']);
        if ($existing !== null) {
            header('Idempotency-Replayed: true');
            json_response(['success' => true, 'data' => ['id' => (int) $existing['entry_id']]], 200);
        }
    }

    $fields = get_fields((int) $ct['id']);
    $body = api_read_body();
    $payload = api_prepare_payload($body, $fields);
    $status = (string) ($body['status'] ?? 'published');
    if (!in_array($status, entry_statuses(), true)) {
        json_error('validation_error', 'Status tidak valid.', 400);
    }

    $result = validate_entry_payload($payload, $fields, false, $status !== 'draft');
    if (!$result['ok']) {
        json_error('validation_error', 'Validasi gagal.', 422, $result['errors']);
    }

    $all_term_ids = api_resolve_terms($body, $ct);
    $slug = entry_slug_prepare(
        (int) $ct['id'],
        (string) ($body['slug'] ?? ''),
        $result['data'],
        $fields,
        $ct
    );

    // created_by = NULL bila dibuat via API key (bukan user login) — kolom FK nullable.
    $entry_id = create_entry((int) $ct['id'], $result['data'], $status, $GLOBALS['api_user_id'] ?? null, $slug);
    [$has_publish_at, $publish_at] = api_publish_at_from_body($body);
    if ($has_publish_at) {
        set_entry_publish_at($entry_id, $status === 'draft' ? $publish_at : null);
    }
    set_entry_terms($entry_id, $all_term_ids);
    if ($idem_key !== null) {
        idempotency_store($idem_key, (int) $ct['id'], $entry_id);
    }
    log_audit('api_create_entry', 'content_entries', (string) $entry_id, $GLOBALS['api_user_id'] ?? null);
    if ($status === 'published') {
        webhook_queue_event('entry.published', $ct, $entry_id, null, ['status' => 'published', 'via' => 'api']);
    }
    json_response(['success' => true, 'data' => ['id' => $entry_id, 'slug' => $slug]], 201);
}

function handle_api_put(array $ct, ?int $id, bool $partial): void
{
    if ($id === null) {
        json_error('validation_error', 'ID entry wajib ada di URL.', 400);
    }
    $entry = get_entry_for_content_type($id, (int) $ct['id']);
    if ($entry === null || entry_is_trashed($entry)) {
        json_error('not_found', 'Entry tidak ditemukan.', 404);
    }

    $fields = get_fields((int) $ct['id']);
    $body = api_read_body();
    $payload = api_prepare_payload($body, $fields);
    $status = (string) ($body['status'] ?? $entry['status']);
    if (!in_array($status, entry_statuses(), true)) {
        json_error('validation_error', 'Status tidak valid.', 400);
    }

    $enforce_required = $status !== 'draft';
    $result = validate_entry_payload($payload, $fields, $partial, $enforce_required);
    if (!$result['ok']) {
        json_error('validation_error', 'Validasi gagal.', 422, $result['errors']);
    }

    $existing = decode_entry_data($entry);
    $clean = $partial ? array_merge($existing, $result['data']) : $result['data'];
    // Saat status non-draft, pastikan data FINAL (setelah merge PATCH) lengkap.
    if ($enforce_required) {
        $missing = entry_missing_required_fields($clean, $fields);
        if ($missing !== []) {
            json_error('validation_error', 'Validasi gagal.', 422, ['required' => $missing]);
        }
    }

    // Slug hanya berubah bila klien mengirim key `slug` (URL stabil).
    $slug_arg = null;
    if (array_key_exists('slug', $body)) {
        $slug_arg = entry_slug_prepare((int) $ct['id'], (string) $body['slug'], $clean, $fields, $ct, $id);
    }

    update_entry($id, $clean, $status, $slug_arg);
    [$has_publish_at, $publish_at] = api_publish_at_from_body($body);
    if ($has_publish_at) {
        set_entry_publish_at($id, $status === 'draft' ? $publish_at : null);
    } elseif ($status !== 'draft') {
        set_entry_publish_at($id, null);
    }
    if (array_key_exists('terms', $body)) {
        set_entry_terms($id, api_resolve_terms($body, $ct));
    }
    log_audit('api_update_entry', 'content_entries', (string) $id, $GLOBALS['api_user_id'] ?? null);
    $old_status = (string) $entry['status'];
    if ($status === 'published') {
        webhook_queue_event(
            $old_status === 'published' ? 'entry.updated' : 'entry.published',
            $ct,
            $id,
            null,
            ['status' => 'published', 'via' => 'api']
        );
    } elseif ($old_status === 'published') {
        webhook_queue_event('entry.unpublished', $ct, $id, null, ['status' => $status, 'via' => 'api']);
    }
    json_response(['success' => true, 'data' => ['id' => $id]]);
}

function handle_api_delete(array $ct, ?int $id): void
{
    if ($id === null) {
        json_error('validation_error', 'ID entry wajib ada di URL.', 400);
    }
    $entry = get_entry_for_content_type($id, (int) $ct['id']);
    if ($entry === null || entry_is_trashed($entry)) {
        json_error('not_found', 'Entry tidak ditemukan.', 404);
    }

    if (($entry['status'] ?? '') === 'published') {
        webhook_queue_event('entry.deleted', $ct, $id, null, ['status' => 'published', 'via' => 'api']);
    }
    delete_entry($id);
    log_audit('api_delete_entry', 'content_entries', (string) $id, $GLOBALS['api_user_id'] ?? null);
    json_response(['success' => true, 'data' => ['id' => $id]]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

switch ($method) {
    case 'GET':
        handle_api_get($ct, $id, $slug_lookup, $auth);
        break;
    case 'POST':
        if (!$is_write) {
            json_error('forbidden', 'Akses tulis tidak diizinkan.', 403);
        }
        handle_api_post($ct);
        break;
    case 'PUT':
    case 'PATCH':
        if (!$is_write) {
            json_error('forbidden', 'Akses tulis tidak diizinkan.', 403);
        }
        handle_api_put($ct, $id, $method === 'PATCH');
        break;
    case 'DELETE':
        if (!$is_write) {
            json_error('forbidden', 'Akses tulis tidak diizinkan.', 403);
        }
        handle_api_delete($ct, $id);
        break;
    default:
        json_error('method_not_allowed', 'Method tidak diizinkan.', 405);
}
