<?php
/**
 * Pencatatan aktivitas sensitif (audit trail).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/rate_limit.php';

function log_audit(string $action, ?string $target_table = null, ?string $target_id = null, ?int $user_id = null): void
{
    try {
        $db = get_db();
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if (mb_strlen($ua) > 255) {
            $ua = mb_substr($ua, 0, 255);
        }
        $stmt = $db->prepare(
            'INSERT INTO audit_log (user_id, action, target_table, target_id, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$user_id, $action, $target_table, $target_id, client_ip(), $ua]);
    } catch (Throwable $e) {
        // audit log tidak boleh menggagalkan request utama
        if (function_exists('log_error')) {
            log_error('Gagal menulis audit log: ' . $e->getMessage(), 'audit');
        }
    }
}

/**
 * Daftar audit log dengan filter + pagination.
 *
 * Semua nilai filter masuk lewat prepared statement; daftar `action` yang
 * tersedia diambil dari database sehingga tidak ada string SQL dari user.
 *
 * @param array{action?:string,user_id?:int,from?:string,to?:string} $filter
 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,total_pages:int}
 */
function audit_log_list(array $filter = [], int $page = 1, int $per_page = 50): array
{
    $where = [];
    $params = [];

    $action = trim((string) ($filter['action'] ?? ''));
    if ($action !== '') {
        $where[] = 'a.action = ?';
        $params[] = $action;
    }
    $user_id = (int) ($filter['user_id'] ?? 0);
    if ($user_id > 0) {
        $where[] = 'a.user_id = ?';
        $params[] = $user_id;
    }
    $from = trim((string) ($filter['from'] ?? ''));
    if ($from !== '' && strtotime($from) !== false) {
        $where[] = 'a.created_at >= ?';
        $params[] = date('Y-m-d 00:00:00', (int) strtotime($from));
    }
    $to = trim((string) ($filter['to'] ?? ''));
    if ($to !== '' && strtotime($to) !== false) {
        $where[] = 'a.created_at <= ?';
        $params[] = date('Y-m-d 23:59:59', (int) strtotime($to));
    }

    $sql_where = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
    $page = max(1, $page);
    $per_page = max(1, min(200, $per_page));

    $db = get_db();
    $count = $db->prepare('SELECT COUNT(*) FROM audit_log a' . $sql_where);
    $count->execute($params);
    $total = (int) $count->fetchColumn();

    $offset = ($page - 1) * $per_page;
    $stmt = $db->prepare(
        'SELECT a.*, u.username FROM audit_log a
         LEFT JOIN users u ON u.id = a.user_id' . $sql_where
        . ' ORDER BY a.id DESC LIMIT ' . $per_page . ' OFFSET ' . $offset
    );
    $stmt->execute($params);

    return [
        'items' => $stmt->fetchAll(),
        'total' => $total,
        'page' => $page,
        'per_page' => $per_page,
        'total_pages' => (int) ceil($total / $per_page),
    ];
}

/**
 * Semua action yang pernah tercatat (untuk dropdown filter).
 *
 * @return array<int,string>
 */
function audit_log_actions(): array
{
    $rows = get_db()->query('SELECT DISTINCT action FROM audit_log ORDER BY action ASC')->fetchAll(PDO::FETCH_COLUMN);
    return array_map('strval', $rows);
}

/**
 * Daftar user untuk filter (hanya yang punya jejak audit).
 *
 * @return array<int,array{id:int,username:string}>
 */
function audit_log_users(): array
{
    $rows = get_db()->query(
        'SELECT DISTINCT u.id, u.username FROM audit_log a
         JOIN users u ON u.id = a.user_id ORDER BY u.username ASC'
    )->fetchAll();
    return array_map(
        static fn(array $r): array => ['id' => (int) $r['id'], 'username' => (string) $r['username']],
        $rows
    );
}

/**
 * Netralkan sel CSV agar tidak dieksekusi sebagai formula oleh Excel/Sheets.
 */
function csv_safe_cell(string $value): string
{
    if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}
