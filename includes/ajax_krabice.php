<?php
/**
 * AJAX: Krabice od bot (neznámý fyzický vzorek u požadavku).
 * action: add | assign | discard
 */
session_start();
if (empty($_SESSION['username'])) {
    die('Nepovolený přístup.');
}

include_once(__DIR__ . '/db_connect.php');
include_once(__DIR__ . '/boardFunctions.php');
include_once(__DIR__ . '/krabice_helpers.php');
include_once(__DIR__ . '/permissions.php');

$perms = loadSessionPermissions();
$is_adm = !empty($perms['is_adm']);
$is_vyvoj = !empty($perms['is_vyvoj']);
$can_nakup = !empty($perms['can_nakup']);

if (!$is_adm && !$is_vyvoj && !$can_nakup) {
    die('Nemáte oprávnění.');
}

if (!krabice_has_columns($conn)) {
    die('Spusťte migraci migrate_krabice_od_bot.sql');
}

$action = trim($_POST['action'] ?? '');
$req_id = (int)($_POST['req_id'] ?? 0);

if ($req_id <= 0) {
    die('Chybí ID požadavku.');
}

$q = mysqli_query($conn, "SELECT * FROM pozadavky WHERE id = $req_id LIMIT 1");
$req = $q ? mysqli_fetch_assoc($q) : null;
if (!$req) {
    die('Požadavek nenalezen.');
}

$stav = $req['krabice_stav'] ?? null;

if ($action === 'add') {
    if (!$is_adm && !$is_vyvoj) {
        die('Do krabice dává Vývoj.');
    }
    if ($stav === 'aktivni') {
        die('U tohoto požadavku už je vzorek v krabici od bot.');
    }

    $poznamka = trim($_POST['poznamka'] ?? '');
    $datum_raw = trim($_POST['datum'] ?? '');
    if ($datum_raw === '') {
        $datum_raw = date('Y-m-d');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum_raw)) {
        die('Neplatné datum.');
    }

    $pozn_sql = mysqli_real_escape_string($conn, mb_substr($poznamka, 0, 500));
    $dat_sql = mysqli_real_escape_string($conn, $datum_raw);

    $ok = mysqli_query($conn, "UPDATE pozadavky SET
        krabice_stav = 'aktivni',
        krabice_datum = '$dat_sql',
        krabice_poznamka = " . ($pozn_sql !== '' ? "'$pozn_sql'" : 'NULL') . ",
        krabice_id_nabidka = NULL,
        krabice_uzavreno = NULL
        WHERE id = $req_id");
    if (!$ok) {
        die('Chyba DB: ' . mysqli_error($conn));
    }

    $hist = 'Krabice od bot: fyzický vzorek (neznámý dodavatel) · ' . date('j.n.Y', strtotime($datum_raw));
    if ($poznamka !== '') {
        $hist .= ' — ' . $poznamka;
    }
    zapis_do_historie($conn, $req_id, 0, 'status', $hist);
    die('OK');
}

if ($action === 'assign') {
    if (!$is_adm && !$is_vyvoj) {
        die('Přiřazení dělá Vývoj.');
    }
    if ($stav !== 'aktivni') {
        die('V krabici není aktivní vzorek.');
    }

    $offer_id = (int)($_POST['offer_id'] ?? 0);
    if ($offer_id <= 0) {
        die('Vyberte nabídku.');
    }

    $oq = mysqli_query($conn, "SELECT pn.*, p.id AS req_id, d.nazev AS dodavatel_nazev
        FROM pozadavky_nabidky pn
        INNER JOIN pozadavky p ON p.id = pn.id_pozadavek
        LEFT JOIN dodavatele d ON d.id = pn.id_dodavatel
        WHERE pn.id = $offer_id AND pn.id_pozadavek = $req_id LIMIT 1");
    $off = $oq ? mysqli_fetch_assoc($oq) : null;
    if (!$off) {
        die('Nabídka nepatří k tomuto požadavku.');
    }
    $st = (int)$off['id_status'];
    if (nabidkaJeZamitnuta($st) || nabidkaJeOdlozena($st)) {
        die('Nelze přiřadit k zamítnuté / odložené nabídce.');
    }

    $mark = nabidka_mark_vzorek_dorazil($conn, $off);
    if ($mark === false) {
        die('Nepodařilo se označit dorazení u nabídky.');
    }

    mysqli_query($conn, "UPDATE pozadavky SET
        krabice_stav = 'prirazeno',
        krabice_id_nabidka = $offer_id,
        krabice_uzavreno = NOW()
        WHERE id = $req_id");

    $dod = $off['dodavatel_nazev'] ?? 'Dodavatel';
    zapis_do_historie($conn, $req_id, $offer_id, 'status',
        'Krabice od bot → přiřazeno k nabídce ' . $dod . ' (#' . $offer_id . ')');
    die('OK');
}

if ($action === 'discard') {
    if (!$is_adm && !$is_vyvoj) {
        die('Vyřazení dělá Vývoj.');
    }
    if ($stav !== 'aktivni') {
        die('V krabici není aktivní vzorek.');
    }

    $poznamka = trim($_POST['poznamka'] ?? '');
    $extra = '';
    if ($poznamka !== '') {
        $pozn_sql = mysqli_real_escape_string($conn, mb_substr($poznamka, 0, 500));
        $extra = ", krabice_poznamka = CONCAT(IFNULL(krabice_poznamka,''), IF(krabice_poznamka IS NULL OR krabice_poznamka='', '', ' | '), 'Vyřazeno: $pozn_sql')";
    }

    $ok = mysqli_query($conn, "UPDATE pozadavky SET
        krabice_stav = 'vyrazeno',
        krabice_uzavreno = NOW()
        $extra
        WHERE id = $req_id");
    if (!$ok) {
        die('Chyba DB: ' . mysqli_error($conn));
    }

    $hist = 'Krabice od bot: vzorek vyřazen (nerozklíčováno)';
    if ($poznamka !== '') {
        $hist .= ' — ' . $poznamka;
    }
    zapis_do_historie($conn, $req_id, 0, 'status', $hist);
    die('OK');
}

die('Neznámá akce.');
