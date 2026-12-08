-- Binární brány nabídky (vrstva B) — dual-write vedle id_status.
-- Spouštět jen na DEV (vzorky_dev), ostrá až po souhlasu.

SET @c := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pozadavky_nabidky' AND COLUMN_NAME = 'gate_cena_ok'
);
SET @sql := IF(@c = 0,
  'ALTER TABLE pozadavky_nabidky
    ADD COLUMN gate_cena_ok TINYINT(1) NULL DEFAULT NULL COMMENT ''Brána: cena schválena vývojem'',
    ADD COLUMN gate_tds_ok TINYINT(1) NULL DEFAULT NULL COMMENT ''Brána: TDS schváleno kvalitou'',
    ADD COLUMN gate_nutri_ok TINYINT(1) NULL DEFAULT NULL COMMENT ''Brána: nutri/senzorika OK'',
    ADD COLUMN gate_objednano TINYINT(1) NULL DEFAULT NULL COMMENT ''Brána: vzorek objednán'',
    ADD COLUMN gate_test1_ok TINYINT(1) NULL DEFAULT NULL COMMENT ''Brána: TEST 1 OK''',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- Backfill z id_status (NULL u led/ko necháme opatrně)
UPDATE pozadavky_nabidky SET
  gate_cena_ok = CASE
    WHEN id_status IN (5, 7, 15) THEN gate_cena_ok
    WHEN id_status IN (2, 14, 17) THEN 0
    WHEN id_status IN (3, 8, 9, 10, 11, 12, 13, 16, 4, 6) THEN 1
    ELSE 0
  END,
  gate_tds_ok = CASE
    WHEN id_status IN (5, 7, 15) THEN gate_tds_ok
    WHEN id_status IN (13, 8, 11, 10, 4, 16, 6) THEN 1
    ELSE 0
  END,
  gate_nutri_ok = CASE
    WHEN id_status IN (5, 7, 15) THEN gate_nutri_ok
    WHEN id_status IN (8, 11, 10, 4, 16, 6) THEN 1
    ELSE 0
  END,
  gate_objednano = CASE
    WHEN id_status IN (5, 7, 15) THEN gate_objednano
    WHEN id_status IN (11, 10, 4, 16, 6) THEN 1
    ELSE 0
  END,
  gate_test1_ok = CASE
    WHEN id_status IN (5, 7, 15) THEN gate_test1_ok
    WHEN id_status IN (16, 6) THEN 1
    ELSE 0
  END
WHERE gate_cena_ok IS NULL OR gate_tds_ok IS NULL;
