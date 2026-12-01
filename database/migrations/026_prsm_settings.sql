CREATE TABLE IF NOT EXISTS catch_prsm_settings (
  user_id CHAR(36) PRIMARY KEY,
  token_encrypted TEXT NULL,
  changed_at DATETIME(6) NOT NULL,
  retry_at DATETIME(6) NULL,
  INDEX idx_catch_prsm_retry (retry_at),
  CONSTRAINT fk_catch_prsm_settings_user FOREIGN KEY (user_id) REFERENCES catch_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE catch_targets
SET config_json = JSON_REMOVE(config_json, '$.token_encrypted', '$.token'),
    updated_at = UTC_TIMESTAMP(6)
WHERE type = 'prsm_task'
  AND JSON_CONTAINS_PATH(config_json, 'one', '$.token_encrypted', '$.token');
