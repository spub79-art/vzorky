-- Předpokládané doručení vzorku u nabídky (přehled „Očekávané vzorky“)
-- Pozn.: na běžících DB použij migrate_doruceni_na_nabidku.sql (přesun z pozadavky).
ALTER TABLE pozadavky_nabidky
    ADD COLUMN predpokladane_doruceni DATE NULL DEFAULT NULL
        COMMENT 'Termín, kdy má dorazit vzorek této nabídky'
    AFTER vzorek_objednan;
