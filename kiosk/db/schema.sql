-- MedScan kiosk database for XAMPP MariaDB / MySQL.
-- Run: C:\xampp\mysql\bin\mysql.exe -u root < kiosk\db\schema.sql

CREATE DATABASE IF NOT EXISTS medscan_kiosk
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE medscan_kiosk;

-- People who may log in to the kiosk.
CREATE TABLE IF NOT EXISTS members (
  username      VARCHAR(64)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role          ENUM('admin','user') NOT NULL DEFAULT 'user',
  created       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (username)
) ENGINE=InnoDB;

-- One row for each scanned prescription.
CREATE TABLE IF NOT EXISTS scans (
  id         VARCHAR(64)  NOT NULL,
  status     VARCHAR(32)  NOT NULL DEFAULT 'new',
  slot       TINYINT      NULL,
  drug       VARCHAR(128) NULL,
  dose       VARCHAR(32)  NULL,
  qty        SMALLINT     NOT NULL DEFAULT 1,
  frequency  VARCHAR(64)  NULL,
  prescriber VARCHAR(128) NULL,
  readable   TINYINT(1)   NOT NULL DEFAULT 0,
  raw_text   TEXT         NULL,
  items      LONGTEXT     NULL,
  image      VARCHAR(512) NULL,
  created    DATETIME     NULL,
  updated    DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_scans_status (status),
  KEY idx_scans_created (created)
) ENGINE=InnoDB;

-- One row for each dispense command sent to the Arduino.
CREATE TABLE IF NOT EXISTS commands (
  id           VARCHAR(64)  NOT NULL,
  scan_id      VARCHAR(64)  NOT NULL,
  drug         VARCHAR(128) NULL,
  slot         TINYINT      NULL,
  qty          SMALLINT     NOT NULL DEFAULT 1,
  status       VARCHAR(32)  NOT NULL DEFAULT 'pending',
  result       VARCHAR(64)  NULL,
  detail       VARCHAR(255) NULL,
  sensor_count SMALLINT     NULL,
  created      DATETIME     NULL,
  sent_at      DATETIME     NULL,
  updated      DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_commands_scan (scan_id),
  KEY idx_commands_status (status),
  KEY idx_commands_created (created)
) ENGINE=InnoDB;

-- Units left in each dispenser channel, for the admin dashboard.
CREATE TABLE IF NOT EXISTS stock (
  slot    TINYINT  NOT NULL,
  units   SMALLINT NOT NULL DEFAULT 0,
  updated DATETIME NULL,
  PRIMARY KEY (slot)
) ENGINE=InnoDB;

-- One row: when the Arduino bridge last asked for work.
CREATE TABLE IF NOT EXISTS machine (
  id        TINYINT     NOT NULL,
  last_poll DATETIME    NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB;

INSERT IGNORE INTO stock (slot, units) VALUES
  (1, 14), (2, 1), (3, 1), (4, 7), (5, 5);

INSERT IGNORE INTO machine (id, last_poll) VALUES (1, NULL);

-- Small settings, such as the AI key and model. Set from the dashboard.
CREATE TABLE IF NOT EXISTS settings (
  name    VARCHAR(64) NOT NULL,
  value   TEXT        NULL,
  updated DATETIME    NULL,
  PRIMARY KEY (name)
) ENGINE=InnoDB;

-- AI consults: what a member asked, and what the AI said.
CREATE TABLE IF NOT EXISTS consults (
  id       INT AUTO_INCREMENT PRIMARY KEY,
  ts       DATETIME    NOT NULL,
  member   VARCHAR(32) NOT NULL,
  symptoms TEXT        NOT NULL,
  urgent   TINYINT(1)  NOT NULL DEFAULT 0,
  medicine VARCHAR(64) NULL,
  advice   TEXT        NULL,
  note     VARCHAR(255) NULL,
  model    VARCHAR(64) NULL,
  INDEX (member),
  INDEX (ts)
) ENGINE=InnoDB;

-- One row for each payment made before a dispense.
CREATE TABLE IF NOT EXISTS payments (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  ts            DATETIME    NOT NULL,
  member        VARCHAR(64) NOT NULL,
  scan_id       VARCHAR(64) NULL,
  drug          VARCHAR(128) NULL,
  slot          TINYINT     NULL,
  qty           SMALLINT    NOT NULL DEFAULT 1,
  amount_pesos  DECIMAL(10,2) NOT NULL DEFAULT 0,
  method        VARCHAR(32) NOT NULL DEFAULT 'cash',
  status        VARCHAR(32) NOT NULL DEFAULT 'paid',
  reference     VARCHAR(128) NULL,
  INDEX (member),
  INDEX (scan_id),
  INDEX (ts)
) ENGINE=InnoDB;

-- Audit trail: who did what, and when.
CREATE TABLE IF NOT EXISTS audit (
  id      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ts      DATETIME     NOT NULL,
  event   VARCHAR(64)  NOT NULL,
  member  VARCHAR(64)  NULL,
  scan_id VARCHAR(64)  NULL,
  payload JSON         NULL,
  PRIMARY KEY (id),
  KEY idx_audit_ts (ts),
  KEY idx_audit_event (event)
) ENGINE=InnoDB;
