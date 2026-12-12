-- Migrasi 018: idempotency key untuk POST API (F10).
-- Yang disimpan hash SHA-256 key (bukan key asli). Baris > 24 jam dibersihkan
-- oleh cron (rate_log_cleanup) dan sesekali saat ada request baru.
CREATE TABLE IF NOT EXISTS idempotency_keys (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  key_hash CHAR(64) NOT NULL,
  content_type_id INT UNSIGNED NOT NULL,
  entry_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_idem_key (key_hash, content_type_id),
  KEY idx_idem_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
