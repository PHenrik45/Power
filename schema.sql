-- Kun nødvendig hvis databasebrugeren IKKE må oprette tabeller (CREATE).
-- Ellers opretter siden selv tabellerne første gang den åbnes / collect.php kører.
-- Navnene skal matche 'tables' i config.php (standardnavne bruges her).

CREATE TABLE IF NOT EXISTS vp_meta (
  k VARCHAR(64) NOT NULL PRIMARY KEY,
  v TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS vp_points (
  parameter_id INT NOT NULL PRIMARY KEY,
  name VARCHAR(255) NOT NULL,
  category VARCHAR(255) NOT NULL DEFAULT '',
  unit VARCHAR(32) NOT NULL DEFAULT '',
  writable TINYINT(1) NOT NULL DEFAULT 0,
  value DOUBLE NULL,
  str_val VARCHAR(255) NULL,
  enum_values TEXT NULL,
  ts INT UNSIGNED NOT NULL,
  updated INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS vp_readings (
  parameter_id INT NOT NULL,
  ts INT UNSIGNED NOT NULL,
  value DOUBLE NOT NULL,
  PRIMARY KEY (parameter_id, ts),
  KEY ix_ts (ts)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vp_hourly (
  parameter_id INT NOT NULL,
  hour_ts INT UNSIGNED NOT NULL,
  avg_value DOUBLE NOT NULL,
  min_value DOUBLE NOT NULL,
  max_value DOUBLE NOT NULL,
  n INT NOT NULL,
  PRIMARY KEY (parameter_id, hour_ts)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vp_alarms (
  id INT AUTO_INCREMENT PRIMARY KEY,
  alarm_key VARCHAR(191) NOT NULL UNIQUE,
  alarm_number INT NULL,
  severity INT NULL,
  header VARCHAR(255) NOT NULL DEFAULT '',
  description TEXT NULL,
  created INT UNSIGNED NOT NULL,
  last_seen INT UNSIGNED NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  mailed TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Elpriser pr. time (kr/kWh). Komponenter ekskl. moms, total inkl. moms.
CREATE TABLE IF NOT EXISTS vp_prices (
  hour_ts INT UNSIGNED NOT NULL PRIMARY KEY,
  spot DOUBLE NULL,
  nettarif DOUBLE NULL,
  systemtarif DOUBLE NULL,
  transmission DOUBLE NULL,
  elafgift DOUBLE NULL,
  tillaeg DOUBLE NULL,
  total DOUBLE NULL,
  updated INT UNSIGNED NOT NULL
) ENGINE=InnoDB;
