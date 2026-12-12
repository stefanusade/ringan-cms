<?php
/**
 * Edit entri.
 */

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__, 2));
}
require_once APP_ROOT . '/config/config.php';
require_once APP_ROOT . '/config/db.php';
require_once APP_ROOT . '/includes/auth.php';
require_once APP_ROOT . '/includes/permissions.php';
require_once APP_ROOT . '/includes/response.php';
require_once APP_ROOT . '/includes/content_types.php';
require_once APP_ROOT . '/includes/content_entries.php';
require_once APP_ROOT . '/includes/slug.php';
require_once APP_ROOT . '/includes/preview.php';
require_once APP_ROOT . '/includes/revisions.php';
require_once APP_ROOT . '/includes/render.php';
require_once APP_ROOT . '/includes/upload.php';
require_once APP_ROOT . '/includes/audit_log.php';
require_once APP_ROOT . '/includes/webhooks.php';
require_once APP_ROOT . '/includes/taxonomies.php';
require_once APP_ROOT . '/includes/scheduler.php';
require_once APP_ROOT . '/admin/partials/header.php';
require_once APP_ROOT . '/admin/partials/footer.php';

$user = require_login();
if (!can_write_entries($user)) {
    http_response_code(403);
    exit('403 — Anda tidak memiliki akses untuk menulis entri.');
}

$id = (int) ($_GET['id'] ?? 0);
$ct_id = (int) ($_GET['content_type'] ?? 0);
$ct = get_content_type($ct_id);
if ($ct === null) {
    http_response_code(404);
    exit('Content type tidak ditemukan.');
}
$entry = get_entry_for_content_type($id, $ct_id);
if ($entry === null) {
    http_response_code(404);
    exit('Entri tidak ditemukan.');
}
if (entry_is_trashed($entry)) {
    flash_set('error', 'Entri #' . $id . ' ada di Trash. Pulihkan terlebih dahulu sebelum mengedit.');
    redirect_admin('entries?content_type=' . $ct_id . '&status=trash');
}
$fields = get_fields($ct_id);
$existing = decode_entry_data($entry);
$taxonomies = get_taxonomies_with_terms($ct_id);
$entry_term_ids = [];
foreach (get_entry_terms($id) as $et) {
    $entry_term_ids[(int) $et['taxonomy_id']][] = (int) $et['term_id'];
}

$errors = [];
$form_data = $existing;
$form_status = $entry['status'];
$form_slug = (string) ($entry['slug'] ?? '');
$form_publish_at = publish_at_input_value($entry['publish_at'] ?? null);
$upload_errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $raw = is_array($_POST['data'] ?? null) ? $_POST['data'] : [];
    $files = $_FILES['data_file'] ?? [];
    $delete_files = is_array($_POST['data_delete_file'] ?? null) ? $_POST['data_delete_file'] : [];
    $delete_gallery = is_array($_POST['data_delete_gallery'] ?? null) ? $_POST['data_delete_gallery'] : [];
    $form_status = sanitize_text($_POST['status'] ?? $entry['status']);
    if (!in_array($form_status, entry_statuses(), true)) {
        $form_status = $entry['status'];
    }
    $form_slug = sanitize_text($_POST['slug'] ?? '');
    $form_publish_at = sanitize_text($_POST['publish_at'] ?? '');
    $publish_at_value = publish_at_normalize($form_publish_at);
    if ($form_publish_at !== '' && $publish_at_value === null) {
        $errors['publish_at'] = ['Jadwal terbit tidak valid (format: tanggal dan jam).'];
    }

    $payload = [];
    foreach ($fields as $field) {
        $key = $field['field_key'];
        $type = $field['field_type'];
        $current = $existing[$key] ?? null;
        if ($type === 'gallery') {
            $gallery_current = is_array($current) ? $current : [];
            $delete_ix = isset($delete_gallery[$key]) && is_array($delete_gallery[$key]) ? array_map('intval', $delete_gallery[$key]) : [];
            $kept = [];
            foreach ($gallery_current as $gi => $gpath) {
                if (in_array($gi, $delete_ix, true)) {
                    delete_upload($gpath);
                } else {
                    $kept[] = $gpath;
                }
            }
            $uploaded = [];
            if (isset($files['name'][$key]) && is_array($files['name'][$key])) {
                $count = count($files['name'][$key]);
                for ($gi = 0; $gi < $count; $gi++) {
                    $gfile = [
                        'name' => $files['name'][$key][$gi],
                        'type' => $files['type'][$key][$gi] ?? '',
                        'tmp_name' => $files['tmp_name'][$key][$gi] ?? '',
                        'error' => $files['error'][$key][$gi] ?? UPLOAD_ERR_NO_FILE,
                        'size' => $files['size'][$key][$gi] ?? 0,
                    ];
                    if ($gfile['error'] !== UPLOAD_ERR_NO_FILE) {
                        $gup = handle_upload($gfile, true, (int) $user['id']);
                        if ($gup['ok']) {
                            $uploaded[] = $gup['path'];
                        } else {
                            $upload_errors[$key] = array_merge($upload_errors[$key] ?? [], [$gup['error']]);
                        }
                    }
                }
            }
            $payload[$key] = array_values(array_merge($kept, $uploaded));
        } elseif (in_array($type, ['image', 'file'], true)) {
            $has_file = isset($files['name'][$key]) && is_string($files['name'][$key]) && $files['name'][$key] !== '';
            $delete = !empty($delete_files[$key]);
            if ($has_file) {
                $upload = handle_upload([
                    'name' => $files['name'][$key],
                    'type' => $files['type'][$key] ?? '',
                    'tmp_name' => $files['tmp_name'][$key] ?? '',
                    'error' => $files['error'][$key] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $files['size'][$key] ?? 0,
                ], $type === 'image', (int) $user['id']);
                if ($upload['ok']) {
                    if (is_string($current) && $current !== '') {
                        delete_upload($current);
                    }
                    $payload[$key] = $upload['path'];
                } else {
                    $upload_errors[$key] = [$upload['error']];
                }
            } elseif ($delete) {
                if (is_string($current) && $current !== '') {
                    delete_upload($current);
                }
                $payload[$key] = null;
            } else {
                $payload[$key] = $current;
            }
        } elseif (array_key_exists($key, $raw)) {
            $payload[$key] = $raw[$key];
        } else {
            $payload[$key] = $current;
        }
        $form_data[$key] = $payload[$key] ?? null;
    }

    $result = validate_entry_payload($payload, $fields, false, $form_status !== 'draft');
    $errors = $result['errors'];
    foreach ($upload_errors as $k => $msgs) {
        $errors[$k] = array_merge($errors[$k] ?? [], $msgs);
    }

    $term_ids_by_tax = collect_entry_terms_from_post($taxonomies, $_POST);

    if ($errors === []) {
        // Slug: kosong = pertahankan slug lama (URL stabil). Entri lama tanpa
        // slug akan dibuatkan slug otomatis saat disimpan.
        $slug_arg = null;
        if (entry_slug_supported()) {
            if ($form_slug !== '') {
                $slug_arg = entry_slug_prepare($ct_id, $form_slug, $result['data'], $fields, $ct, $id);
            } elseif (trim((string) ($entry['slug'] ?? '')) === '') {
                $slug_arg = entry_slug_prepare($ct_id, '', $result['data'], $fields, $ct, $id);
            }
        }
        update_entry($id, $result['data'], $form_status, $slug_arg);
        // Jadwal hanya berlaku untuk draft; begitu published, jadwal dibersihkan.
        set_entry_publish_at($id, $form_status === 'draft' ? $publish_at_value : null);
        $all_term_ids = [];
        foreach ($term_ids_by_tax as $ids) {
            $all_term_ids = array_merge($all_term_ids, $ids);
        }
        set_entry_terms($id, $all_term_ids);
        log_audit('update_entry', 'content_entries', (string) $id, (int) $user['id']);
        $old_status = (string) $entry['status'];
        if ($form_status === 'published') {
            webhook_queue_event(
                $old_status === 'published' ? 'entry.updated' : 'entry.published',
                $ct,
                $id,
                $user,
                ['status' => 'published', 'via' => 'admin']
            );
        } elseif ($old_status === 'published') {
            webhook_queue_event('entry.unpublished', $ct, $id, $user, ['status' => $form_status, 'via' => 'admin']);
        }
        flash_set('success', 'Entri #' . $id . ' diperbarui.');
        redirect_admin('entries?content_type=' . $ct_id);
    }
}

$preview_url = preview_url_for($entry, $ct);
$revision_total = revision_count($id);

admin_header('Edit Entri #' . $id . ': ' . $ct['label'], 'entries');
?>
<p class="muted">Content Type: <strong><?= e($ct['label']) ?></strong> — <a href="<?= e(admin_url('entries?content_type=' . $ct_id)) ?>">kembali</a>
  · <a href="<?= e(admin_url('entries/revisions?id=' . $id . '&content_type=' . $ct_id)) ?>">Riwayat (<?= (int) $revision_total ?>)</a>
  <?php if ($preview_url !== ''): ?>
    · <a class="btn btn-small" href="<?= e($preview_url) ?>" target="_blank" rel="noopener">Preview<?= $form_status !== 'published' ? ' (draft)' : '' ?></a>
    <button type="button" class="btn btn-small" data-copy="<?= e($preview_url) ?>">Copy tautan preview</button>
  <?php endif; ?>
</p>
<form method="post" action="<?= e(admin_url('entries/edit?id=' . $id . '&content_type=' . $ct_id)) ?>" enctype="multipart/form-data" class="card">
  <?= csrf_field() ?>
  <?= render_errors($errors) ?>
  <?php if (entry_slug_supported()): ?>
    <?php $slug_source = entry_slug_source_field($ct, $fields); ?>
    <div class="form-group">
      <label for="slug">Slug (URL)</label>
      <div class="slug-row">
        <input type="text" id="slug" name="slug" value="<?= e($form_slug) ?>" placeholder="otomatis dari judul" maxlength="100"
               data-slug-input data-slug-source="<?= $slug_source !== null ? 'field_' . e($slug_source['field_key']) : '' ?>">
        <button type="button" class="btn btn-small" data-slug-generate>Dari judul</button>
      </div>
      <small class="hint">Mengubah judul tidak mengubah slug otomatis — URL tetap stabil. Kosongkan untuk mempertahankan slug saat ini.</small>
    </div>
  <?php endif; ?>
  <?php foreach ($fields as $field): ?>
    <?php $value = $form_data[$field['field_key']] ?? null; ?>
    <div class="form-group">
      <label for="field_<?= e($field['field_key']) ?>"><?= e($field['label']) ?><?= $field['is_required'] ? ' <span class="req">*</span>' : '' ?></label>
      <?= render_field_input($field, $value) ?>
    </div>
  <?php endforeach; ?>
  <?php if ($taxonomies !== []): ?>
  <div class="form-group">
    <label>Taksonomi</label>
    <?php foreach ($taxonomies as $tax): ?>
      <div class="taxonomy-box">
        <strong><?= e($tax['label']) ?></strong>
        <div class="taxonomy-options">
          <?php if ($tax['terms'] === []): ?>
            <span class="muted">Belum ada term — <a href="<?= e(admin_url('taxonomies/terms?taxonomy=' . (int) $tax['id'])) ?>" target="_blank" rel="noopener">kelola term</a>.</span>
          <?php else: ?>
            <?php foreach ($tax['terms'] as $term): ?>
              <label class="checkbox-inline">
                <input type="checkbox" name="terms[<?= (int) $tax['id'] ?>][]" value="<?= (int) $term['id'] ?>"<?= in_array((int) $term['id'], $entry_term_ids[(int) $tax['id']] ?? [], true) ? ' checked' : '' ?>>
                <?= e($term['name']) ?>
              </label>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
        <small class="hint">Term baru (pisah koma): <input type="text" class="taxonomy-new" name="new_terms[<?= (int) $tax['id'] ?>]" placeholder="mis. Berita, Opini" autocomplete="off"></small>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <div class="form-group">
    <label for="status">Status</label>
    <select id="status" name="status">
      <?php foreach (entry_statuses() as $s): ?>
        <option value="<?= e($s) ?>"<?= $form_status === $s ? ' selected' : '' ?>><?= e($s) ?></option>
      <?php endforeach; ?>
    </select>
    <small class="hint">Field bertanda * (wajib) hanya dicek saat status bukan <em>draft</em> — entri draft bisa disimpan meski field wajib kosong.</small>
  </div>
  <?php if (schedule_supported()): ?>
  <div class="form-group">
    <label for="publish_at">Jadwalkan Terbit (opsional)</label>
    <input type="datetime-local" id="publish_at" name="publish_at" value="<?= e($form_publish_at) ?>">
    <small class="hint">Entri tetap <em>draft</em> sampai waktu ini lewat; cron akan menerbitkannya. Diabaikan bila status bukan draft.</small>
  </div>
  <?php endif; ?>
  <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
  <a class="btn" href="<?= e(admin_url('entries?content_type=' . $ct_id)) ?>">Batal</a>
</form>
<?php
admin_footer();
