-- Doplnění kompletní sady bran + backfill.
-- Jen DEV (vzorky_dev). Ostrá až po souhlasu.

INSERT INTO nabidka_brana_def (kod, nazev, popis, rule_kod, poradi) VALUES
  ('cena_ok',        'Cena OK',              'Vývoj schválil cenu',                 'cena_gt_0', 10),
  ('tds_ok',         'TDS OK',               'Kvalita schválila TDS',               NULL,        20),
  ('nutri_ok',       'Nutri / senzorika OK', 'Vývoj — nutri/senzorika',              NULL,        30),
  ('objednano',      'Objednáno',            'Nákup objednal vzorek',               NULL,        40),
  ('vzorek_dorazil', 'Vzorek dorazil',       'Fyzické dorazení vzorku',             NULL,        45),
  ('coa_ok',         'COA OK',               'COA schváleno (nebo není potřeba)',   NULL,        48),
  ('test1_ok',       'TEST 1 OK',            'Technologický test 1 OK',             NULL,        50),
  ('test2_ok',       'TEST 2 OK',            'Finální test OK / hotovo',            NULL,        60)
ON DUPLICATE KEY UPDATE
  nazev = VALUES(nazev),
  popis = VALUES(popis),
  rule_kod = VALUES(rule_kod),
  poradi = VALUES(poradi),
  aktivni = 1;

-- Backfill nových bran z id_status / sloupců
INSERT IGNORE INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
SELECT pn.id, d.id, NOW(), NULL, 'backfill status test2', NULL
FROM pozadavky_nabidky pn
JOIN nabidka_brana_def d ON d.kod = 'test2_ok'
WHERE pn.id_status = 6;

INSERT IGNORE INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
SELECT pn.id, d.id, NOW(), NULL, 'backfill status test1', NULL
FROM pozadavky_nabidky pn
JOIN nabidka_brana_def d ON d.kod = 'test1_ok'
WHERE pn.id_status IN (16, 6);

INSERT IGNORE INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
SELECT pn.id, d.id, NOW(), NULL, 'backfill vzorek_dorazil', NULL
FROM pozadavky_nabidky pn
JOIN nabidka_brana_def d ON d.kod = 'vzorek_dorazil'
WHERE pn.vzorek_dorazil IS NOT NULL AND pn.vzorek_dorazil != '' AND pn.vzorek_dorazil != '0000-00-00';

INSERT IGNORE INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
SELECT pn.id, d.id, NOW(), NULL, 'backfill coa_ok', NULL
FROM pozadavky_nabidky pn
JOIN nabidka_brana_def d ON d.kod = 'coa_ok'
WHERE IFNULL(pn.coa_schvaleno, 0) = 1;

INSERT INTO nabidka_brana_log (id_nabidka, id_brana, akce, created_at, id_user, duvod, snapshot)
SELECT b.id_nabidka, b.id_brana, 'set', b.nastaveno_at, NULL, CONCAT('backfill:', IFNULL(b.duvod, '')), NULL
FROM nabidka_brana b
JOIN nabidka_brana_def d ON d.id = b.id_brana
WHERE d.kod IN ('test2_ok', 'coa_ok', 'vzorek_dorazil')
  AND NOT EXISTS (
    SELECT 1 FROM nabidka_brana_log l
    WHERE l.id_nabidka = b.id_nabidka AND l.id_brana = b.id_brana AND l.akce = 'set'
  );
