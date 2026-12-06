-- ============================================================
--  ZoltanStudios Portal - Migration 01
--  Adds read-tracking to conversations.
--
--  Firestore tracked "unread" with an isRead flag on every
--  message inside the thread array. Rewriting the whole thread
--  just to mark it read is wasteful in SQL, so instead we store
--  one "last read at" timestamp per side of the conversation.
--
--  A conversation is unread when last_updated is newer than
--  your own last_read value.
--
--  HOW TO RUN
--    phpMyAdmin > select zoltanst_portal > SQL tab > paste > Go
--
--  IF YOU SEE: "#1060 - Duplicate column name 'client_last_read'"
--  then this migration has already been applied. Nothing is
--  wrong and nothing was changed - carry on.
--
--  (No information_schema here on purpose: cPanel blocks it for
--  the temporary phpMyAdmin session user.)
-- ============================================================

ALTER TABLE messages
  ADD COLUMN client_last_read DATETIME DEFAULT NULL,
  ADD COLUMN admin_last_read  DATETIME DEFAULT NULL;

-- Verify: should list your conversations with the new columns
SELECT id, subject, last_updated, client_last_read, admin_last_read
FROM messages
LIMIT 5;
