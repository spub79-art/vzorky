<?php
include_once("db_connect.php");
include_once("portfolio_helpers.php");
session_start();

if (empty($_SESSION['username'])) die("Nepřihlášen");

$sur_raw = $_POST['id_surovina'];
$poznamka = mysqli_real_escape_string($conn, $_POST['poznamka'] ?? '');
$priorita = intval($_POST['priorita']);
$produkty_ids_pre = pf_parse_post_ids($_POST['produkty'] ?? []);
$priorita = pf_effective_request_priorita($conn, $priorita, $produkty_ids_pre);
$bio = !empty($_POST['bio']) ? 1 : 0;
$vegan = !empty($_POST['vegan']) ? 1 : 0;
$bezlepek = !empty($_POST['bezlepek']) ? 1 : 0;
$kosher = !empty($_POST['kosher']) ? 1 : 0;
$halal    = intval($_POST['halal']);

$mnozstvi_raw = trim($_POST['mnozstvi'] ?? '');
$mnozstvi = ($mnozstvi_raw !== '') ? floatval(str_replace(',', '.', $mnozstvi_raw)) : 0;
$mj = mysqli_real_escape_string($conn, trim($_POST['mj'] ?? 'kg'));

// LOGIKA PRO NOVOU SUROVINU
if (!is_numeric($sur_raw)) {
    $sur_name = mysqli_real_escape_string($conn, $sur_raw);
    mysqli_query($conn, "INSERT INTO suroviny (nazev) VALUES ('$sur_name')");
    $id_surovina = mysqli_insert_id($conn);
} else {
    $id_surovina = intval($sur_raw);
}

if ($id_surovina == 0) die("Chyba suroviny");

$force_create = intval($_POST['force_create'] ?? 0);

if ($force_create == 0) {
    // --- START: CHYTRÁ KONTROLA DUPLICIT ---
    // Zkontrolujeme přesnou shodu: Surovina + všechny certifikáty
    $check_sql = "SELECT id FROM pozadavky 
                  WHERE id_surovina = $id_surovina 
                  AND bio = $bio AND vegan = $vegan AND bezlepek = $bezlepek AND kosher = $kosher AND halal = $halal
                  AND id_status NOT IN (5, 6, 7) LIMIT 1";
    $check_res = mysqli_query($conn, $check_sql);

    if ($check_res && mysqli_num_rows($check_res) > 0) {
        $existujici = mysqli_fetch_assoc($check_res);
        // Pošleme speciální klíč EXACT_DUP
        die("EXACT_DUP|" . $existujici['id']);
    }
    // --- KONEC: KONTROLY DUPLICIT ---
}

// Zjištění identity a role
$zadavatel_jmeno = is_array($_SESSION['username']) ? $_SESSION['username'][0] : ($_SESSION['username'] ?? 'Neznámý');
$loginname = (string)($_SESSION['loginname'] ?? '');
$is_kamila = ($loginname === 'kamila')
    || (stripos($zadavatel_jmeno, 'Kamila Much') !== false);

// Výjimka: Kamila zakládá za Terezu — viditelně přiznat obě
$za_terezu = $is_kamila && !empty($_POST['za_terezu']);
if ($za_terezu) {
    $zadavatel_jmeno = 'Tereza Havrlandová — zadala Kamila Muchová';
}
$zadavatel_jmeno_db = mysqli_real_escape_string($conn, $zadavatel_jmeno);

$zadavatel_role = 'cumil';
if (!empty($_SESSION['vyvoj'])) $zadavatel_role = 'vyvoj';
if (!empty($_SESSION['portfolio'])) $zadavatel_role = 'portfolio';
if (!empty($_SESSION['orders'])) $zadavatel_role = 'orders';
if (!empty($_SESSION['kvalita'])) $zadavatel_role = 'kvalita';
if (!empty($_SESSION['adm'])) $zadavatel_role = 'adm';
// Za Terezu = vývojový požadavek (Tereza je vývoj), i když Kamila má roli nákup
if ($za_terezu) {
    $zadavatel_role = 'vyvoj';
}

$sql = "INSERT INTO pozadavky (id_surovina, id_status, bio, vegan, bezlepek, kosher, halal, priorita, Mnozstvi, mj, poznamka, datumPozadavek, zadavatel_role, zadavatel_jmeno) 
        VALUES ($id_surovina, 1, $bio, $vegan, $bezlepek, $kosher, $halal, $priorita, $mnozstvi, '$mj', '$poznamka', NOW(), '$zadavatel_role', '$zadavatel_jmeno_db')";

if (mysqli_query($conn, $sql)) {
    $new_req_id = mysqli_insert_id($conn);

    pf_save_request_zakaznici($conn, $new_req_id, pf_parse_post_zakaznici($_POST));
    pf_sync_request_produkty($conn, $new_req_id, pf_parse_post_ids($_POST['produkty'] ?? []), $id_surovina);

    // První zápis do sjednocené historie požadavku
    $uid = $_SESSION['uid'] ?? 0;
    $log_text = "Požadavek založen (Priorita: " . ($priorita == 1 ? "Urgentní" : "Normální") . ").";
    if ($za_terezu) {
        $log_text = "Požadavek založen za Terezu Havrlandovou (zadala Kamila Muchová). Priorita: "
            . ($priorita == 1 ? "Urgentní" : "Normální") . ".";
    }
    $log_sql = "INSERT INTO historie_pozadavku (id_pozadavek, id_nabidka, typ_zaznamu, id_user, jmeno_user, text_hodnota) 
                VALUES ($new_req_id, 0, 'zalozeni', $uid, '$zadavatel_jmeno_db', '$log_text')";
    mysqli_query($conn, $log_sql);

    // Volitelně hned do Krabice od bot (fyzický vzorek, neznámý dodavatel)
    if (!empty($_POST['krabice']) && (!empty($_SESSION['vyvoj']) || !empty($_SESSION['adm']))) {
        include_once(__DIR__ . '/krabice_helpers.php');
        if (krabice_has_columns($conn)) {
            $krabice_pozn = trim($_POST['krabice_poznamka'] ?? '');
            $krabice_pozn_sql = mysqli_real_escape_string($conn, mb_substr($krabice_pozn, 0, 500));
            mysqli_query($conn, "UPDATE pozadavky SET
                krabice_stav = 'aktivni',
                krabice_datum = CURDATE(),
                krabice_poznamka = " . ($krabice_pozn_sql !== '' ? "'$krabice_pozn_sql'" : 'NULL') . ",
                krabice_id_nabidka = NULL,
                krabice_uzavreno = NULL
                WHERE id = $new_req_id");
            $hist = 'Krabice od bot: fyzický vzorek (neznámý dodavatel) · při založení';
            if ($krabice_pozn !== '') {
                $hist .= ' — ' . $krabice_pozn;
            }
            $hist_esc = mysqli_real_escape_string($conn, $hist);
            mysqli_query($conn, "INSERT INTO historie_pozadavku (id_pozadavek, id_nabidka, typ_zaznamu, id_user, jmeno_user, text_hodnota)
                VALUES ($new_req_id, 0, 'status', $uid, '$zadavatel_jmeno_db', '$hist_esc')");
        }
    }

    // Telegram notifikace (zachována, jen ošetřena proti prázdné poznámce)
    include_once("telegram.php");
    $sur_nazev = "Neznámá surovina";
    $q_sur = mysqli_query($conn, "SELECT nazev FROM suroviny WHERE id = " . (int)$id_surovina);
    if ($q_sur && $r_sur = mysqli_fetch_assoc($q_sur)) {
        $sur_nazev = $r_sur['nazev'];
    }

    $esc = function_exists('telegram_escape') ? 'telegram_escape' : 'htmlspecialchars';
    $prio_text = ($priorita == 1) ? "🚨 URGENTNÍ" : "Normální";
    $msg = "🆕 <b>NÁKUP: Byl zadán nový požadavek na surovinu!</b>\n\n";
    $msg .= "<b>Surovina:</b> " . $esc($sur_nazev) . "\n";
    $msg .= "<b>Priorita:</b> " . $prio_text . "\n";
    $msg .= "<b>Zadal/a:</b> " . $esc($zadavatel_jmeno) . "\n";
    if (!empty($poznamka)) {
        $msg .= "<b>Zadání:</b> " . $esc(trim($poznamka)) . "\n";
    }

    $is_dev = (strpos($_SERVER['REQUEST_URI'] ?? '', 'dev-vzorky') !== false);
    $base_url = $is_dev ? "https://docs.lifefood.eu/dev-vzorky" : "https://docs.lifefood.eu/vzorky";
    $link = $base_url . "/index.php?Pozadavek=1&req_id=" . $new_req_id;
    $msg .= "\n👉 <a href=\"" . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "\">Otevřít detail požadavku v systému</a>";

    if (!sendTelegram($msg, 'nakup') && function_exists('telegram_log')) {
        telegram_log('ajax_add_request: notifikace nedorazila pro pozadavek #' . (int)$new_req_id);
    }

    file_put_contents('last_change.txt', time());
    echo "OK";
} else {
    echo "Chyba databáze: " . mysqli_error($conn);
}
?>