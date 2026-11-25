-- Dodací lhůta u nabídky (šnek) — nastavuje Nákup, vidí všichni
ALTER TABLE pozadavky_nabidky
    ADD COLUMN dodaci_lhuta_dny INT NULL DEFAULT NULL
        COMMENT 'Dodací lhůta v kalendářních dnech (NULL = neuvedeno)';
