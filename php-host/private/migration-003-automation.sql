-- Additive only. Keep existing settings, Gmail connection and messages.
CREATE TABLE IF NOT EXISTS mail_workflow (
  message_id BIGINT UNSIGNED PRIMARY KEY,
  received_epoch BIGINT NOT NULL,
  category VARCHAR(24) NOT NULL DEFAULT 'enquiry',
  attachments_json TEXT NOT NULL,
  body_complete TINYINT NOT NULL DEFAULT 0,
  case_state VARCHAR(16) NOT NULL DEFAULT 'new',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS delivery_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id BIGINT UNSIGNED NOT NULL,
  mailbox VARCHAR(254) NOT NULL,
  gmail_id VARCHAR(64) NOT NULL,
  thread_id VARCHAR(64) NOT NULL,
  outcome VARCHAR(20) NOT NULL DEFAULT 'sending',
  automatic TINYINT NOT NULL DEFAULT 0,
  provider_id VARCHAR(128) DEFAULT NULL,
  answer_sha256 CHAR(64) NOT NULL,
  detail VARCHAR(500) NOT NULL DEFAULT '',
  created_epoch BIGINT NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY one_reply_per_message (mailbox,gmail_id),
  KEY thread_guard (mailbox,thread_id,created_epoch)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
