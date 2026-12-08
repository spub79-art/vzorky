<?php
/**
 * Označení fyzického dorazení vzorku.
 * Vývoj (nebo admin). Do 3. sloupce (stav 10) jen po schválení TDS kvalitou /
 * z OBJEDNÁNO. Před KVALITA OK jen datum + marker, stav beze změny.
 */
session_start();
if (empty($_SESSION['username'])) {
    die('Nepovolený přístup.');
}

include_once(__DIR__ . '/db_connect.php');
include_once(__DIR__ . '/boardFunctions.php');
include_once(__DIR__ . '/permissions.php');
include_once(__DIR__ . '/nabidka_gates.php');

$perms = loadSessionPermissions();
$is_adm = !empty($perms['is_adm']);
$is_vyvoj = !empty($perms['is_vyvoj']);

if (!$is_adm && !$is_vyvoj) {
    die('Dorazení vzorku označuje Vývoj.');
}

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    die('Chyba ID.');
}

$res = mysqli_query($conn, "SELECT pn.*, p.id AS req_id, s.nazev AS surovina_nazev, d.nazev AS dodavatel_nazev
    FROM pozadavky_nabidky pn
    INNER JOIN pozadavky p ON p.id = pn.id_pozadavek
    LEFT JOIN suroviny s ON s.id = p.id_surovina
    LEFT JOIN dodavatele d ON d.id = pn.id_dodavatel
    WHERE pn.id = $id LIMIT 1");
$row = $res ? mysqli_fetch_assoc($res) : null;
if (!$row) {
    die('Nabídka nenalezena.');
}

$st = (int)$row['id_status'];
if (nabidkaJeZamitnuta($st) || nabidkaJeOdlozena($st)) {
    die('U zamítnuté / odložené nabídky nelze označit dorazení.');
}
if ($st === 6) {
    die('Nabídka už je uzavřená (TEST OK).');
}
if (nabidkaMaVzorekDorazeny($row)) {
    die('OK'); // už označeno dřív
}

$result = nabidka_mark_vzorek_dorazil($conn, $row);
if ($result === false) {
    die('Chyba při uložení.');
}

if (function_exists('nabidka_brana_set') && nabidka_brana_tables_ready($conn)) {
    nabidka_brana_set($conn, $id, 'vzorek_dorazil', [
        'id_user' => $_SESSION['uid'] ?? null,
        'duvod' => 'VZOREK DORAZIL',
    ]);
}

echo 'OK';
