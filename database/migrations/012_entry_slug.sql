-- Migrasi 012: slug entri (kontrak URL frontend) + sumber slug per content type.
-- MySQL mengizinkan banyak NULL pada unique index, jadi index aman dibuat
-- sebelum entri lama di-backfill lewat `php bin/backfill_slugs.php`.

ALTER TABLE content_entries
  ADD COLUMN slug VARCHAR(190) NULL AFTER status,
  ADD UNIQUE KEY uq_ce_ct_slug (content_type_id, slug);

ALTER TABLE content_types
  ADD COLUMN slug_source VARCHAR(100) NULL AFTER description;
