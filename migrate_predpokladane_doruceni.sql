-- Předpokládané doručení vzorku u požadavku (přehled „Očekávané vzorky“)
ALTER TABLE pozadavky
    ADD COLUMN predpokladane_doruceni DATE NULL DEFAULT NULL
        COMMENT 'Termín, kdy má dorazit vzorek'
    AFTER datumPozadavek;
