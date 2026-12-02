-- TEST 1 OK (#16) — malý / kuchyňský test; nabídka zůstává ve 3. fázi (nearchivuje).
-- Finální uzavření zůstává #6 (v UI: TEST 2 OK).

INSERT INTO ciselnik_statusu (id, nazev, barva_hex)
SELECT 16, 'TEST 1 OK (malý test)', '#5dade2'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM ciselnik_statusu WHERE id = 16);
