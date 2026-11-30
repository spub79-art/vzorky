-- Jednorázový repair: nabídky ve stavu CENA OK (3) s nahraným TDS (~spec)
-- → posun na kontrolu kvality (12). Nahrazuje zrušené tlačítko PŘEDAT KVALITĚ.
-- Spusťte na DEV i produkci zvlášť.

UPDATE pozadavky_nabidky
SET id_status = 12,
    updated_at = NOW()
WHERE id_status = 3
  AND seznam_souboru IS NOT NULL
  AND seznam_souboru LIKE '%~spec%';
