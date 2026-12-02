-- Předpokládané doručení patří k nabídce (dodavateli), ne k celému požadavku.
-- 1) sloupec na nabídce
-- 2) přenos stávajících hodnot z požadavku na aktivní nabídky
-- 3) drop starého sloupce na požadavku

ALTER TABLE pozadavky_nabidky
    ADD COLUMN predpokladane_doruceni DATE NULL DEFAULT NULL
        COMMENT 'Termín, kdy má dorazit vzorek této nabídky'
    AFTER vzorek_objednan;

UPDATE pozadavky_nabidky pn
INNER JOIN pozadavky p ON p.id = pn.id_pozadavek
SET pn.predpokladane_doruceni = p.predpokladane_doruceni
WHERE p.predpokladane_doruceni IS NOT NULL
  AND p.predpokladane_doruceni <> '0000-00-00'
  AND pn.id_status NOT IN (5, 6, 7, 15);

ALTER TABLE pozadavky
    DROP COLUMN predpokladane_doruceni;
