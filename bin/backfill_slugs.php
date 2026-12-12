<?php
/**
 * Backfill slug untuk entri lama (CLI).
 *
 * Pemakaian:
 *   php bin/backfill_slugs.php
 *   php bin/backfill_slugs.php --content-type=posts
 *
 * Slug dibuat dari field sumber (content_types.slug_source) atau field teks
 * pertama. Bentrok diselesaikan dengan sufiks -2, -3, dst.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Perintah ini hanya boleh dijalankan dari CLI.\n");
}

define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/content_types.php';
require_once APP_ROOT . '/includes/content_entries.php';
require_once APP_ROOT . '/includes/slug.php';

if (!entry_slug_supported()) {
    fwrite(STDERR, "Kolom slug belum ada. Jalankan migrasi 012 (menu Updates) lebih dulu.\n");
    exit(1);
}

$content_type_id = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--content-type=')) {
        $ct_slug = trim(substr($arg, strlen('--content-type=')));
        $ct = $ct_slug !== '' ? get_content_type_by_slug($ct_slug) : null;
        if ($ct === null) {
            fwrite(STDERR, "Content type tidak ditemukan: {$ct_slug}\n");
            exit(1);
        }
        $content_type_id = (int) $ct['id'];
    }
}

try {
    $stats = entry_slug_backfill($content_type_id);
} catch (Throwable $e) {
    fwrite(STDERR, 'Backfill gagal: ' . $e->getMessage() . "\n");
    exit(1);
}

printf(
    "Backfill selesai: %d entri diberi slug, %d dilewati (tanpa field teks), %d bentrok diberi sufiks.\n",
    $stats['updated'],
    $stats['skipped'],
    $stats['collisions']
);
