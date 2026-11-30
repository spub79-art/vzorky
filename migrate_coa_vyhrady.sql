-- COA schválení s výhradami — lidský text pro badge / historii
ALTER TABLE pozadavky_nabidky
    ADD COLUMN coa_vyhrady_text TEXT NULL DEFAULT NULL
        COMMENT 'Souhrn výhrad při COA OK s výhradami'
    AFTER coa_schvaleno;
