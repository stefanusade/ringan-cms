-- Migrasi 013: revisi entri (snapshot sebelum update) + rollback.
-- Revisi ikut terhapus bila entri dihapus permanen (FK cascade).

CREATE TABLE IF NOT EXISTS entry_revisions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  entry_id INT UNSIGNED NOT NULL,
  status VARCHAR(20) NOT NULL,
  slug VARCHAR(190) NULL,
  data JSON NOT NULL,
  revision_note VARCHAR(190) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_er_entry (entry_id, id),
  CONSTRAINT fk_er_entry FOREIGN KEY (entry_id) REFERENCES content_entries(id) ON DELETE CASCADE,
  CONSTRAINT fk_er_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
