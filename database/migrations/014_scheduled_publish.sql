-- Migrasi 014: jadwal terbit entri (publish_at).
-- Entri berjadwal tetap berstatus draft sampai waktunya tiba, sehingga API
-- publik (yang hanya membaca published) tidak pernah membocorkannya.

ALTER TABLE content_entries
  ADD COLUMN publish_at DATETIME NULL AFTER status,
  ADD KEY idx_ce_publish_due (status, publish_at);
