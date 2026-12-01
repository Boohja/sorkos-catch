CREATE TABLE IF NOT EXISTS catch_filters (
  id CHAR(36) PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  name VARCHAR(120) NOT NULL,
  enabled BOOLEAN NOT NULL DEFAULT TRUE,
  threshold TINYINT UNSIGNED NOT NULL,
  conditions_json JSON NOT NULL,
  categories_json JSON NOT NULL,
  tags_json JSON NOT NULL,
  action_id CHAR(36) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  INDEX idx_catch_filters_user (user_id, enabled, created_at),
  FOREIGN KEY (user_id) REFERENCES catch_users(id) ON DELETE CASCADE,
  FOREIGN KEY (action_id) REFERENCES catch_actions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS catch_capture_categories (
  capture_id CHAR(36) NOT NULL,
  name VARCHAR(100) NOT NULL,
  PRIMARY KEY (capture_id, name),
  INDEX idx_catch_capture_categories_name (name, capture_id),
  FOREIGN KEY (capture_id) REFERENCES catch_captures(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS catch_filter_action_runs (
  capture_id CHAR(36) NOT NULL,
  action_id CHAR(36) NOT NULL,
  started_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (capture_id, action_id),
  FOREIGN KEY (capture_id) REFERENCES catch_captures(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
