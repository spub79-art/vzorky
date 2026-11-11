-- Fyzický vzorek u požadavku bez známého dodavatele („Krabice od bot“)
-- Spustit jednorázově na dev/prod.

ALTER TABLE pozadavky
    ADD COLUMN krabice_stav VARCHAR(20) NULL DEFAULT NULL
        COMMENT 'aktivni | prirazeno | vyrazeno',
    ADD COLUMN krabice_datum DATE NULL
        COMMENT 'Kdy fyzický (neznámý) vzorek dorazil',
    ADD COLUMN krabice_poznamka VARCHAR(500) NULL
        COMMENT 'Poznámka — kde leží, štítek, atd.',
    ADD COLUMN krabice_id_nabidka INT NULL
        COMMENT 'Nabídka, ke které byl později přiřazen',
    ADD COLUMN krabice_uzavreno DATETIME NULL
        COMMENT 'Kdy přiřazeno / vyřazeno';

CREATE INDEX idx_pozadavky_krabice ON pozadavky (krabice_stav);
