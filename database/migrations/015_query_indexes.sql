-- Migrasi 015: index untuk query API produksi (F6).
-- updated_since memakai (content_type_id, updated_at); filter JSON tidak
-- memakai generated column di v2.0 agar DDL tetap sederhana.
ALTER TABLE content_entries
  ADD KEY idx_ce_ct_updated (content_type_id, updated_at);
