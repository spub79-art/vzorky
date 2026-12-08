-- Nák−: zápis fyzického vzorku z etikety + stav VZOREK MÁME (#17)
-- Spusťte na vzorky_dev (pak případně ostrá).

-- users.nakup_minus
SET @c := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'nakup_minus'
);
SET @sql := IF(@c = 0,
  'ALTER TABLE users ADD COLUMN nakup_minus TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''Nák−: zápis VZOREK MÁME'' AFTER nakup_pristup',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- pozadavky_nabidky.nazev_na_etikete
SET @c := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pozadavky_nabidky' AND COLUMN_NAME = 'nazev_na_etikete'
);
SET @sql := IF(@c = 0,
  'ALTER TABLE pozadavky_nabidky ADD COLUMN nazev_na_etikete VARCHAR(255) NULL DEFAULT NULL AFTER sarze',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- pozadavky_nabidky.expirace
SET @c := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pozadavky_nabidky' AND COLUMN_NAME = 'expirace'
);
SET @sql := IF(@c = 0,
  'ALTER TABLE pozadavky_nabidky ADD COLUMN expirace DATE NULL DEFAULT NULL AFTER nazev_na_etikete',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

INSERT INTO ciselnik_statusu (id, nazev, barva_hex)
SELECT 17, 'VZOREK MÁME', '#16a085'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ciselnik_statusu WHERE id = 17);
