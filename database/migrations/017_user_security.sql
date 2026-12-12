-- Migrasi 017: keamanan akun — 2FA TOTP + reset password tanpa SMTP.
--   totp_secret          : secret base32 (perlu plaintext untuk verifikasi)
--   totp_recovery_hash   : JSON berisi hash Argon2id 8 recovery code
--   reset_token_hash     : SHA-256 token reset (token asli tidak pernah disimpan)
--   must_change_password : paksa ganti password setelah reset lewat CLI/admin

ALTER TABLE users
  ADD COLUMN totp_secret VARCHAR(64) NULL,
  ADD COLUMN totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN totp_recovery_hash TEXT NULL,
  ADD COLUMN reset_token_hash CHAR(64) NULL,
  ADD COLUMN reset_expires_at DATETIME NULL,
  ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  ADD KEY idx_users_reset_token (reset_token_hash);
