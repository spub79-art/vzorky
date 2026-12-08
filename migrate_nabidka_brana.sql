-- Relační brány nabídek: číselník + vazba + log.
-- Spouštět jen na DEV (vzorky_dev). Ostrá až po souhlasu.
-- Dočasné gate_* sloupce zůstávají; backfill z nich.

CREATE TABLE IF NOT EXISTS nabidka_brana_def (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  kod VARCHAR(32) NOT NULL,
  nazev VARCHAR(128) NOT NULL,
  popis VARCHAR(255) NULL,
  rule_kod VARCHAR(64) NULL COMMENT 'Pojmenované pravidlo v PHP (např. cena_gt_0)',
  poradi SMALLINT NOT NULL DEFAULT 0,
  aktivni TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_nabidka_brana_def_kod (kod)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nabidka_brana (
  id_nabidka INT NOT NULL,
  id_brana INT UNSIGNED NOT NULL,
  nastaveno_at DATETIME NOT NULL,
  id_user INT NULL,
  duvod VARCHAR(255) NULL,
  snapshot TEXT NULL,
  PRIMARY KEY (id_nabidka, id_brana),
  KEY idx_nabidka_brana_brana (id_brana),
  CONSTRAINT fk_nabidka_brana_def
    FOREIGN KEY (id_brana) REFERENCES nabidka_brana_def(id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nabidka_brana_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  id_nabidka INT NOT NULL,
  id_brana INT UNSIGNED NOT NULL,
  akce ENUM('set','clear','reject') NOT NULL,
  created_at DATETIME NOT NULL,
  id_user INT NULL,
  duvod VARCHAR(255) NULL,
  snapshot TEXT NULL,
  PRIMARY KEY (id),
  KEY idx_nabidka_brana_log_nab (id_nabidka, created_at),
  KEY idx_nabidka_brana_log_brana (id_brana)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO nabidka_brana_def (kod, nazev, popis, rule_kod, poradi) VALUES
  ('cena_ok',   'Cena OK',        'Vývoj schválil cenu',              'cena_gt_0', 10),
  ('tds_ok',    'TDS OK',         'Kvalita schválila TDS',            NULL,        20),
  ('nutri_ok',  'Nutri / senzorika OK', 'Vývoj — nutri/senzorika',     NULL,        30),
  ('objednano', 'Objednáno',      'Nákup objednal vzorek',            NULL,        40),
  ('test1_ok',  'TEST 1 OK',      'Technologický test 1 OK',          NULL,        50)
ON DUPLICATE KEY UPDATE
  nazev = VALUES(nazev),
  popis = VALUES(popis),
  rule_kod = VALUES(rule_kod),
  poradi = VALUES(poradi),
  aktivni = 1;

-- Backfill vazeb z dočasných gate_* (pokud sloupce existují a jsou 1)
INSERT IGNORE INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
SELECT pn.id, d.id, NOW(), NULL, 'backfill gate_cena_ok', NULL
FROM pozadavky_nabidky pn
JOIN nabidka_brana_def d ON d.kod = 'cena_ok'
WHERE pn.gate_cena_ok = 1;

INSERT IGNORE INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
SELECT pn.id, d.id, NOW(), NULL, 'backfill gate_tds_ok', NULL
FROM pozadavky_nabidky pn
JOIN nabidka_brana_def d ON d.kod = 'tds_ok'
WHERE pn.gate_tds_ok = 1;

INSERT IGNORE INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
SELECT pn.id, d.id, NOW(), NULL, 'backfill gate_nutri_ok', NULL
FROM pozadavky_nabidky pn
JOIN nabidka_brana_def d ON d.kod = 'nutri_ok'
WHERE pn.gate_nutri_ok = 1;

INSERT IGNORE INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
SELECT pn.id, d.id, NOW(), NULL, 'backfill gate_objednano', NULL
FROM pozadavky_nabidky pn
JOIN nabidka_brana_def d ON d.kod = 'objednano'
WHERE pn.gate_objednano = 1;

INSERT IGNORE INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
SELECT pn.id, d.id, NOW(), NULL, 'backfill gate_test1_ok', NULL
FROM pozadavky_nabidky pn
JOIN nabidka_brana_def d ON d.kod = 'test1_ok'
WHERE pn.gate_test1_ok = 1;

INSERT INTO nabidka_brana_log (id_nabidka, id_brana, akce, created_at, id_user, duvod, snapshot)
SELECT b.id_nabidka, b.id_brana, 'set', b.nastaveno_at, NULL, CONCAT('backfill:', IFNULL(b.duvod, '')), NULL
FROM nabidka_brana b
WHERE NOT EXISTS (
  SELECT 1 FROM nabidka_brana_log l
  WHERE l.id_nabidka = b.id_nabidka AND l.id_brana = b.id_brana AND l.akce = 'set'
);
