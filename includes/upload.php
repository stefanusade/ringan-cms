<?php
/**
 * Validasi & penanganan file upload yang aman.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/s3.php';
require_once __DIR__ . '/media.php';

const UPLOAD_MIME_MAP = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
    'application/pdf' => 'pdf',
    'text/plain' => 'txt',
    'text/csv' => 'csv',
    'application/zip' => 'zip',
    'application/msword' => 'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-excel' => 'xls',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/vnd.ms-powerpoint' => 'ppt',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
];

const IMAGE_MIME_MAP = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
    'image/x-icon' => 'ico',
    'image/vnd.microsoft.icon' => 'ico',
];

function upload_error_message(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Ukuran file melebihi batas.',
        UPLOAD_ERR_PARTIAL => 'File hanya ter-upload sebagian.',
        UPLOAD_ERR_NO_FILE => 'Tidak ada file yang diupload.',
        UPLOAD_ERR_NO_TMP_DIR => 'Direktori temporary server tidak tersedia.',
        UPLOAD_ERR_CANT_WRITE => 'Gagal menulis file di server.',
        UPLOAD_ERR_EXTENSION => 'Upload diblokir oleh ekstensi server.',
        default => 'Terjadi kesalahan saat upload.',
    };
}

/**
 * @return array{ok:true,path:string,mime:string}|array{ok:false,error:string}
 */
function handle_upload(array $file, bool $image_only = false, ?int $uploaded_by = null): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => upload_error_message((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE))];
    }
    if (($file['size'] ?? 0) > MAX_UPLOAD_SIZE) {
        return ['ok' => false, 'error' => 'Ukuran file maksimal ' . round(MAX_UPLOAD_SIZE / 1048576, 1) . ' MB.'];
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'File upload tidak valid.'];
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    if ($mime === false) {
        return ['ok' => false, 'error' => 'Tidak dapat memverifikasi tipe file.'];
    }
    $map = $image_only ? IMAGE_MIME_MAP : UPLOAD_MIME_MAP;
    if (!isset($map[$mime])) {
        return ['ok' => false, 'error' => 'Tipe file tidak diizinkan.'];
    }
    $ext = $map[$mime];
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    $subdir = date('Y/m');
    $dir = UPLOAD_DIR . '/' . $subdir;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Gagal membuat direktori penyimpanan.'];
    }
    $full_path = $dir . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $full_path)) {
        return ['ok' => false, 'error' => 'Gagal menyimpan file.'];
    }
    @chmod($full_path, 0640);
    $relative = $subdir . '/' . $name;
    $finalize = finalize_uploaded_media($full_path, $relative, $mime, $image_only);
    if (!$finalize['ok']) {
        @unlink($full_path);
        return ['ok' => false, 'error' => $finalize['error']];
    }
    $size = is_file($full_path) ? (int) filesize($full_path) : (int) ($file['size'] ?? 0);
    media_register(
        $relative,
        (string) ($file['name'] ?? $name),
        $mime,
        $size,
        $uploaded_by,
        null,
        $finalize['width'] ?? null,
        $finalize['height'] ?? null
    );
    return ['ok' => true, 'path' => $relative, 'mime' => $mime];
}

/**
 * Simpan isi file biner (hasil decode data URI / unduhan) lewat pipeline upload aman.
 *
 * @return array{ok:true,path:string,mime:string}|array{ok:false,error:string}
 */
function save_binary_upload(
    string $binary,
    bool $image_only = false,
    ?int $uploaded_by = null,
    string $original_name = '',
    ?string $claimed_mime = null
): array {
    if ($binary === '') {
        return ['ok' => false, 'error' => 'File kosong.'];
    }
    if (strlen($binary) > MAX_UPLOAD_SIZE) {
        return ['ok' => false, 'error' => 'Ukuran file melebihi batas.'];
    }
    $tmp = tempnam(sys_get_temp_dir(), 'rcm');
    if ($tmp === false) {
        return ['ok' => false, 'error' => 'Gagal membuat file temporary.'];
    }
    if (file_put_contents($tmp, $binary) === false) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'Gagal menulis file temporary.'];
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $real_mime = $finfo->file($tmp);
    @unlink($tmp);
    if ($real_mime === false) {
        return ['ok' => false, 'error' => 'Tidak dapat memverifikasi tipe file.'];
    }
    if ($claimed_mime !== null && $real_mime !== strtolower($claimed_mime)) {
        return ['ok' => false, 'error' => 'Isi file tidak sesuai dengan tipe yang diklaim.'];
    }
    $map = $image_only ? IMAGE_MIME_MAP : UPLOAD_MIME_MAP;
    if (!isset($map[$real_mime])) {
        return ['ok' => false, 'error' => 'Tipe file tidak diizinkan.'];
    }
    $ext = $map[$real_mime];
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    $subdir = date('Y/m');
    $dir = UPLOAD_DIR . '/' . $subdir;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Gagal membuat direktori penyimpanan.'];
    }
    $full_path = $dir . '/' . $name;
    if (file_put_contents($full_path, $binary) === false) {
        return ['ok' => false, 'error' => 'Gagal menyimpan file.'];
    }
    @chmod($full_path, 0640);
    $relative = $subdir . '/' . $name;
    $finalize = finalize_uploaded_media($full_path, $relative, $real_mime, $image_only);
    if (!$finalize['ok']) {
        @unlink($full_path);
        return ['ok' => false, 'error' => $finalize['error']];
    }
    $size = is_file($full_path) ? (int) filesize($full_path) : strlen($binary);
    $original_name = trim(str_replace('\\', '/', $original_name));
    $original_name = mb_substr(basename($original_name), 0, 255);
    $original_name = preg_replace('/[\x00-\x1F\x7F]/u', '', $original_name) ?? '';
    if ($original_name === '') {
        $original_name = 'upload-' . date('Ymd-His');
    }
    if (pathinfo($original_name, PATHINFO_EXTENSION) === '') {
        $original_name .= '.' . $ext;
    }
    media_register(
        $relative,
        $original_name,
        $real_mime,
        $size,
        $uploaded_by,
        null,
        $finalize['width'] ?? null,
        $finalize['height'] ?? null
    );
    return ['ok' => true, 'path' => $relative, 'mime' => $real_mime];
}

/**
 * Simpan upload berbasis data URI (base64) dari API.
 *
 * @return array{ok:true,path:string}|array{ok:false,error:string}
 */
function save_base64_upload(string $data_uri, bool $image_only = false, ?int $uploaded_by = null): array
{
    if (!preg_match('#^data:([a-z0-9.+-]+/[a-z0-9.+-]+);base64,(.+)$#is', $data_uri, $m)) {
        return ['ok' => false, 'error' => 'Format data URI tidak valid.'];
    }
    $mime = strtolower($m[1]);
    $binary = base64_decode($m[2], true);
    if ($binary === false || $binary === '') {
        return ['ok' => false, 'error' => 'Data base64 tidak valid.'];
    }
    $map = $image_only ? IMAGE_MIME_MAP : UPLOAD_MIME_MAP;
    if (!isset($map[$mime])) {
        return ['ok' => false, 'error' => 'Tipe file tidak diizinkan.'];
    }
    $result = save_binary_upload(
        $binary,
        $image_only,
        $uploaded_by,
        'upload-' . date('Ymd-His'),
        $mime
    );
    if (!$result['ok']) {
        return $result;
    }
    return ['ok' => true, 'path' => $result['path']];
}

/**
 * Cek path relatif upload aman & file-nya benar-benar ada.
 */
function valid_upload_path(string $relative_path): bool
{
    if ($relative_path === '' || str_contains($relative_path, '..') || str_starts_with($relative_path, '/')) {
        return false;
    }
    $full = realpath(UPLOAD_DIR . '/' . $relative_path);
    $base = realpath(UPLOAD_DIR);
    return $full !== false && $base !== false && str_starts_with($full, $base . DIRECTORY_SEPARATOR) && is_file($full);
}

function delete_upload(string $relative_path): void
{
    if ($relative_path === '') {
        return;
    }
    if (valid_upload_path($relative_path)) {
        @unlink(UPLOAD_DIR . '/' . $relative_path);
    }
    // Hapus juga objek jarak jauh bila offload aktif (best-effort).
    try {
        if (media_offload_active()) {
            s3_delete_object($relative_path);
        }
    } catch (Throwable $e) {
        // abaikan — penghapusan jarak jauh tidak boleh menggagalkan request
    }
    // Jaga konsistensi pustaka media.
    media_delete_by_path($relative_path);
}

/* ===== Media: kompresi gambar (GD) & finalisasi upload ===== */

/**
 * Kompres/resize gambar JPEG/PNG/WebP memakai GD. ICO & GIF dibiarkan.
 */
function compress_image_file(string $full_path, string $mime): void
{
    if (!function_exists('imagecreatetruecolor')) {
        return;
    }
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return;
    }
    switch ($mime) {
        case 'image/jpeg':
            $src = @imagecreatefromjpeg($full_path);
            break;
        case 'image/png':
            $src = @imagecreatefrompng($full_path);
            break;
        case 'image/webp':
            $src = @imagecreatefromwebp($full_path);
            break;
        default:
            return;
    }
    if ($src === false) {
        return;
    }
    $max_width = max(100, (int) media_config('max_width', '1920'));
    $quality = max(10, min(100, (int) media_config('quality', '82')));
    $w = imagesx($src);
    $h = imagesy($src);
    $resized = false;
    if ($w > $max_width) {
        $nw = $max_width;
        $nh = (int) max(1, round($h * $max_width / $w));
        $dst = imagecreatetruecolor($nw, $nh);
        if ($dst !== false) {
            if ($mime === 'image/png' || $mime === 'image/webp') {
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
            }
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $src = $dst;
            $resized = true;
        }
    }
    switch ($mime) {
        case 'image/jpeg':
            imagejpeg($src, $full_path, $quality);
            break;
        case 'image/webp':
            imagewebp($src, $full_path, $quality);
            break;
        case 'image/png':
            // PNG lossless: tulis ulang hanya bila di-resize
            if ($resized) {
                imagepng($src, $full_path, 9);
            }
            break;
    }
}

/**
 * Pasca-proses media tersimpan: kompresi (gambar) + offload S3/R2 bila aktif.
 *
 * Dimensi diambil SETELAH kompresi/resize dan SEBELUM file lokal dihapus oleh
 * offload, supaya width/height yang disimpan adalah ukuran final.
 *
 * @return array{ok:bool,error?:string,width?:?int,height?:?int}
 */
function finalize_uploaded_media(string $full_path, string $relative_path, string $mime, bool $is_image): array
{
    if ($is_image && media_compress_enabled()) {
        compress_image_file($full_path, $mime);
    }
    $width = null;
    $height = null;
    if ($is_image && is_file($full_path)) {
        $info = @getimagesize($full_path);
        if (is_array($info) && ($info[0] ?? 0) > 0 && ($info[1] ?? 0) > 0) {
            $width = (int) $info[0];
            $height = (int) $info[1];
        }
    }
    if (media_offload_active()) {
        $res = s3_put_object($relative_path, $full_path, $mime);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => 'Offload media gagal: ' . ($res['error'] ?? 'kesalahan tidak diketahui')];
        }
        if (!media_keep_local()) {
            @unlink($full_path);
        }
    }
    return ['ok' => true, 'width' => $width, 'height' => $height];
}
