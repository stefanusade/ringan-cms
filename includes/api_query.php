<?php
/**
 * Query API produksi: filter, sort, pencarian, sparse fieldset, embed relasi,
 * dan incremental build (updated_since).
 *
 * Keamanan kunci: key JSON TIDAK PERNAH masuk string SQL. Setiap key dicari
 * dulu di definisi field content type; path JSON dikirim sebagai parameter
 * prepared statement (`JSON_EXTRACT(ce.data, ?)`).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/response.php';
require_once __DIR__ . '/content_types.php';

const API_QUERY_TEXT_TYPES = ['text', 'textarea', 'richtext'];
const API_QUERY_MAX_FILTER_VALUE = 500;
const API_QUERY_MAX_Q_LENGTH = 200;
const API_QUERY_SORT_COLUMNS = ['id', 'created_at', 'updated_at'];
const API_QUERY_FILTER_OPS = ['eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'like'];

/**
 * @return array<string,array> field_key => definisi field
 */
function api_query_field_map(array $fields): array
{
    $map = [];
    foreach ($fields as $field) {
        $map[(string) $field['field_key']] = $field;
    }
    return $map;
}

/**
 * Maks 3 field teks pertama dipakai untuk `q` (bukan full-text engine).
 *
 * @return array<int,string>
 */
function api_query_text_keys(array $fields): array
{
    $keys = [];
    foreach ($fields as $field) {
        if (in_array((string) $field['field_type'], API_QUERY_TEXT_TYPES, true)) {
            $keys[] = (string) $field['field_key'];
            if (count($keys) === 3) {
                break;
            }
        }
    }
    return $keys;
}

/**
 * Query sederhana untuk kotak pencarian admin (hanya `q`).
 */
function api_query_for_search(string $q, array $fields): array
{
    return [
        'filters' => [],
        'q' => $q,
        'q_fields' => api_query_text_keys($fields),
        'updated_since' => null,
    ];
}

/**
 * Parse & validasi parameter query string API.
 *
 * Semua parameter opsional; nilai default = perilaku lama.
 *
 * @return array{
 *   page:int, per_page:int,
 *   filters:array<int,array{key:string,op:string,value:string,type:string}>,
 *   q:string, q_fields:array<int,string>, updated_since:?string,
 *   sort:array{kind:string,name:string,direction:string,type:string},
 *   fields:?array<int,string>, embed:array<int,string>
 * }
 */
function api_query_parse(array $get, array $fields): array
{
    $map = api_query_field_map($fields);

    $page = max(1, (int) ($get['page'] ?? 1));
    $per_page = min(100, max(1, (int) ($get['per_page'] ?? 20)));

    // sort: kolom inti atau `field:<field_key>`.
    $sort_raw = trim((string) ($get['sort'] ?? 'created_at'));
    $direction = strtoupper(trim((string) ($get['order'] ?? 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';
    $sort = ['kind' => 'column', 'name' => 'created_at', 'direction' => $direction, 'type' => 'date'];
    if (str_starts_with($sort_raw, 'field:')) {
        $key = substr($sort_raw, 6);
        if (!isset($map[$key])) {
            json_error('validation_error', sprintf('sort: field "%s" tidak terdefinisi pada content type ini.', $key), 400);
        }
        $sort = [
            'kind' => 'field',
            'name' => $key,
            'direction' => $direction,
            'type' => (string) $map[$key]['field_type'],
        ];
    } elseif (in_array($sort_raw, API_QUERY_SORT_COLUMNS, true)) {
        $sort['name'] = $sort_raw;
    } elseif ($sort_raw !== '') {
        json_error(
            'validation_error',
            'sort tidak valid. Gunakan id, created_at, updated_at, atau field:<field_key>.',
            400
        );
    }

    // filter[field_key]=nilai atau filter[field_key][gte]=angka.
    $filters = [];
    $raw_filters = $get['filter'] ?? null;
    if ($raw_filters !== null) {
        if (!is_array($raw_filters)) {
            json_error('validation_error', 'filter harus berbentuk filter[field_key]=nilai.', 400);
        }
        foreach ($raw_filters as $key => $value) {
            $key = (string) $key;
            if (!isset($map[$key])) {
                json_error('validation_error', sprintf('Filter field "%s" tidak terdefinisi pada content type ini.', $key), 400);
            }
            $type = (string) $map[$key]['field_type'];
            $conditions = [];
            if (is_array($value)) {
                foreach ($value as $op => $op_value) {
                    $conditions[] = [(string) $op, $op_value];
                }
            } else {
                $conditions[] = ['eq', $value];
            }
            foreach ($conditions as [$op, $op_value]) {
                if (!in_array($op, API_QUERY_FILTER_OPS, true)) {
                    json_error(
                        'validation_error',
                        sprintf('Operator filter "%s" tidak didukung (eq, ne, gt, gte, lt, lte, like).', $op),
                        400
                    );
                }
                if (is_array($op_value) || is_object($op_value)) {
                    json_error('validation_error', sprintf('Nilai filter "%s" harus skalar.', $key), 400);
                }
                $op_value = (string) $op_value;
                if (mb_strlen($op_value) > API_QUERY_MAX_FILTER_VALUE) {
                    json_error('validation_error', sprintf('Nilai filter "%s" terlalu panjang.', $key), 400);
                }
                if ($op === 'like' && !in_array($type, API_QUERY_TEXT_TYPES, true)) {
                    json_error('validation_error', sprintf('Operator like hanya untuk field teks ("%s" bukan teks).', $key), 400);
                }
                $filters[] = ['key' => $key, 'op' => $op, 'value' => $op_value, 'type' => $type];
            }
        }
    }

    $q = trim((string) ($get['q'] ?? ''));
    if (mb_strlen($q) > API_QUERY_MAX_Q_LENGTH) {
        json_error('validation_error', 'q terlalu panjang (maks ' . API_QUERY_MAX_Q_LENGTH . ' karakter).', 400);
    }
    $q_fields = api_query_text_keys($fields);
    if ($q !== '' && $q_fields === []) {
        json_error('validation_error', 'Content type ini tidak punya field teks untuk pencarian q.', 400);
    }

    $updated_since = null;
    $raw_since = trim((string) ($get['updated_since'] ?? ''));
    if ($raw_since !== '') {
        $ts = strtotime($raw_since);
        if ($ts === false) {
            json_error('validation_error', 'updated_since tidak valid (contoh: 2026-12-01T00:00:00Z).', 400);
        }
        $updated_since = date('Y-m-d H:i:s', $ts);
    }

    // fields=id,slug,title — `id` selalu ikut.
    $fieldset = null;
    $raw_fields = trim((string) ($get['fields'] ?? ''));
    if ($raw_fields !== '') {
        $fieldset = [];
        foreach (explode(',', $raw_fields) as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9_\-]+$/', $name)) {
                json_error('validation_error', sprintf('fields: nama "%s" tidak valid.', $name), 400);
            }
            $fieldset[] = $name;
        }
        $fieldset = $fieldset === [] ? null : array_values(array_unique($fieldset));
        if ($fieldset !== null) {
            $top_level = ['id', 'slug', 'status', 'publish_at', 'created_at', 'updated_at', 'fields', 'terms', 'relations', 'media'];
            foreach ($fieldset as $name) {
                if (!in_array($name, $top_level, true) && !isset($map[$name])) {
                    json_error('validation_error', sprintf('fields: "%s" bukan kolom atau field yang dikenal.', $name), 400);
                }
            }
        }
    }

    // embed=penulis,kategori — hanya field relation.
    $embed = [];
    $raw_embed = trim((string) ($get['embed'] ?? ''));
    if ($raw_embed !== '') {
        foreach (explode(',', $raw_embed) as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            if (!isset($map[$name])) {
                json_error('validation_error', sprintf('embed: field "%s" tidak terdefinisi.', $name), 400);
            }
            if ((string) $map[$name]['field_type'] !== 'relation') {
                json_error('validation_error', sprintf('embed: "%s" bukan field relation.', $name), 400);
            }
            $embed[] = $name;
        }
        $embed = array_values(array_unique($embed));
    }

    return [
        'page' => $page,
        'per_page' => $per_page,
        'filters' => $filters,
        'q' => $q,
        'q_fields' => $q_fields,
        'updated_since' => $updated_since,
        'sort' => $sort,
        'fields' => $fieldset,
        'embed' => $embed,
    ];
}

/**
 * Pecah nilai LIKE agar `%`/`_` dari user tidak jadi wildcard.
 */
function api_query_like(string $value): string
{
    return '%' . addcslashes($value, '%_\\') . '%';
}

/**
 * WHERE tambahan untuk filter/q/updated_since.
 *
 * @return array{0:string,1:array<int,string>} [fragment diawali " AND ", params]
 */
function api_query_where(array $query): array
{
    $sql = '';
    $params = [];

    foreach ($query['filters'] ?? [] as $filter) {
        $path = '$."' . $filter['key'] . '"';
        $column = 'JSON_UNQUOTE(JSON_EXTRACT(ce.data, ?))';
        $params[] = $path;

        if ($filter['type'] === 'boolean') {
            $truthy = in_array(strtolower($filter['value']), ['1', 'true', 'ya', 'yes', 'on'], true);
            $sql .= ' AND ' . $column . ' = ?';
            $params[] = $truthy ? 'true' : 'false';
            continue;
        }
        if ($filter['op'] === 'like') {
            // COLLATE: hasil JSON_EXTRACT ber-collation biner, jadi LIKE dibuat
            // case-insensitive agar perilakunya sama dengan kolom biasa.
            $sql .= ' AND ' . $column . ' COLLATE utf8mb4_unicode_ci LIKE ?';
            $params[] = api_query_like($filter['value']);
            continue;
        }
        $operator = ['eq' => '=', 'ne' => '<>', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='][$filter['op']];
        if ($filter['type'] === 'number') {
            $sql .= ' AND CAST(' . $column . ' AS DECIMAL(30,6)) ' . $operator . ' ?';
        } else {
            $sql .= ' AND ' . $column . ' ' . $operator . ' ?';
        }
        $params[] = $filter['value'];
    }

    $q = (string) ($query['q'] ?? '');
    $q_fields = $query['q_fields'] ?? [];
    if ($q !== '' && $q_fields !== []) {
        $parts = [];
        foreach ($q_fields as $key) {
            $parts[] = 'JSON_UNQUOTE(JSON_EXTRACT(ce.data, ?)) COLLATE utf8mb4_unicode_ci LIKE ?';
            $params[] = '$."' . $key . '"';
            $params[] = api_query_like($q);
        }
        $sql .= ' AND (' . implode(' OR ', $parts) . ')';
    }

    if (($query['updated_since'] ?? null) !== null) {
        $sql .= ' AND ce.updated_at > ?';
        $params[] = (string) $query['updated_since'];
    }

    return [$sql, $params];
}

/**
 * Ekspresi ORDER BY + params (dipisah karena count query tidak memakai ORDER).
 *
 * @return array{0:string,1:array<int,string>}
 */
function api_query_order(array $query): array
{
    $sort = $query['sort'] ?? ['kind' => 'column', 'name' => 'created_at', 'direction' => 'DESC', 'type' => 'date'];
    $direction = ($sort['direction'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

    if (($sort['kind'] ?? 'column') === 'field') {
        $column = 'JSON_UNQUOTE(JSON_EXTRACT(ce.data, ?))';
        $expression = ($sort['type'] ?? '') === 'number'
            ? 'CAST(' . $column . ' AS DECIMAL(30,6))'
            : $column;
        return [$expression . ' ' . $direction . ', ce.id ' . $direction, ['$."' . $sort['name'] . '"']];
    }

    $name = in_array($sort['name'] ?? '', API_QUERY_SORT_COLUMNS, true) ? (string) $sort['name'] : 'created_at';
    return ['ce.' . $name . ' ' . $direction, []];
}

/**
 * Ringkasan satu entri relasi: id, slug, status, dan judul (field teks pertama).
 */
function api_relation_brief(array $row, array $target_fields): array
{
    $data = decode_entry_data($row);
    $title = null;
    foreach ($target_fields as $field) {
        if (!in_array((string) $field['field_type'], ['text', 'textarea'], true)) {
            continue;
        }
        $value = $data[$field['field_key']] ?? null;
        if (is_string($value) && trim($value) !== '') {
            $title = $value;
            break;
        }
    }
    $slug = (string) ($row['slug'] ?? '');
    return [
        'id' => (int) $row['id'],
        'slug' => $slug !== '' ? $slug : null,
        'status' => (string) $row['status'],
        'title' => $title,
    ];
}

/**
 * Resolusi relasi secara batch: satu query per field relasi untuk semua item.
 *
 * Hasil ditambahkan sebagai `relations[field_key]` — nilai di `fields` tetap
 * berisi ID mentah agar kontrak lama tidak berubah.
 *
 * @param array<int,array> $items payload entri (hasil api_entry_payload)
 * @param array<int,string> $embed_keys
 * @param array<int,array> $fields definisi field content type sumber
 * @return array<int,array>
 */
function api_embed_relations(array $items, array $embed_keys, array $fields): array
{
    if ($items === [] || $embed_keys === []) {
        return $items;
    }
    $map = api_query_field_map($fields);

    foreach ($embed_keys as $key) {
        $field = $map[$key] ?? null;
        if ($field === null || (string) $field['field_type'] !== 'relation') {
            json_error('validation_error', sprintf('embed: "%s" bukan field relation.', $key), 400);
        }
        $options = decode_options($field['options_json'] ?? null);
        $target_slug = (string) ($options['relation_target'] ?? '');
        $target = $target_slug !== '' ? get_content_type_by_slug($target_slug) : null;

        $ids = [];
        foreach ($items as $item) {
            foreach ((array) ($item['fields'][$key] ?? []) as $value) {
                if (is_numeric($value) && (int) $value > 0) {
                    $ids[(int) $value] = true;
                }
            }
        }

        $briefs = [];
        if ($ids !== [] && $target !== null) {
            $id_list = array_keys($ids);
            $placeholders = implode(',', array_fill(0, count($id_list), '?'));
            $stmt = get_db()->prepare(
                "SELECT id, slug, status, data FROM content_entries
                 WHERE content_type_id = ? AND status <> 'trash' AND id IN ($placeholders)"
            );
            $stmt->execute(array_merge([(int) $target['id']], $id_list));
            $target_fields = get_fields((int) $target['id']);
            foreach ($stmt->fetchAll() as $row) {
                $briefs[(int) $row['id']] = api_relation_brief($row, $target_fields);
            }
        }

        foreach ($items as $index => $item) {
            $resolved = [];
            foreach ((array) ($item['fields'][$key] ?? []) as $value) {
                $id = (int) $value;
                if (isset($briefs[$id])) {
                    $resolved[] = $briefs[$id];
                }
            }
            $items[$index]['relations'][$key] = $resolved;
        }
    }

    return $items;
}

/**
 * Sparse fieldset. `id` selalu ikut; field custom masuk ke `fields`.
 *
 * @param array<int,string> $requested
 * @param array<int,string> $field_keys
 */
function api_shape_fields(array $payload, array $requested, array $field_keys): array
{
    $result = ['id' => $payload['id'] ?? null];
    $fields_out = [];

    foreach ($requested as $name) {
        if ($name === 'id') {
            continue;
        }
        if ($name !== 'fields' && $name !== 'relations' && array_key_exists($name, $payload)) {
            $result[$name] = $payload[$name];
            continue;
        }
        if (in_array($name, $field_keys, true)) {
            $fields_out[$name] = $payload['fields'][$name] ?? null;
            continue;
        }
        json_error('validation_error', sprintf('fields: "%s" bukan kolom atau field yang dikenal.', $name), 400);
    }

    if ($fields_out !== []) {
        $result['fields'] = $fields_out;
    }
    if (isset($payload['relations'])) {
        $relations = [];
        foreach ($payload['relations'] as $key => $value) {
            if (in_array($key, $requested, true)) {
                $relations[$key] = $value;
            }
        }
        if ($relations !== []) {
            $result['relations'] = $relations;
        }
    }
    return $result;
}

/**
 * Terapkan `fields` + `embed` pada satu payload (dipakai endpoint detail).
 */
function api_query_apply(array $payload, array $query, array $fields): array
{
    if (($query['embed'] ?? []) !== []) {
        $payload = api_embed_relations([$payload], $query['embed'], $fields)[0];
    }
    if (($query['fields'] ?? null) !== null) {
        $payload = api_shape_fields($payload, $query['fields'], array_keys(api_query_field_map($fields)));
    }
    return $payload;
}
