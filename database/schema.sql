-- Fleffy (Eksperimen A: PRD Only) — skema database MySQL 8
-- Impor: mysql -u root < database/schema.sql
-- Semua waktu disimpan dalam UTC. Tidak ada data pelanggan asli di berkas ini.

CREATE DATABASE IF NOT EXISTS fleffy_prd_only CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE fleffy_prd_only;

-- Satu baris: penghitung kode pesanan, nama petugas, dan prosedur usaha.
CREATE TABLE IF NOT EXISTS app_settings (
  id              TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  revision        INT UNSIGNED NOT NULL DEFAULT 0, -- naik setiap penyimpanan, mencegah data saling menimpa
  order_counter   INT UNSIGNED NOT NULL DEFAULT 0,
  staff_names     JSON NOT NULL,
  procedure_steps JSON NOT NULL,
  CONSTRAINT chk_settings_single CHECK (id = 1)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS verifier_contacts (
  verifier ENUM('owner','finance') NOT NULL PRIMARY KEY,
  name     VARCHAR(100) NOT NULL,
  phone    VARCHAR(30)  NOT NULL,
  note     VARCHAR(500) NOT NULL DEFAULT ''
) ENGINE=InnoDB;

-- payment_recorded_at = catatan kasir, BUKAN bukti dana diterima (FR-01).
CREATE TABLE IF NOT EXISTS orders (
  id                  VARCHAR(40)  NOT NULL PRIMARY KEY,
  position            INT UNSIGNED NOT NULL,
  code                VARCHAR(30)  NOT NULL UNIQUE,
  customer_name       VARCHAR(100) NOT NULL,
  whatsapp            VARCHAR(20)  NOT NULL DEFAULT '',
  service             VARCHAR(100) NOT NULL,
  pairs               INT UNSIGNED NOT NULL,
  amount              DECIMAL(12,2) NOT NULL,
  method              ENUM('tunai','transfer') NOT NULL,
  note                VARCHAR(500) NOT NULL DEFAULT '',
  payment_recorded_at DATETIME(3) NULL,
  is_sample           BOOLEAN NOT NULL DEFAULT FALSE,
  created_at          DATETIME(3) NOT NULL,
  updated_at          DATETIME(3) NOT NULL,
  CONSTRAINT chk_order_amount CHECK (amount > 0),
  CONSTRAINT chk_order_pairs CHECK (pairs >= 1)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS payment_proofs (
  order_id    VARCHAR(40)   NOT NULL PRIMARY KEY,
  amount      DECIMAL(12,2) NOT NULL,
  transfer_at DATETIME(3)   NOT NULL,
  sender      VARCHAR(100)  NOT NULL,
  note        VARCHAR(500)  NOT NULL DEFAULT '',
  CONSTRAINT fk_proof_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS verification_requests (
  id                     VARCHAR(40)   NOT NULL PRIMARY KEY,
  order_id               VARCHAR(40)   NOT NULL,
  position               INT UNSIGNED  NOT NULL,
  verifier               ENUM('owner','finance') NOT NULL,
  requested_at           DATETIME(3)   NOT NULL,
  requested_by           VARCHAR(100)  NOT NULL,
  superseded             BOOLEAN       NOT NULL DEFAULT FALSE,
  snapshot_code          VARCHAR(30)   NOT NULL,
  snapshot_customer_name VARCHAR(100)  NOT NULL,
  snapshot_amount        DECIMAL(12,2) NOT NULL,
  UNIQUE KEY uq_request_position (order_id, position),
  CONSTRAINT fk_request_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Satu hasil per permintaan. Hanya Owner atau Finance (aturan bisnis 6).
CREATE TABLE IF NOT EXISTS verification_results (
  request_id   VARCHAR(40)  NOT NULL PRIMARY KEY,
  outcome      ENUM('sesuai','tidak_sesuai','perlu_klarifikasi') NOT NULL,
  by_role      ENUM('owner','finance') NOT NULL,
  by_name      VARCHAR(100) NOT NULL,
  submitted_at DATETIME(3)  NOT NULL,
  note         TEXT         NOT NULL,
  CONSTRAINT fk_result_request FOREIGN KEY (request_id) REFERENCES verification_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS decisions (
  id         VARCHAR(40)  NOT NULL PRIMARY KEY,
  order_id   VARCHAR(40)  NOT NULL,
  position   INT UNSIGNED NOT NULL,
  type       ENUM('teruskan','tahan') NOT NULL,
  reason     TEXT         NOT NULL,
  decided_by VARCHAR(100) NOT NULL,
  decided_at DATETIME(3)  NOT NULL,
  request_id VARCHAR(40)  NULL,
  UNIQUE KEY uq_decision_position (order_id, position),
  CONSTRAINT fk_decision_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_decision_request FOREIGN KEY (request_id) REFERENCES verification_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS order_history (
  order_id    VARCHAR(40)  NOT NULL,
  position    INT UNSIGNED NOT NULL,
  happened_at DATETIME(3)  NOT NULL,
  actor       VARCHAR(150) NOT NULL,
  description TEXT         NOT NULL,
  PRIMARY KEY (order_id, position),
  CONSTRAINT fk_history_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE
) ENGINE=InnoDB;
