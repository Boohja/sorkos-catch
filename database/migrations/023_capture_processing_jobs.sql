ALTER TABLE catch_jobs
  ADD COLUMN capture_id CHAR(36) NULL AFTER id,
  ADD COLUMN lock_token CHAR(36) NULL AFTER locked_at,
  ADD UNIQUE KEY uq_catch_jobs_capture_type (capture_id, type),
  ADD CONSTRAINT fk_catch_jobs_capture FOREIGN KEY (capture_id) REFERENCES catch_captures(id) ON DELETE CASCADE;

INSERT INTO catch_jobs (id, capture_id, type, payload_json, available_at, created_at)
SELECT UUID(), id, 'capture.link', JSON_OBJECT(), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
FROM catch_captures
WHERE url REGEXP '^https?://'
  AND (
    COALESCE(JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.link_preview_fetch.status')), 'pending') IN ('pending', 'retry')
    OR LOWER(url) REGEXP '^https?://([a-z0-9-]+[.])*tiktok[.]com([/:?#]|$)'
  );
