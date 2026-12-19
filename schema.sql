-- Tabellerne skal oprettes manuelt – siden opretter dem aldrig selv.
-- Databasebrugeren skal kun have SELECT, INSERT, UPDATE og DELETE.
-- Navnene skal matche 'tables' i config.php (standardnavne bruges her).
--
-- Alle tabeller har kolonnen `nummer` (husstand/varmepumpe fra adgangssystemet).
-- Alle data læses og skrives kun for brugerens eget nummer. Nummer 0 = fælles cache (tariffer).
--
-- Har du tabellerne fra før brugerstyring? Så brug i stedet OPDATERING nederst.

CREATE TABLE IF NOT EXISTS vp_meta (
  nummer INT NOT NULL,
  k VARCHAR(64) NOT NULL,
  v TEXT NOT NULL,
  PRIMARY KEY (nummer, k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS vp_points (
  nummer INT NOT NULL,
  parameter_id INT NOT NULL,
  name VARCHAR(255) NOT NULL,
  category VARCHAR(255) NOT NULL DEFAULT '',
  unit VARCHAR(32) NOT NULL DEFAULT '',
  writable TINYINT(1) NOT NULL DEFAULT 0,
  value DOUBLE NULL,
  str_val VARCHAR(255) NULL,
  enum_values TEXT NULL,
  ts INT UNSIGNED NOT NULL,
  updated INT UNSIGNED NOT NULL,
  PRIMARY KEY (nummer, parameter_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS vp_readings (
  nummer INT NOT NULL,
  parameter_id INT NOT NULL,
  ts INT UNSIGNED NOT NULL,
  value DOUBLE NOT NULL,
  PRIMARY KEY (nummer, parameter_id, ts),
  KEY ix_ts (ts)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vp_hourly (
  nummer INT NOT NULL,
  parameter_id INT NOT NULL,
  hour_ts INT UNSIGNED NOT NULL,
  avg_value DOUBLE NOT NULL,
  min_value DOUBLE NOT NULL,
  max_value DOUBLE NOT NULL,
  n INT NOT NULL,
  PRIMARY KEY (nummer, parameter_id, hour_ts)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vp_alarms (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nummer INT NOT NULL,
  alarm_key VARCHAR(191) NOT NULL,
  alarm_number INT NULL,
  severity INT NULL,
  header VARCHAR(255) NOT NULL DEFAULT '',
  description TEXT NULL,
  created INT UNSIGNED NOT NULL,
  last_seen INT UNSIGNED NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  mailed TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uk_nummer_alarm (nummer, alarm_key),
  KEY ix_nummer_active (nummer, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Elpriser pr. time (kr/kWh). Komponenter ekskl. moms, total inkl. moms.
CREATE TABLE IF NOT EXISTS vp_prices (
  nummer INT NOT NULL,
  hour_ts INT UNSIGNED NOT NULL,
  spot DOUBLE NULL,
  nettarif DOUBLE NULL,
  systemtarif DOUBLE NULL,
  transmission DOUBLE NULL,
  elafgift DOUBLE NULL,
  tillaeg DOUBLE NULL,
  total DOUBLE NULL,
  updated INT UNSIGNED NOT NULL,
  PRIMARY KEY (nummer, hour_ts)
) ENGINE=InnoDB;

-- Gulvvarme (Uponor Smatrix Pulse) – målinger sendt fra Raspberry Pi til gulvvarme_ind.php
CREATE TABLE IF NOT EXISTS vp_gulvvarme (
  nummer    INT NOT NULL,
  termostat VARCHAR(8) NOT NULL,
  ts        INT UNSIGNED NOT NULL,
  navn      VARCHAR(64) NOT NULL,
  rum       DECIMAL(5,2) NULL,
  setpunkt  DECIMAL(4,1) NULL,
  gulv      DECIMAL(5,2) NULL,
  fugt      DECIMAL(4,1) NULL,
  varme     TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (nummer, termostat, ts),
  KEY nummer_ts (nummer, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- =====================================================================
-- OPDATERING af eksisterende tabeller (fra før brugerstyring).
-- Tag en backup først. Eksisterende data får nummer 1 (ret 1 til dit nummer).
-- Ret tabelnavnene, hvis dine hedder noget andet (se 'tables' i config.php).
-- =====================================================================
-- ALTER TABLE vp_points   ADD COLUMN nummer INT NOT NULL DEFAULT 1 FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (nummer, parameter_id);
-- ALTER TABLE vp_readings ADD COLUMN nummer INT NOT NULL DEFAULT 1 FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (nummer, parameter_id, ts);
-- ALTER TABLE vp_hourly   ADD COLUMN nummer INT NOT NULL DEFAULT 1 FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (nummer, parameter_id, hour_ts);
-- ALTER TABLE vp_alarms   ADD COLUMN nummer INT NOT NULL DEFAULT 1 AFTER id, DROP INDEX alarm_key, ADD UNIQUE KEY uk_nummer_alarm (nummer, alarm_key), ADD KEY ix_nummer_active (nummer, active);
-- ALTER TABLE vp_meta     ADD COLUMN nummer INT NOT NULL DEFAULT 1 FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (nummer, k);
-- ALTER TABLE vp_prices   ADD COLUMN nummer INT NOT NULL DEFAULT 1 FIRST, DROP PRIMARY KEY, ADD PRIMARY KEY (nummer, hour_ts);
--
-- ALTER TABLE vp_points   ALTER COLUMN nummer DROP DEFAULT;
-- ALTER TABLE vp_readings ALTER COLUMN nummer DROP DEFAULT;
-- ALTER TABLE vp_hourly   ALTER COLUMN nummer DROP DEFAULT;
-- ALTER TABLE vp_alarms   ALTER COLUMN nummer DROP DEFAULT;
-- ALTER TABLE vp_meta     ALTER COLUMN nummer DROP DEFAULT;
-- ALTER TABLE vp_prices   ALTER COLUMN nummer DROP DEFAULT;
