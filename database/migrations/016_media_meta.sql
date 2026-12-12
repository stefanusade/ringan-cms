-- Migrasi 016: metadata media (F7) — alt text + dimensi gambar.
-- alt_text dipakai frontend untuk <img alt>; width/height mencegah CLS.
ALTER TABLE media
  ADD COLUMN alt_text VARCHAR(255) NULL AFTER original_name,
  ADD COLUMN width INT UNSIGNED NULL AFTER size,
  ADD COLUMN height INT UNSIGNED NULL AFTER width;
