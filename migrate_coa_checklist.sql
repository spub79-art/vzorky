-- Fronta COA — checklist + formální schválení před TEST OK / výrobou
ALTER TABLE pozadavky_nabidky
    ADD COLUMN coa_checklist TEXT NULL DEFAULT NULL
        COMMENT 'JSON checklist fronty COA'
    AFTER kvalita_checklist,
    ADD COLUMN coa_schvaleno TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1 = COA OK kvalitou'
    AFTER coa_checklist;
