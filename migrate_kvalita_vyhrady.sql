-- Schválení TDS s výhradami — lidský text pro badge / historii
ALTER TABLE pozadavky_nabidky
    ADD COLUMN kvalita_vyhrady_text TEXT NULL DEFAULT NULL
        COMMENT 'Souhrn výhrad při KVALITA OK s výhradami'
    AFTER kvalita_checklist;
