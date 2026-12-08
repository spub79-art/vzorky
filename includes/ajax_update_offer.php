<?php
include_once("db_connect.php");
include_once("boardFunctions.php");
include_once("permissions.php");
if (session_status() === PHP_SESSION_NONE) session_start();

requireNakupAccess();

$id_nabidka = (int)$_POST['id_nabidka'];
$cena_clean = floatval(str_replace(',', '.', $_POST['cena'] ?? '0'));
$mena = $_POST['mena'] ?? 'CZK'; // PŘIDÁNO: CHYTÁME MĚNU
$moq_raw = trim($_POST['moq_qty'] ?? '');
$moq_qty = ($moq_raw !== '') ? floatval(str_replace(',', '.', $moq_raw)) : null;
$moq_mj = trim($_POST['moq_mj'] ?? 'kg');
$poznamka_vstup = nabidka_strip_dopravne(trim($_POST['poznamka_nakup'] ?? ''));
$has_dopravne_field = array_key_exists('dopravne', $_POST);
$dopravne_raw = trim((string)($_POST['dopravne'] ?? ''));
$has_lhuta_field = array_key_exists('dodaci_lhuta_dny', $_POST);
$lhuta_dny = $has_lhuta_field ? nabidka_parse_lhuta_post($_POST['dodaci_lhuta_dny'] ?? '') : null;
$has_lhuta_col = nabidka_has_lhuta_column($conn);
$dodavatel_raw = trim($_POST['dodavatel_raw'] ?? '');

$user_id = !empty($_SESSION['uid']) ? (int)$_SESSION['uid'] : null;
$user_name = $_SESSION['username'] ?? 'Neznámý';

// Auditní záznam (bez značky Dopravné — ta se drží samostatně na začátku poznámky)
$audit_bits = [];
if ($poznamka_vstup !== '') {
    $audit_bits[] = $poznamka_vstup;
} else {
    $audit_bits[] = 'Změna parametrů (cena/MOQ/dodavatel) - vráceno k novému schválení.';
}
if ($has_dopravne_field) {
    if ($dopravne_raw !== '' && (float)str_replace(',', '.', $dopravne_raw) > 0) {
        $audit_bits[] = 'Dopravné: ' . str_replace(',', '.', $dopravne_raw) . ' Kč/MJ';
    } else {
        $audit_bits[] = 'Dopravné zrušeno';
    }
}
if ($has_lhuta_field && $has_lhuta_col) {
    $audit_bits[] = ($lhuta_dny !== null)
        ? nabidka_lhuta_title($lhuta_dny)
        : 'Dodací lhůta zrušena';
}
$audit_entry = "\n[OPRAVA - {$user_name} - " . date("j.n. H:i") . "]: " . implode(' · ', $audit_bits);

// Zajištění existence dodavatele, pokud ho Nákup přepsal
$id_dodavatel = 0;
if (!empty($dodavatel_raw)) {
    $stmt = $conn->prepare("SELECT id FROM dodavatele WHERE nazev = ?");
    $stmt->bind_param("s", $dodavatel_raw);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($row = $res->fetch_assoc()) {
        $id_dodavatel = $row['id'];
    } else {
        $stmt_ins = $conn->prepare("INSERT INTO dodavatele (nazev) VALUES (?)");
        $stmt_ins->bind_param("s", $dodavatel_raw);
        $stmt_ins->execute();
        $id_dodavatel = $conn->insert_id;
    }
}

$res_cur = mysqli_query($conn, "SELECT id_status, id_pozadavek, poznamka_nakup FROM pozadavky_nabidky WHERE id = $id_nabidka");
$row_cur = mysqli_fetch_assoc($res_cur);
if (!$row_cur) die('Nabídka nenalezena.');

$cur_st = (int)$row_cur['id_status'];
$allowed = [2, 3, STATUS_NABIDKA_BEZ_CENY, STATUS_VZOREK_MA, 9, 12, 13];
if (!in_array($cur_st, $allowed, true)) die('Tuto nabídku v tomto stavu nelze upravit.');

$bez_ceny = !empty($_POST['bez_ceny']);
// Ze VZOREK MÁME: s cenou → 2, bez ceny → 14; jinde musí být cena
if ($cur_st === STATUS_VZOREK_MA && $bez_ceny) {
    $cena_clean = 0;
    $new_status = STATUS_NABIDKA_BEZ_CENY;
} elseif ($cena_clean <= 0) {
    die('Zadejte cenu větší než nula.');
} else {
    $new_status = 2;
}

$status_list = implode(',', $allowed);

// Dopravné držíme jako jednu značku na začátku poznámky (ne hromadíme duplicity při opravách)
$note_base = (string)($row_cur['poznamka_nakup'] ?? '');
if ($has_dopravne_field) {
    $note_base = nabidka_apply_dopravne($note_base, $dopravne_raw);
}
$poznamka_final = $note_base . $audit_entry;

// Lhůta jako literál (NULL nebo int) — bind_param u NULL+i je nespolehlivý
$lhuta_sql = '';
if ($has_lhuta_field && $has_lhuta_col) {
    $lhuta_sql = ', dodaci_lhuta_dny = ' . ($lhuta_dny === null ? 'NULL' : (int)$lhuta_dny);
}

if ($id_dodavatel > 0) {
    $sql = "UPDATE pozadavky_nabidky SET 
            id_dodavatel = ?,
            cena_nabidka = ?, 
            moq_mnozstvi = ?, 
            moq_mj = ?, 
            mena = ?,
            poznamka_nakup = ?,
            id_user_posledni_zmena = ?,
            id_status = ?
            $lhuta_sql
            WHERE id = ? AND id_status IN ($status_list)";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iddsssiii", $id_dodavatel, $cena_clean, $moq_qty, $moq_mj, $mena, $poznamka_final, $user_id, $new_status, $id_nabidka);
} else {
    $sql = "UPDATE pozadavky_nabidky SET 
            cena_nabidka = ?, 
            moq_mnozstvi = ?, 
            moq_mj = ?, 
            mena = ?,
            poznamka_nakup = ?,
            id_user_posledni_zmena = ?,
            id_status = ?
            $lhuta_sql
            WHERE id = ? AND id_status IN ($status_list)";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ddsssiii", $cena_clean, $moq_qty, $moq_mj, $mena, $poznamka_final, $user_id, $new_status, $id_nabidka);
}

if ($stmt->execute()) {
    // Zjistíme detaily pro notifikaci a update hlavního požadavku
    $q_info = mysqli_query($conn, "SELECT pn.id_pozadavek, s.nazev as sur_nazev, d.nazev as dod_nazev 
                                   FROM pozadavky_nabidky pn 
                                   JOIN pozadavky p ON pn.id_pozadavek = p.id 
                                   JOIN suroviny s ON p.id_surovina = s.id 
                                   LEFT JOIN dodavatele d ON pn.id_dodavatel = d.id
                                   WHERE pn.id = $id_nabidka");
    $id_pozadavek = 0;
    $sur_nazev = "Neznámá surovina";
    $dod_nazev = "Neznámý dodavatel";

    if ($q_info && $r_info = mysqli_fetch_assoc($q_info)) {
        $id_pozadavek = $r_info['id_pozadavek'];
        $sur_nazev = $r_info['sur_nazev'];
        $dod_nazev = $r_info['dod_nazev'] ? $r_info['dod_nazev'] : $dodavatel_raw;
    }

    if ($id_pozadavek > 0 && $new_status == 2 && in_array($cur_st, [2, 3, STATUS_NABIDKA_BEZ_CENY, STATUS_VZOREK_MA, 9, 12, 13], true)) {
        mysqli_query($conn, "UPDATE pozadavky SET id_status = 2 WHERE id = $id_pozadavek");
    }
    if ($id_pozadavek > 0 && $cur_st === STATUS_VZOREK_MA) {
        $hist_txt = ($new_status === STATUS_NABIDKA_BEZ_CENY)
            ? 'Nákup převzal VZOREK MÁME → nabídka bez ceny (doplní TDS / cenu).'
            : 'Nákup dohnal VZOREK MÁME → nabídka s cenou (čeká CENA OK).';
        zapis_do_historie($conn, $id_pozadavek, $id_nabidka, 'status', $hist_txt, (string)$cur_st, (string)$new_status);
    }

    // --- START: CHYTRÉ TELEGRAM NOTIFIKACE (Úprava nabídky) ---
    include_once("telegram.php");

    $kdo = is_array($_SESSION['username']) ? $_SESSION['username'][0] : ($_SESSION['username'] ?? 'Někdo z nákupu');
    $cena_formatovana = number_format($cena_clean, (floor($cena_clean) == $cena_clean ? 0 : 2), ',', ' ') . " " . $mena;

    if (in_array($cur_st, [9, 12, 13, STATUS_NABIDKA_BEZ_CENY, STATUS_VZOREK_MA], true) && $cena_clean > 0) {
        $msg = "💰 <b>VÝVOJ: Nákup doplnil/změnil cenu — čeká se na CENA OK</b>\n\n";
        $msg .= "📌 <b>ID:</b> Požadavek #$id_pozadavek | Nabídka #$id_nabidka\n";
        $msg .= "<b>Surovina:</b> " . htmlspecialchars($sur_nazev) . "\n";
        $msg .= "<b>Dodavatel:</b> " . htmlspecialchars($dod_nazev) . "\n";
        $msg .= "<b>Cena:</b> " . $cena_formatovana . "\n";
        $msg .= "<b>Upravil/a:</b> " . htmlspecialchars($kdo) . "\n";
        $msg .= "\n<i>Schválení ceny vývojem (CENA OK + množství) je povinné před dalším postupem.</i>";
    } else {
        $msg = "✏️ <b>VÝVOJ: Nabídka byla upravena a vrácena ke schválení!</b>\n\n";
        $msg .= "📌 <b>ID:</b> Požadavek #$id_pozadavek | Nabídka #$id_nabidka\n";
        $msg .= "<b>Surovina:</b> " . htmlspecialchars($sur_nazev) . "\n";
        $msg .= "<b>Dodavatel:</b> " . htmlspecialchars($dod_nazev) . "\n";
        $msg .= "<b>Nová cena:</b> " . $cena_formatovana . "\n";
        if ($moq_qty > 0) {
            $msg .= "<b>MOQ:</b> $moq_qty " . htmlspecialchars($moq_mj) . "\n";
        }
        $msg .= "<b>Upravil/a:</b> " . htmlspecialchars($kdo) . "\n";
        $msg .= "\n<i>Prosím o opětovné schválení ceny (Tlačítko CENA OK).</i>";
    }

    $is_dev = (strpos($_SERVER['REQUEST_URI'], 'dev-vzorky') !== false);
    $base_url = $is_dev ? "https://docs.lifefood.eu/dev-vzorky" : "https://docs.lifefood.eu/vzorky";
    $link = $base_url . "/index.php?Pozadavek=1&req_id=" . $id_pozadavek;
    $msg .= "\n\n👉 <a href='" . $link . "'>Otevřít detail v systému</a>";

    sendTelegram($msg, 'vyvoj');
    // --- KONEC: CHYTRÉ TELEGRAM NOTIFIKACE ---

    file_put_contents('last_change.txt', time());
    echo "OK";
} else {
    echo "Chyba databáze: " . $stmt->error;
}
?>