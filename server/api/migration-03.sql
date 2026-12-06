-- ============================================================
--  ZoltanStudios Portal - Migration 03
--  Job-based Test & Tag (replaces the single-item version from
--  migration-02). Mirrors the desktop app's data model.
--
--  Runs safely whether or not migration-02 was applied.
--  The old single-item test_tag_records table is left in place
--  (harmless) - the app now uses tt_jobs + tt_items instead.
--
--  HOW TO RUN
--    phpMyAdmin > select zoltanst_portal > SQL tab > paste > Go
--
--  IF YOU SEE "table already exists" it has already run.
-- ============================================================

-- ------------------------------------------------------------
-- tt_jobs  (one job = client + site + tester + many items)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tt_jobs (
  id             CHAR(20)     NOT NULL,
  cert_number    VARCHAR(30)  NOT NULL,
  client_id      CHAR(20)     DEFAULT NULL,   -- optional link to a portal user
  client_name    VARCHAR(200) NOT NULL DEFAULT '',
  client_company VARCHAR(200) NOT NULL DEFAULT '',
  client_email   VARCHAR(255) NOT NULL DEFAULT '',
  client_phone   VARCHAR(50)  NOT NULL DEFAULT '',
  site_address   VARCHAR(300) NOT NULL DEFAULT '',
  environment    VARCHAR(50)  NOT NULL DEFAULT '',
  retest_months  INT UNSIGNED NOT NULL DEFAULT 12,
  test_date      DATE         NOT NULL,
  next_test_date DATE         DEFAULT NULL,
  tester_name    VARCHAR(100) NOT NULL DEFAULT '',
  tester_license VARCHAR(100) NOT NULL DEFAULT '',
  status         VARCHAR(20)  NOT NULL DEFAULT 'draft',  -- draft|final
  source         VARCHAR(20)  NOT NULL DEFAULT 'panel',  -- panel|desktop
  external_id    VARCHAR(64)  DEFAULT NULL,   -- the desktop app's UUID (dedupe)
  notes          TEXT,
  created_at     DATETIME     NOT NULL,
  last_updated   DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_cert_number (cert_number),
  UNIQUE KEY uniq_external_id (external_id),
  KEY idx_ttj_client (client_id),
  KEY idx_ttj_next (next_test_date),
  KEY idx_ttj_test (test_date),
  CONSTRAINT fk_ttj_client FOREIGN KEY (client_id)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- tt_items  (each tested appliance; qr_id is the public verify key)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tt_items (
  id                CHAR(20)     NOT NULL,
  job_id            CHAR(20)     NOT NULL,
  qr_id             VARCHAR(20)  NOT NULL,     -- ZS-E3Y2, scanned by verify page
  item_type         VARCHAR(20)  NOT NULL DEFAULT 'standard',
  asset_id          VARCHAR(50)  NOT NULL DEFAULT '',
  description        VARCHAR(255) NOT NULL DEFAULT '',
  make_model        VARCHAR(200) NOT NULL DEFAULT '',
  serial_number     VARCHAR(120) NOT NULL DEFAULT '',
  location          VARCHAR(200) NOT NULL DEFAULT '',
  equipment_class   VARCHAR(10)  NOT NULL DEFAULT '',   -- I / II
  visual            VARCHAR(10)  NOT NULL DEFAULT 'pass',
  earth_continuity  VARCHAR(20)  NOT NULL DEFAULT '',
  insulation_resistance VARCHAR(20) NOT NULL DEFAULT '',
  insulation_test_voltage VARCHAR(20) NOT NULL DEFAULT '',
  leakage_current   VARCHAR(20)  NOT NULL DEFAULT '',
  rcd_test          VARCHAR(20)  NOT NULL DEFAULT 'n/a',
  rcd_trip_enabled  TINYINT(1)   NOT NULL DEFAULT 0,
  rcd_type          VARCHAR(10)  NOT NULL DEFAULT '',
  rcd_test_mode     VARCHAR(20)  NOT NULL DEFAULT 'time',
  rcd_trip_current_setting VARCHAR(20) NOT NULL DEFAULT '',
  rcd_measured_trip_time_ms VARCHAR(20) NOT NULL DEFAULT '',
  rcd_measured_trip_current_ma VARCHAR(20) NOT NULL DEFAULT '',
  overall_result    VARCHAR(10)  NOT NULL DEFAULT 'pass', -- pass | fail
  override_result   TINYINT(1)   NOT NULL DEFAULT 0,
  notes             TEXT,
  sort_order        INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_qr_id (qr_id),
  KEY idx_tti_job (job_id, sort_order),
  KEY idx_tti_result (overall_result),
  CONSTRAINT fk_tti_job FOREIGN KEY (job_id)
    REFERENCES tt_jobs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- API tokens for the desktop app to push jobs without a browser session
CREATE TABLE IF NOT EXISTS api_tokens (
  id          CHAR(20)     NOT NULL,
  label       VARCHAR(100) NOT NULL DEFAULT '',
  token_hash  CHAR(64)     NOT NULL,
  scope       VARCHAR(50)  NOT NULL DEFAULT 'testtag_push',
  last_used   DATETIME     DEFAULT NULL,
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_token_hash (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT 'tt_jobs' AS table_name, COUNT(*) AS row_count FROM tt_jobs
UNION ALL SELECT 'tt_items', COUNT(*) FROM tt_items
UNION ALL SELECT 'api_tokens', COUNT(*) FROM api_tokens;
