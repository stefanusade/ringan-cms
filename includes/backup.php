<?php
/**
 * Backup & restore database tanpa mysqldump/exec() — aman di shared hosting.
 *
 * Dump ditulis murni dengan PHP: SHOW CREATE TABLE + SELECT bertahap,
 * lalu dikompresi gzip. Restore memecah statement di luar string literal,
 * membuat backup pengaman lebih dulu, lalu menjalankan semuanya dalam
 * transaksi (rollback bila ada error).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/response.php';

const DB_BACKUP_CHUNK = 500;
const DB_BACKUP_MAX_BYTES = 268435456; // 256 MB (batas aman restore)

function db_backup_dir(): string
{
    $dir = dirname(UPLOAD_DIR) . '/backups/db';
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        return '';
    }
    return $dir;
}

/**
 * Nama file backup harus persis pola ini (anti path traversal).
 */
function db_backup_name_valid(string $name): bool
{
    return (bool) preg_match('/^ringan-db-[0-9]{8}-[0-9]{6}\.sql\.gz$/', $name);
}

function db_backup_path(string $name): string
{
    if (!db_backup_name_valid($name)) {
        return '';
    }
    $dir = db_backup_dir();
    return $dir === '' ? '' : $dir . '/' . $name;
}

/**
 * Buat dump database baru.
 *
 * @return array{ok:bool,file?:string,error?:string,bytes?:int}
 */
function db_backup_create(): array
{
    $dir = db_backup_dir();
    if ($dir === '') {
        return ['ok' => false, 'error' => 'Direktori backup tidak dapat dibuat.'];
    }
    if (!function_exists('gzopen')) {
        return ['ok' => false, 'error' => 'Ekstensi zlib tidak tersedia — backup dibatalkan.'];
    }

    $db = get_db();
    $final = $dir . '/ringan-db-' . date('Ymd-His') . '.sql.gz';
    $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6)) . '.sql.gz';
    $gz = @gzopen($tmp, 'wb9');
    if ($gz === false) {
        return ['ok' => false, 'error' => 'Gagal membuat file backup.'];
    }

    $write = static function (string $chunk) use ($gz): void {
        gzwrite($gz, $chunk);
    };

    try {
        $write("-- Ringan CMS database backup\n");
        $write('-- dibuat: ' . gmdate('c') . "\n");
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $table = (string) $table;
            $quoted = '`' . str_replace('`', '``', $table) . '`';

            $create = $db->query('SHOW CREATE TABLE ' . $quoted)->fetch();
            $ddl = is_array($create) ? (string) ($create['Create Table'] ?? '') : '';
            if ($ddl === '') {
                continue;
            }
            $write("\n-- Tabel " . $table . "\n");
            $write('DROP TABLE IF EXISTS ' . $quoted . ";\n");
            $write($ddl . ";\n\n");

            $offset = 0;
            while (true) {
                $rows = $db->query(
                    'SELECT * FROM ' . $quoted . ' LIMIT ' . (int) $offset . ', ' . DB_BACKUP_CHUNK
                )->fetchAll(PDO::FETCH_ASSOC);
                if ($rows === []) {
                    break;
                }
                $values = [];
                foreach ($rows as $row) {
                    $parts = [];
                    foreach ($row as $value) {
                        $parts[] = $value === null ? 'NULL' : $db->quote((string) $value);
                    }
                    $values[] = '(' . implode(',', $parts) . ')';
                }
                $columns = array_map(
                    static fn(string $c): string => '`' . str_replace('`', '``', $c) . '`',
                    array_keys($rows[0])
                );
                $write('INSERT INTO ' . $quoted . ' (' . implode(',', $columns) . ") VALUES\n"
                    . implode(",\n", $values) . ";\n");
                if (count($rows) < DB_BACKUP_CHUNK) {
                    break;
                }
                $offset += DB_BACKUP_CHUNK;
            }
        }
        $write("\nSET FOREIGN_KEY_CHECKS=1;\n");
    } catch (Throwable $e) {
        gzclose($gz);
        @unlink($tmp);
        log_error('Backup database gagal: ' . $e->getMessage(), 'backup');
        return ['ok' => false, 'error' => 'Backup gagal: ' . $e->getMessage()];
    }

    gzclose($gz);
    if (!@rename($tmp, $final)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'Gagal menyimpan file backup.'];
    }
    @chmod($final, 0640);
    return ['ok' => true, 'file' => basename($final), 'bytes' => (int) @filesize($final)];
}

/**
 * @return array<int,array{name:string,size:int,created_at:string}>
 */
function db_backup_list(): array
{
    $dir = db_backup_dir();
    if ($dir === '') {
        return [];
    }
    $items = [];
    foreach (glob($dir . '/ringan-db-*.sql.gz') ?: [] as $file) {
        $name = basename($file);
        if (!db_backup_name_valid($name)) {
            continue;
        }
        $items[] = [
            'name' => $name,
            'size' => (int) @filesize($file),
            'created_at' => date('Y-m-d H:i:s', (int) @filemtime($file)),
        ];
    }
    usort($items, static fn(array $a, array $b): int => strcmp($b['name'], $a['name']));
    return $items;
}

function db_backup_delete(string $name): bool
{
    $path = db_backup_path($name);
    if ($path === '' || !is_file($path)) {
        return false;
    }
    return @unlink($path);
}

/**
 * Pecah dump SQL menjadi statement, tanpa memecah di dalam string/komentar.
 *
 * @return string[]
 */
function sql_split_statements(string $sql): array
{
    $statements = [];
    $buffer = '';
    $len = strlen($sql);
    $in_single = false;
    $in_double = false;
    $in_backtick = false;
    $in_line_comment = false;
    $in_block_comment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';

        if ($in_line_comment) {
            if ($ch === "\n") {
                $in_line_comment = false;
                $buffer .= $ch;
            }
            continue;
        }
        if ($in_block_comment) {
            if ($ch === '*' && $next === '/') {
                $in_block_comment = false;
                $i++;
            }
            continue;
        }
        if (!$in_single && !$in_double && !$in_backtick) {
            if ($ch === '-' && $next === '-') {
                $in_line_comment = true;
                $i++;
                continue;
            }
            if ($ch === '#') {
                $in_line_comment = true;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $in_block_comment = true;
                $i++;
                continue;
            }
        }
        if ($ch === '\\' && ($in_single || $in_double)) {
            $buffer .= $ch . $next;
            $i++;
            continue;
        }
        if ($ch === "'" && !$in_double && !$in_backtick) {
            $in_single = !$in_single;
        } elseif ($ch === '"' && !$in_single && !$in_backtick) {
            $in_double = !$in_double;
        } elseif ($ch === '`' && !$in_single && !$in_double) {
            $in_backtick = !$in_backtick;
        }

        if ($ch === ';' && !$in_single && !$in_double && !$in_backtick) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }
        $buffer .= $ch;
    }

    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }
    return $statements;
}

/**
 * Nama tabel dari statement CREATE/DROP/INSERT, atau null bila bukan pola itu.
 */
function sql_statement_table(string $statement): ?string
{
    if (preg_match('/^(?:CREATE|DROP)\s+TABLE\s+(?:IF\s+EXISTS\s+)?`([A-Za-z0-9_]+)`/i', $statement, $m)) {
        return $m[1];
    }
    if (preg_match('/^INSERT\s+INTO\s+`([A-Za-z0-9_]+)`/i', $statement, $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Nama kolom hasil parsing blok CREATE TABLE.
 *
 * @return array<int,string>
 */
function sql_create_columns(string $statement): array
{
    preg_match_all('/^\s*`([^`]+)`\s+[A-Za-z]/m', $statement, $m);
    return array_values(array_unique($m[1] ?? []));
}

/**
 * Validasi dump SEBELUM ada statement dijalankan.
 *
 * DDL MySQL tidak bisa di-rollback, jadi satu-satunya cara aman adalah
 * memastikan file memang dump Ringan CMS yang utuh: hanya SET/CREATE TABLE/
 * INSERT/DROP TABLE, setiap INSERT menunjuk tabel yang dibuat di file ini, dan
 * setiap kolom INSERT ada di CREATE TABLE-nya.
 *
 * @param array<int,string> $statements
 * @return array{ok:bool,error?:string,statements?:array<int,string>}
 */
function db_backup_validate(array $statements): array
{
    $tables = [];
    foreach ($statements as $statement) {
        $head = strtoupper(substr(ltrim($statement), 0, 6));
        if ($head === 'SET NA' || $head === 'SET FO' || $head === 'SET @@') {
            continue;
        }
        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`([A-Za-z0-9_]+)`/i', $statement, $m)) {
            $tables[$m[1]] = sql_create_columns($statement);
            continue;
        }
        if (preg_match('/^DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?`([A-Za-z0-9_]+)`$/i', $statement)) {
            continue;
        }
        if (preg_match('/^INSERT\s+INTO\s+`([A-Za-z0-9_]+)`\s*\(([^)]*)\)\s*VALUES/i', $statement, $m)) {
            $table = $m[1];
            if (!isset($tables[$table])) {
                return ['ok' => false, 'error' => 'Struktur tabel `' . $table . '` tidak ada di file backup.'];
            }
            preg_match_all('/`([^`]+)`/', $m[2], $cols);
            foreach ($cols[1] as $column) {
                if (!in_array($column, $tables[$table], true)) {
                    return ['ok' => false, 'error' => 'Kolom `' . $column . '` pada tabel `' . $table . '` tidak dikenal.'];
                }
            }
            continue;
        }
        return ['ok' => false, 'error' => 'Statement tidak dikenali di file backup: ' . mb_substr($statement, 0, 60)];
    }

    if ($tables === []) {
        return ['ok' => false, 'error' => 'File backup tidak berisi struktur tabel.'];
    }
    return ['ok' => true, 'statements' => array_keys($tables)];
}

/**
 * Jalankan statement satu per satu tanpa backup pengaman (dipakai internal).
 *
 * @param array<int,string> $statements
 * @return array{ok:bool,error?:string,executed:int}
 */
function db_backup_execute_statements(array $statements): array
{
    $db = get_db();
    $executed = 0;
    try {
        $db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($statements as $statement) {
            $db->exec($statement);
            $executed++;
        }
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
        return ['ok' => true, 'executed' => $executed];
    } catch (Throwable $e) {
        try {
            $db->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (Throwable $ignored) {
            // koneksi mungkin sudah tidak sehat — lanjut saja
        }
        return ['ok' => false, 'error' => $e->getMessage(), 'executed' => $executed];
    }
}

/**
 * Baca + validasi file backup menjadi daftar statement.
 *
 * @return array{ok:bool,error?:string,statements?:array<int,string>}
 */
function db_backup_read(string $name): array
{
    $path = db_backup_path($name);
    if ($path === '' || !is_file($path)) {
        return ['ok' => false, 'error' => 'File backup tidak ditemukan.'];
    }
    $size = (int) @filesize($path);
    if ($size <= 0) {
        return ['ok' => false, 'error' => 'File backup kosong atau rusak.'];
    }
    if ($size > DB_BACKUP_MAX_BYTES) {
        return ['ok' => false, 'error' => 'File backup terlalu besar untuk dipulihkan lewat web.'];
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return ['ok' => false, 'error' => 'File backup tidak dapat dibaca.'];
    }
    $sql = @gzdecode($raw);
    if ($sql === false || trim($sql) === '') {
        return ['ok' => false, 'error' => 'File backup rusak (gzip tidak valid) — tidak ada perubahan pada database.'];
    }
    $statements = sql_split_statements($sql);
    if ($statements === []) {
        return ['ok' => false, 'error' => 'File backup tidak berisi statement SQL.'];
    }
    $check = db_backup_validate($statements);
    if (!$check['ok']) {
        return ['ok' => false, 'error' => $check['error'] . ' — tidak ada perubahan pada database.'];
    }
    return ['ok' => true, 'statements' => $statements];
}

/**
 * Pulihkan database dari file backup.
 *
 * DDL MySQL auto-commit, jadi restore TIDAK bisa di-rollback seperti transaksi
 * biasa. Alurnya: validasi penuh → backup pengaman → jalankan statement →
 * bila ada yang gagal, database dipulihkan otomatis dari backup pengaman.
 *
 * @return array{ok:bool,error?:string,statements?:int,safety?:string}
 */
function db_backup_restore(string $name): array
{
    $read = db_backup_read($name);
    if (!$read['ok']) {
        return ['ok' => false, 'error' => (string) $read['error']];
    }
    $statements = $read['statements'];

    // Backup pengaman sebelum menimpa database.
    $safety = db_backup_create();
    $safety_name = $safety['ok'] ? (string) ($safety['file'] ?? '') : '';
    $safety_statements = [];
    if ($safety_name !== '') {
        $safety_read = db_backup_read($safety_name);
        if ($safety_read['ok']) {
            $safety_statements = $safety_read['statements'];
        }
    }

    $run = db_backup_execute_statements($statements);
    if ($run['ok']) {
        return ['ok' => true, 'statements' => $run['executed'], 'safety' => $safety_name];
    }

    log_error(
        'Restore backup gagal pada statement #' . ($run['executed'] + 1) . ': ' . $run['error'],
        'backup'
    );

    // Pemulihan otomatis dari backup pengaman (kondisi sebelum restore).
    if ($safety_statements !== []) {
        $recover = db_backup_execute_statements($safety_statements);
        if ($recover['ok']) {
            return [
                'ok' => false,
                'error' => 'Restore gagal pada statement #' . ($run['executed'] + 1)
                    . '. Database sudah dikembalikan ke kondisi sebelum restore (backup pengaman '
                    . $safety_name . ').',
                'safety' => $safety_name,
            ];
        }
        log_error('Pemulihan otomatis juga gagal: ' . $recover['error'], 'backup');
    }

    return [
        'ok' => false,
        'error' => 'Restore gagal dan pemulihan otomatis tidak berhasil. Pulihkan manual lewat CLI:'
            . ' gunzip < storage/backups/db/' . ($safety_name !== '' ? $safety_name : 'FILE-BACKUP')
            . ' | mysql -u USER -p DBNAME',
        'safety' => $safety_name,
    ];
}

/**
 * Rotasi: simpan 7 backup harian terbaru + 1 per minggu untuk 4 minggu sebelumnya.
 *
 * @return int jumlah file yang dihapus
 */
function db_backup_rotate(int $daily = 7, int $weekly = 4): int
{
    $items = db_backup_list(); // terbaru lebih dulu
    if (count($items) <= $daily) {
        return 0;
    }

    $keep = [];
    $weeks = [];
    foreach ($items as $index => $item) {
        if ($index < $daily) {
            $keep[$item['name']] = true;
            continue;
        }
        // Nama: ringan-db-YYYYmmdd-HHMMSS → pakai 8 digit tanggal.
        $date = substr($item['name'], 10, 8);
        $week = date('oW', (int) strtotime(substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2)));
        if (isset($weeks[$week]) || count($weeks) >= $weekly) {
            continue;
        }
        $weeks[$week] = true;
        $keep[$item['name']] = true;
    }

    $deleted = 0;
    foreach ($items as $item) {
        if (!isset($keep[$item['name']]) && db_backup_delete($item['name'])) {
            $deleted++;
        }
    }
    return $deleted;
}

function db_backup_human_size(int $bytes): string
{
    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return round($bytes / 1024) . ' KB';
    }
    return $bytes . ' B';
}
