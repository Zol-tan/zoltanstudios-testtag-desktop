-- ZoltanStudios Test & Tag — phone capture relay
-- Run once in phpMyAdmin against the zoltanst_portal database.

-- Short-lived tokens that let a phone upload to ONE job without logging in.
CREATE TABLE IF NOT EXISTS testtag_capture_tokens (
  id          VARCHAR(64)  NOT NULL,
  user_id     VARCHAR(64)  NOT NULL,
  job_id      VARCHAR(64)  NOT NULL,
  token_hash  CHAR(64)     NOT NULL,
  expires_at  DATETIME     NOT NULL,
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_token (token_hash),
  KEY idx_job (user_id, job_id),
  KEY idx_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Metadata for each captured photo / signature. The image bytes live on
-- disk in /testtag_uploads, not in the database.
CREATE TABLE IF NOT EXISTS testtag_captures (
  id          VARCHAR(64)  NOT NULL,
  user_id     VARCHAR(64)  NOT NULL,
  job_id      VARCHAR(64)  NOT NULL,
  kind        ENUM('photo','signature') NOT NULL DEFAULT 'photo',
  filename    VARCHAR(128) NOT NULL,
  mime        VARCHAR(64)  NOT NULL,
  bytes       INT UNSIGNED NOT NULL DEFAULT 0,
  note        VARCHAR(255) NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_job (user_id, job_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Housekeeping: clear expired tokens. Safe to run any time.
-- DELETE FROM testtag_capture_tokens WHERE expires_at < UTC_TIMESTAMP();
