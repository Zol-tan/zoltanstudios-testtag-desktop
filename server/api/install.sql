-- ============================================================
--  ZoltanStudios Client Portal - COMPLETE INSTALL
--
--  HOW TO RUN (phpMyAdmin):
--    1. cPanel > MySQL Databases: create a database + user, and
--       tick ALL PRIVILEGES when adding the user to the database.
--    2. cPanel > phpMyAdmin: click your NEW database in the left
--       sidebar first (do not run this on the server root).
--    3. Open the "SQL" tab, paste this entire file, press Go.
--
--  Creates all 8 tables AND your administrator account.
--  Safe to re-run: it will not duplicate the admin account.
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
-- ------------------------------------------------------------
-- users  (replaces Firebase Auth + the 'users' collection)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
  id              CHAR(20)     NOT NULL,
  email           VARCHAR(255) NOT NULL,
  password_hash   VARCHAR(255) NOT NULL,
  first_name      VARCHAR(100) NOT NULL DEFAULT '',
  last_name       VARCHAR(100) NOT NULL DEFAULT '',
  company         VARCHAR(200) NOT NULL DEFAULT '',
  phone           VARCHAR(50)  NOT NULL DEFAULT '',
  role            VARCHAR(20)  NOT NULL DEFAULT 'client',
  is_admin        TINYINT(1)   NOT NULL DEFAULT 0,
  is_active       TINYINT(1)   NOT NULL DEFAULT 1,
  reset_token     CHAR(64)     DEFAULT NULL,
  reset_expires   DATETIME     DEFAULT NULL,
  failed_logins   INT UNSIGNED NOT NULL DEFAULT 0,
  locked_until    DATETIME     DEFAULT NULL,
  last_login      DATETIME     DEFAULT NULL,
  created_at      DATETIME     NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_email (email),
  KEY idx_reset (reset_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- projects
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS projects (
  id            CHAR(20)     NOT NULL,
  user_id       CHAR(20)     NOT NULL,
  project_name  VARCHAR(255) NOT NULL,
  description   TEXT,
  status        VARCHAR(50)  NOT NULL DEFAULT 'Queued',
  progress      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at    DATETIME     NOT NULL,
  last_updated  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_user (user_id),
  CONSTRAINT fk_projects_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Replaces the addProjectMember callable function
CREATE TABLE IF NOT EXISTS project_members (
  project_id  CHAR(20)    NOT NULL,
  user_id     CHAR(20)    NOT NULL,
  role        VARCHAR(30) NOT NULL DEFAULT 'member',
  added_at    DATETIME    NOT NULL,
  PRIMARY KEY (project_id, user_id),
  KEY idx_pm_user (user_id),
  CONSTRAINT fk_pm_project FOREIGN KEY (project_id)
    REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_pm_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- events  (meetings / bookings)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS events (
  id          CHAR(20)     NOT NULL,
  user_id     CHAR(20)     NOT NULL,
  title       VARCHAR(255) NOT NULL,
  event_date  DATE         NOT NULL,
  event_time  VARCHAR(10)  NOT NULL DEFAULT '09:00',
  status      VARCHAR(30)  NOT NULL DEFAULT 'pending',
  notes       TEXT,
  created_at  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_ev_user (user_id),
  KEY idx_ev_date (event_date),
  CONSTRAINT fk_events_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- invoices  (line items kept as JSON - always read/written whole)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS invoices (
  id              CHAR(20)      NOT NULL,
  invoice_number  VARCHAR(50)   NOT NULL,
  user_id         CHAR(20)      NOT NULL,
  project_id      CHAR(20)      DEFAULT NULL,
  issue_date      DATE          NOT NULL,
  due_date        DATE          NOT NULL,
  payment_terms   VARCHAR(50)   NOT NULL DEFAULT 'Net 30',
  items           JSON          NOT NULL,
  notes           TEXT,
  total           DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  status          VARCHAR(20)   NOT NULL DEFAULT 'due',
  created_at      DATETIME      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_invoice_number (invoice_number),
  KEY idx_inv_user (user_id),
  CONSTRAINT fk_invoices_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_invoices_project FOREIGN KEY (project_id)
    REFERENCES projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- messages  (conversation header) + message_thread (the posts)
-- Firestore stored the thread as an array field; splitting it
-- means replying is one INSERT instead of rewriting the doc.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS messages (
  id            CHAR(20)     NOT NULL,
  client_id     CHAR(20)     NOT NULL,
  project_id    CHAR(20)     DEFAULT NULL,
  subject       VARCHAR(255) NOT NULL,
  last_message  TEXT,
  initiated_by  VARCHAR(20)  NOT NULL DEFAULT 'client',
  is_closed     TINYINT(1)   NOT NULL DEFAULT 0,
  client_last_read DATETIME  DEFAULT NULL,
  admin_last_read  DATETIME  DEFAULT NULL,
  created_at    DATETIME     NOT NULL,
  last_updated  DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_msg_client (client_id),
  KEY idx_msg_updated (last_updated),
  CONSTRAINT fk_messages_client FOREIGN KEY (client_id)
    REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_messages_project FOREIGN KEY (project_id)
    REFERENCES projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_thread (
  seq           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  id            CHAR(20)     NOT NULL,
  message_id    CHAR(20)     NOT NULL,
  sender_id     CHAR(20)     DEFAULT NULL,
  sender_name   VARCHAR(200) NOT NULL DEFAULT '',
  sender_role   VARCHAR(20)  NOT NULL DEFAULT 'client',
  body          TEXT         NOT NULL,
  created_at    DATETIME     NOT NULL,
  PRIMARY KEY (seq),
  UNIQUE KEY uniq_thread_id (id),
  KEY idx_thread_msg (message_id, seq),
  CONSTRAINT fk_thread_message FOREIGN KEY (message_id)
    REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- notifications
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notifications (
  id            CHAR(20)     NOT NULL,
  recipient_id  CHAR(20)     NOT NULL,
  sender_id     CHAR(20)     DEFAULT NULL,
  sender_name   VARCHAR(200) NOT NULL DEFAULT '',
  message       TEXT         NOT NULL,
  project_id    CHAR(20)     DEFAULT NULL,
  type          VARCHAR(30)  NOT NULL DEFAULT 'message',
  is_read       TINYINT(1)   NOT NULL DEFAULT 0,
  created_at    DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_notif_recipient (recipient_id, is_read),
  CONSTRAINT fk_notif_user FOREIGN KEY (recipient_id)
    REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- SEED: administrator account
--   Email: zoltan@zoltanstudios.au
--   Password: supplied separately - change it after first login
-- The hash below is bcrypt; the plaintext is not in this file.
-- ============================================================

INSERT INTO users
  (id, email, password_hash, first_name, last_name, company, phone, role, is_admin, is_active, created_at)
VALUES
  ('a09480ec354e5fcba4e3',
   'zoltan@zoltanstudios.au',
   '$2y$10$dC.j44VRS2x13X6/pbszZ.GzlPGQPshyEdWIKrvZlHqP2oOLYOVsi',
   'Ben', 'Zoltan', 'ZoltanStudios', '',
   'admin', 1, 1, UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE email = email;

-- ============================================================
-- Verification
--
-- Counts a row from every table. This deliberately avoids
-- information_schema, which cPanel blocks for the temporary
-- phpMyAdmin session user (cpses_*).
--
-- If any table were missing, this query would error instead of
-- returning results. Expect 9 rows, with admin_users = 1.
-- ============================================================
SELECT 'users'           AS table_name, COUNT(*) AS row_count FROM users
UNION ALL SELECT 'projects',        COUNT(*) FROM projects
UNION ALL SELECT 'project_members', COUNT(*) FROM project_members
UNION ALL SELECT 'events',          COUNT(*) FROM events
UNION ALL SELECT 'invoices',        COUNT(*) FROM invoices
UNION ALL SELECT 'messages',        COUNT(*) FROM messages
UNION ALL SELECT 'message_thread',  COUNT(*) FROM message_thread
UNION ALL SELECT 'notifications',   COUNT(*) FROM notifications
UNION ALL SELECT '--- admin_users', COUNT(*) FROM users WHERE is_admin = 1;
