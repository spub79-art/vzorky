-- Checklist stavu fronty kvality (JSON mapa krok_id => 0/1)
ALTER TABLE pozadavky_nabidky
    ADD COLUMN kvalita_checklist TEXT NULL DEFAULT NULL
        COMMENT 'JSON checklist fronty kvality'
    AFTER sarze;
