-- WasteLedger PH - complete database export for XAMPP/MySQL/MariaDB.
-- Import this file only. It creates and selects wasteledger_demo automatically.
CREATE DATABASE IF NOT EXISTS `wasteledger_demo` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `wasteledger_demo`;

-- WasteLedger PH prototype schema. Re-running this wipes the demo data.
-- Prototype only: the team's ERD should supersede it.
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS audit_log, carbon_credit_events, carbon_credit_dropoffs, carbon_credits,
  manifests, calibration_logs, messages, payouts, corrections,
  ledger_entries, dropoffs, crate_events, crates, coop_members, suppliers, staff, stations, rates, settings;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE settings (
  k VARCHAR(40) PRIMARY KEY,
  v VARCHAR(100) NULL,
  note VARCHAR(160) NULL
);

-- FR28, FR41: rates are versioned; a drop-off uses the row in effect when it happened.
CREATE TABLE rates (
  id INT AUTO_INCREMENT PRIMARY KEY,
  effective_at DATETIME NOT NULL,
  clean DECIMAL(6,2) NOT NULL,
  minor DECIMAL(6,2) NULL COMMENT 'NULL = [TBD]',
  existing_bonus DECIMAL(6,2) NULL COMMENT 'NULL = [TBD]',
  changed_by VARCHAR(60) NOT NULL
);

CREATE TABLE stations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1
);

CREATE TABLE staff (
  id INT AUTO_INCREMENT PRIMARY KEY,
  station_id INT NOT NULL,
  name VARCHAR(80) NOT NULL,
  pin VARCHAR(10) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (station_id) REFERENCES stations(id)
);

-- FR2: there is deliberately no government ID column.
CREATE TABLE suppliers (
  id VARCHAR(10) PRIMARY KEY,
  type ENUM('vendor','coop','household') NOT NULL,
  name VARCHAR(100) NOT NULL,
  section VARCHAR(100) NOT NULL,
  mobile VARCHAR(11) NOT NULL UNIQUE,
  payout_channel ENUM('gcash','bank') NOT NULL DEFAULT 'gcash',
  payout_account VARCHAR(40) NOT NULL,
  status ENUM('pending','active','rejected','inactive') NOT NULL DEFAULT 'pending',
  tag ENUM('additional','existing') NULL,
  ubak TINYINT(1) NOT NULL DEFAULT 0,
  reject_reason VARCHAR(160) NULL,
  consent_at DATETIME NULL,
  consent_by INT NULL,
  lang ENUM('fil','ilo','en') NOT NULL DEFAULT 'fil',
  created_at DATETIME NOT NULL
);

CREATE TABLE coop_members (
  id INT AUTO_INCREMENT PRIMARY KEY,
  supplier_id VARCHAR(10) NOT NULL,
  name VARCHAR(100) NOT NULL,
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
);

CREATE TABLE crates (
  code VARCHAR(12) PRIMARY KEY,
  supplier_id VARCHAR(10) NULL,
  tare_kg DECIMAL(5,1) NOT NULL,
  capacity_kg DECIMAL(5,1) NOT NULL,
  status ENUM('active','retired','lost') NOT NULL DEFAULT 'active',
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
);

CREATE TABLE crate_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  crate_code VARCHAR(12) NOT NULL,
  action VARCHAR(20) NOT NULL,
  detail VARCHAR(160) NULL,
  staff_id INT NULL,
  created_at DATETIME NOT NULL
);

CREATE TABLE manifests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  station_id INT NOT NULL,
  total_kg DECIMAL(9,1) NOT NULL,
  crate_count INT NOT NULL,
  time_out DATETIME NOT NULL,
  status ENUM('waiting','confirmed') NOT NULL DEFAULT 'waiting',
  staff_id INT NOT NULL
);

-- FR25: client_uuid is generated on the phone, so a record uploaded twice counts once.
CREATE TABLE dropoffs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  client_uuid VARCHAR(40) NOT NULL UNIQUE,
  record_no VARCHAR(20) NULL,
  supplier_id VARCHAR(10) NOT NULL,
  crate_code VARCHAR(12) NOT NULL,
  member_id INT NULL,
  station_id INT NOT NULL,
  staff_id INT NOT NULL,
  device VARCHAR(60) NULL,
  gross_kg DECIMAL(6,1) NOT NULL,
  tare_kg DECIMAL(5,1) NOT NULL,
  net_kg DECIMAL(6,1) NOT NULL,
  grade ENUM('clean','minor','rejected') NOT NULL,
  reason VARCHAR(20) NULL,
  rate_applied DECIMAL(6,2) NULL,
  amount DECIMAL(10,2) NOT NULL DEFAULT 0,
  pay_note ENUM('paid','tbd','baseline','rejected') NOT NULL,
  flags VARCHAR(60) NULL,
  photo_name VARCHAR(80) NOT NULL,
  lat DECIMAL(9,6) NULL,
  lng DECIMAL(9,6) NULL,
  occurred_at DATETIME NOT NULL,
  synced_at DATETIME NOT NULL,
  manifest_id INT NULL,
  composted TINYINT(1) NOT NULL DEFAULT 0,
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id),
  FOREIGN KEY (manifest_id) REFERENCES manifests(id)
);

-- Append-only. A balance is always SUM(amount), never a stored number.
CREATE TABLE ledger_entries (
  id INT AUTO_INCREMENT PRIMARY KEY,
  supplier_id VARCHAR(10) NOT NULL,
  type ENUM('credit','debit','adjustment') NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  dropoff_id INT NULL,
  payout_id INT NULL,
  note VARCHAR(160) NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
);

-- FR31: the drop-off row keeps its original values; each correction is a new linked row.
CREATE TABLE corrections (
  id INT AUTO_INCREMENT PRIMARY KEY,
  dropoff_id INT NOT NULL,
  old_net_kg DECIMAL(6,1) NOT NULL,
  new_net_kg DECIMAL(6,1) NOT NULL,
  amount_change DECIMAL(10,2) NOT NULL,
  reason VARCHAR(200) NOT NULL,
  staff_id INT NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (dropoff_id) REFERENCES dropoffs(id)
);

CREATE TABLE payouts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ref VARCHAR(24) NULL,
  supplier_id VARCHAR(10) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  status ENUM('pending','sent','failed','returned') NOT NULL DEFAULT 'pending',
  approved_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
);

CREATE TABLE messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  supplier_id VARCHAR(10) NOT NULL,
  direction ENUM('in','out') NOT NULL,
  body VARCHAR(400) NOT NULL,
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
);

CREATE TABLE calibration_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  station_id INT NOT NULL,
  staff_id INT NOT NULL,
  reference_kg DECIMAL(6,1) NOT NULL,
  reading_kg DECIMAL(6,1) NOT NULL,
  result ENUM('pass','fail') NOT NULL,
  created_at DATETIME NOT NULL
);

-- FR79: append-only system log. Before/after snapshots make corrections traceable.
CREATE TABLE audit_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  actor VARCHAR(80) NOT NULL,
  action VARCHAR(40) NOT NULL,
  entity_type VARCHAR(40) NULL,
  entity_id VARCHAR(40) NULL,
  detail VARCHAR(240) NULL,
  before_data TEXT NULL,
  after_data TEXT NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL
);

-- The log can be added to but never changed or deleted.
CREATE TRIGGER audit_log_no_update BEFORE UPDATE ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is append-only';
CREATE TRIGGER audit_log_no_delete BEFORE DELETE ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is append-only';

-- FR83: carbon credits are built only from verified diversion records.
-- Each drop-off may be counted once across all credit batches (UNIQUE dropoff_id).
CREATE TABLE carbon_credits (
  id INT AUTO_INCREMENT PRIMARY KEY,
  credit_no VARCHAR(24) NOT NULL UNIQUE,
  period_start DATE NOT NULL,
  period_end DATE NOT NULL,
  basis_kg DECIMAL(12,1) NOT NULL,
  factor_kg_co2e_per_kg DECIMAL(10,4) NOT NULL,
  tonnes_co2e DECIMAL(12,4) NOT NULL,
  status ENUM('draft','verified','issued','retired','void') NOT NULL DEFAULT 'draft',
  registry_ref VARCHAR(60) NULL,
  notes VARCHAR(240) NULL,
  created_by VARCHAR(80) NOT NULL,
  created_at DATETIME NOT NULL,
  verified_by VARCHAR(80) NULL,
  verified_at DATETIME NULL,
  issued_by VARCHAR(80) NULL,
  issued_at DATETIME NULL,
  retired_by VARCHAR(80) NULL,
  retired_at DATETIME NULL
);

CREATE TABLE carbon_credit_dropoffs (
  credit_id INT NOT NULL,
  dropoff_id INT NOT NULL,
  PRIMARY KEY (credit_id, dropoff_id),
  UNIQUE (dropoff_id),
  FOREIGN KEY (credit_id) REFERENCES carbon_credits(id),
  FOREIGN KEY (dropoff_id) REFERENCES dropoffs(id)
);

CREATE TABLE carbon_credit_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  credit_id INT NOT NULL,
  action VARCHAR(20) NOT NULL,
  detail VARCHAR(240) NULL,
  actor VARCHAR(80) NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (credit_id) REFERENCES carbon_credits(id)
);


-- DEMO DATA

-- Illustrative demo data. Names, numbers, crate weights and capacities are samples, not real records.
INSERT INTO settings (k, v, note) VALUES
 ('payout_threshold', '200', 'Concept note default'),
 ('baseline_mode', '0', 'FR23: 1 = weigh and record without pay'),
 ('funding_active', '1', 'FR50: 0 = payouts blocked'),
 ('flag_jump_multiple', '3', 'Sample value: flag a load this many times above the supplier average'),
 ('demo_otp', '482619', 'Demo only; no SMS is really sent'),
 ('station_hotline', '[STATION HOTLINE]', 'Placeholder'),
 ('admin_pin', '9999', 'Demo only: City Admin PIN. Change before any real use.'),
 ('admin_name', 'City Admin', 'Name shown in the admin app and system log'),
 ('carbon_factor_kg_co2e_per_kg', '0.5800', 'Sample factor; replace with a verified local emission factor'),
 ('carbon_registry', 'Demo Carbon Registry', 'Sample registry name for issued credits');

INSERT INTO rates (effective_at, clean, minor, existing_bonus, changed_by) VALUES
 ('2026-01-01 00:00:00', 0.60, NULL, NULL, 'Seed data');

INSERT INTO stations (id, name) VALUES (1, 'Baguio Public Market');
INSERT INTO staff (id, station_id, name, pin) VALUES (1, 1, 'Kuya Jun', '1234');

INSERT INTO suppliers (id, type, name, section, mobile, payout_channel, payout_account, status, tag, ubak, consent_at, consent_by, lang, created_at) VALUES
 ('S-0207','coop','Ben Dulnuan Â· Atok Farmers Co-op','Atok, Benguet','09170000207','gcash','09170000207','active','additional',0,NOW() - INTERVAL 40 DAY,1,'fil',NOW() - INTERVAL 40 DAY),
 ('S-0112','vendor','Nena Bautista','Vegetable Section, Stall 12','09170000112','gcash','09170000112','active','additional',1,NOW() - INTERVAL 30 DAY,1,'fil',NOW() - INTERVAL 30 DAY),
 ('S-0145','vendor','Luz Pacio','Dry Goods Row, Stall 45','09170000145','gcash','09170000145','active','additional',0,NOW() - INTERVAL 20 DAY,1,'ilo',NOW() - INTERVAL 20 DAY),
 ('S-0188','vendor','Jenny Ramos','Fruit Section, Stall 8','09170000188','gcash','09170000188','active','existing',0,NOW() - INTERVAL 20 DAY,1,'en',NOW() - INTERVAL 20 DAY);
INSERT INTO suppliers (id, type, name, section, mobile, payout_channel, payout_account, status, lang, created_at) VALUES
 ('S-0301','vendor','Rosa Kimmay','Vegetable Section, Stall 31','09170000301','gcash','09170000301','pending','ilo',NOW() - INTERVAL 1 DAY);

INSERT INTO coop_members (id, supplier_id, name) VALUES (1,'S-0207','Ben Dulnuan'), (2,'S-0207','Maria Awingan'), (3,'S-0207','Pedro Tayaban');

INSERT INTO crates (code, supplier_id, tare_kg, capacity_kg) VALUES
 ('CR-0207A','S-0207',2.0,100.0), ('CR-0207B','S-0207',2.0,100.0),
 ('CR-0112A','S-0112',1.5,30.0), ('CR-0145A','S-0145',1.5,15.0), ('CR-0188A','S-0188',1.5,30.0),
 ('CR-SPARE1',NULL,1.5,30.0);

INSERT INTO manifests (id, station_id, total_kg, crate_count, time_out, status, staff_id) VALUES
 (1,1,116.0,2,NOW() - INTERVAL 2 DAY,'confirmed',1);

INSERT INTO dropoffs (client_uuid, record_no, supplier_id, crate_code, member_id, station_id, staff_id, device, gross_kg, tare_kg, net_kg, grade, reason, rate_applied, amount, pay_note, photo_name, occurred_at, synced_at, manifest_id, composted) VALUES
 ('seed-1','WL-SEED-0001','S-0207','CR-0207A',1,1,1,'Station phone 1',14.0,2.0,12.0,'rejected','plastic',NULL,0,'rejected','placeholder-photo.svg',NOW() - INTERVAL 6 DAY,NOW() - INTERVAL 6 DAY,NULL,0),
 ('seed-2','WL-SEED-0002','S-0207','CR-0207A',2,1,1,'Station phone 1',38.0,2.0,36.0,'minor','plastic',NULL,0,'tbd','placeholder-photo.svg',NOW() - INTERVAL 4 DAY,NOW() - INTERVAL 4 DAY,1,1),
 ('seed-3','WL-SEED-0003','S-0207','CR-0207B',1,1,1,'Station phone 1',82.0,2.0,80.0,'clean',NULL,0.60,48.00,'paid','placeholder-photo.svg',NOW() - INTERVAL 2 DAY,NOW() - INTERVAL 2 DAY,1,1),
 ('seed-4','WL-SEED-0004','S-0207','CR-0207A',3,1,1,'Station phone 1',56.0,2.0,54.0,'clean',NULL,0.60,32.40,'paid','placeholder-photo.svg',NOW() - INTERVAL 1 HOUR,NOW() - INTERVAL 1 HOUR,NULL,0),
 ('seed-5','WL-SEED-0005','S-0145','CR-0145A',NULL,1,1,'Station phone 1',5.7,1.5,4.2,'clean',NULL,0.60,2.52,'paid','placeholder-photo.svg',NOW() - INTERVAL 40 MINUTE,NOW() - INTERVAL 40 MINUTE,NULL,0);

INSERT INTO ledger_entries (supplier_id, type, amount, dropoff_id, note, created_at) VALUES
 ('S-0207','adjustment',77.40,NULL,'Carried over from last month',NOW() - INTERVAL 7 DAY),
 ('S-0207','credit',48.00,3,'Drop-off WL-SEED-0003',NOW() - INTERVAL 2 DAY),
 ('S-0207','credit',32.40,4,'Drop-off WL-SEED-0004',NOW() - INTERVAL 1 HOUR),
 ('S-0112','adjustment',212.40,NULL,'Carried over from last month',NOW() - INTERVAL 7 DAY),
 ('S-0145','credit',2.52,5,'Drop-off WL-SEED-0005',NOW() - INTERVAL 40 MINUTE);

INSERT INTO messages (supplier_id, direction, body, created_at) VALUES
 ('S-0207','out','WasteLedger: 54.0 kg Malinis. +P32.40. Balanse: P157.80.',NOW() - INTERVAL 1 HOUR),
 ('S-0112','out','WasteLedger: Umabot na sa P200 ang balanse mo. Isasama ito ng lungsod sa susunod na listahan ng bayad.',NOW() - INTERVAL 1 DAY);

-- More sample accounts, so every login case can be tried. Names and numbers are illustrative.
-- Staff: one PIN each. Everyone works at the one station the documents name.
INSERT INTO staff (id, station_id, name, pin) VALUES (2, 1, 'Ate Carmen', '5678'), (3, 1, 'Kuya Dante', '2468');

-- S-0215: co-op paid by bank, with a payout that was already sent.
-- S-0120: vendor whose last payout failed and went back to the balance.
-- S-0302: rejected applicant. S-0303: co-op still waiting for staff.
INSERT INTO suppliers (id, type, name, section, mobile, payout_channel, payout_account, status, tag, ubak, consent_at, consent_by, lang, created_at) VALUES
 ('S-0215','coop','Elena Bayang Â· La Trinidad Growers Co-op','La Trinidad, Benguet','09170000215','bank','Landbank 0000-0215-00','active','additional',0,NOW() - INTERVAL 50 DAY,2,'en',NOW() - INTERVAL 50 DAY),
 ('S-0120','vendor','Carlo Dumalo','Vegetable Section, Stall 20','09170000120','gcash','09170000120','active','additional',0,NOW() - INTERVAL 35 DAY,3,'ilo',NOW() - INTERVAL 35 DAY);
INSERT INTO suppliers (id, type, name, section, mobile, payout_channel, payout_account, status, reject_reason, lang, created_at) VALUES
 ('S-0302','vendor','Mario Calpito','Meat Section, Stall 2','09170000302','gcash','09170000302','rejected','Sample reason: could not be confirmed in person','fil',NOW() - INTERVAL 5 DAY);
INSERT INTO suppliers (id, type, name, section, mobile, payout_channel, payout_account, status, lang, created_at) VALUES
 ('S-0303','coop','Joel Bantog Â· Kapangan Farmers Association','Kapangan, Benguet','09170000303','gcash','09170000303','pending','fil',NOW() - INTERVAL 2 DAY);

INSERT INTO coop_members (id, supplier_id, name) VALUES (4,'S-0215','Elena Bayang'), (5,'S-0215','Rudy Pacyaya'), (6,'S-0215','Grace Ognayon');

INSERT INTO crates (code, supplier_id, tare_kg, capacity_kg) VALUES
 ('CR-0215A','S-0215',2.0,100.0), ('CR-0215B','S-0215',2.0,100.0), ('CR-0120A','S-0120',1.5,30.0);

INSERT INTO dropoffs (id, client_uuid, record_no, supplier_id, crate_code, member_id, station_id, staff_id, device, gross_kg, tare_kg, net_kg, grade, reason, rate_applied, amount, pay_note, photo_name, occurred_at, synced_at, manifest_id, composted) VALUES
 (6,'seed-6','WL-SEED-0006','S-0215','CR-0215A',5,1,2,'Station phone 1',64.0,2.0,62.0,'clean',NULL,0.60,37.20,'paid','placeholder-photo.svg',NOW() - INTERVAL 3 HOUR,NOW() - INTERVAL 3 HOUR,NULL,1),
 (7,'seed-7','WL-SEED-0007','S-0120','CR-0120A',NULL,1,3,'Station phone 1',11.5,1.5,10.0,'minor','mixed',NULL,0,'tbd','placeholder-photo.svg',NOW() - INTERVAL 2 HOUR,NOW() - INTERVAL 2 HOUR,NULL,0);

INSERT INTO payouts (id, ref, supplier_id, amount, status, approved_at, created_at, updated_at) VALUES
 (1,'PO-SEED-0001','S-0215',214.80,'sent',NOW() - INTERVAL 10 DAY,NOW() - INTERVAL 11 DAY,NOW() - INTERVAL 10 DAY),
 (2,'PO-SEED-0002','S-0120',205.00,'failed',NOW() - INTERVAL 3 DAY,NOW() - INTERVAL 4 DAY,NOW() - INTERVAL 2 DAY);

-- Balances are always the sum of these rows: S-0215 ends at 37.20, S-0120 at 205.00.
INSERT INTO ledger_entries (supplier_id, type, amount, dropoff_id, payout_id, note, created_at) VALUES
 ('S-0215','adjustment',214.80,NULL,NULL,'Carried over from last month',NOW() - INTERVAL 15 DAY),
 ('S-0215','debit',-214.80,NULL,1,'Payout PO-SEED-0001',NOW() - INTERVAL 10 DAY),
 ('S-0215','credit',37.20,6,NULL,'Drop-off WL-SEED-0006',NOW() - INTERVAL 3 HOUR),
 ('S-0120','adjustment',205.00,NULL,NULL,'Carried over from last month',NOW() - INTERVAL 6 DAY),
 ('S-0120','debit',-205.00,NULL,2,'Payout PO-SEED-0002',NOW() - INTERVAL 3 DAY),
 ('S-0120','adjustment',205.00,NULL,2,'Payout PO-SEED-0002 failed; back to balance',NOW() - INTERVAL 2 DAY);

INSERT INTO messages (supplier_id, direction, body, created_at) VALUES
 ('S-0215','out','WasteLedger: The city sent P214.80 to your bank. Ref: PO-SEED-0001.',NOW() - INTERVAL 10 DAY),
 ('S-0215','out','WasteLedger: 62.0 kg Clean. +P37.20. Balance: P37.20.',NOW() - INTERVAL 3 HOUR),
 ('S-0120','out','WasteLedger: Saan a naipatulod ti P205.00. Naisubli daytoy iti balansem. Mapan iti timbangan tapno makita ti accountmo.',NOW() - INTERVAL 2 DAY),
 ('S-0120','out','WasteLedger: 10.0 kg Bassit a nalaokan. Bayad: [TBD]. Balanse: P205.00.',NOW() - INTERVAL 2 HOUR),
 ('S-0302','out','WasteLedger: Hindi naaprubahan ang aplikasyon mo. Dahilan: Sample reason: could not be confirmed in person.',NOW() - INTERVAL 4 DAY);

-- FR83: one sample carbon credit batch from facility-confirmed, accepted loads (drop-offs 3 and 6 = 142.0 kg).
INSERT INTO carbon_credits (id, credit_no, period_start, period_end, basis_kg, factor_kg_co2e_per_kg, tonnes_co2e, status, registry_ref, notes, created_by, created_at, verified_by, verified_at, issued_by, issued_at)
VALUES (1, 'CC-DEMO-0001', DATE_SUB(CURDATE(), INTERVAL 30 DAY), CURDATE(), 142.0, 0.5800, 0.0824, 'issued', 'DEMO-CC-0001', 'Sample batch from verified, composted loads.', 'Seed data', NOW() - INTERVAL 1 DAY, 'Seed data', NOW() - INTERVAL 1 DAY, 'Seed data', NOW() - INTERVAL 1 DAY);
INSERT INTO carbon_credit_dropoffs (credit_id, dropoff_id) VALUES (1, 3), (1, 6);
INSERT INTO carbon_credit_events (credit_id, action, detail, actor, created_at) VALUES
 (1, 'generated', '142.0 kg basis from 2 verified drop-offs', 'Seed data', NOW() - INTERVAL 1 DAY),
 (1, 'verified', 'Diversion records checked', 'Seed data', NOW() - INTERVAL 1 DAY),
 (1, 'issued', 'Registry ref DEMO-CC-0001', 'Seed data', NOW() - INTERVAL 1 DAY);

-- FR79: sample rows so the System Log is not empty on first run.
INSERT INTO audit_log (actor, action, entity_type, entity_id, detail, ip, created_at) VALUES
 ('Seed data', 'install', 'database', NULL, 'Demo database created', NULL, NOW() - INTERVAL 2 DAY),
 ('staff 1', 'sign_in', 'staff', '1', 'Kuya Jun signed in', NULL, NOW() - INTERVAL 1 DAY),
 ('Seed data', 'carbon_credit', 'carbon_credit', 'CC-DEMO-0001', 'Sample carbon credit issued', NULL, NOW() - INTERVAL 1 DAY);

