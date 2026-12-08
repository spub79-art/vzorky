<?php
/**
 * Nák−: zápis fyzického vzorku z etikety → nabídka ve stavu VZOREK MÁME (#17).
 * Nepřiřazuje id_nakupci. Nákup pak nabídku dožene (cena/TDS).
 */
include_once("db_connect.php");
include_once("boardFunctions.php");
include_once("permissions.php");
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

requireNakupMinusAccess();

$id_pozadavek = (int)($_POST['id_pozadavek'] ?? 0);
$dodavatel_raw = trim((string)($_POST['dodavatel_raw'] ?? ''));
$nazev_etiketa = trim((string)($_POST['nazev_na_etikete'] ?? ''));
$sarze = trim((string)($_POST['sarze'] ?? ''));
$expirace_raw = trim((string)($_POST['expirace'] ?? ''));
$poznamka_vstup = trim((string)($_POST['poznamka'] ?? ''));

if ($id_pozadavek <= 0) {
    die('Chybí ID požadavku.');
}
if ($dodavatel_raw === '') {
    die('Zadejte dodavatele z etikety.');
}
if ($nazev_etiketa === '') {
    die('Zadejte přesný název z obalu.');
}

$expirace_sql = 'NULL';
if ($expirace_raw !== '') {
    $ts = strtotime($expirace_raw);
    if ($ts === false) {
        die('Neplatné datum expirace.');
    }
    $expirace_sql = "'" . mysqli_real_escape_string($conn, date('Y-m-d', $ts)) . "'";
}

$q_req = mysqli_query($conn, "SELECT id, id_status FROM pozadavky WHERE id = $id_pozadavek LIMIT 1");
if (!$q_req || !($req = mysqli_fetch_assoc($q_req))) {
    die('Požadavek nenalezen.');
}
if (in_array((int)$req['id_status'], [5, 6, 7], true)) {
    die('K ukončenému požadavku nelze zapsat vzorek.');
}

$id_dodavatel = 0;
$stmt = $conn->prepare("SELECT id FROM dodavatele WHERE nazev = ?");
$stmt->bind_param("s", $dodavatel_raw);
$stmt->execute();
$res = $stmt->get_result();
if ($row = $res->fetch_assoc()) {
    $id_dodavatel = (int)$row['id'];
} else {
    $stmt_ins = $conn->prepare("INSERT INTO dodavatele (nazev) VALUES (?)");
    $stmt_ins->bind_param("s", $dodavatel_raw);
    $stmt_ins->execute();
    $id_dodavatel = (int)$conn->insert_id;
}
if ($id_dodavatel <= 0) {
    die('Nepodařilo se uložit dodavatele.');
}

$user_id = !empty($_SESSION['uid']) ? (int)$_SESSION['uid'] : null;
$user_name = is_array($_SESSION['username'] ?? null)
    ? ($_SESSION['username'][0] ?? 'Neznámý')
    : ($_SESSION['username'] ?? 'Neznámý');
$datum = date('j.n. H:i');

$bits = ["Název na obalu: $nazev_etiketa"];
if ($sarze !== '') {
    $bits[] = "Šarže: $sarze";
}
if ($expirace_raw !== '') {
    $bits[] = 'Expirace: ' . date('j.n.Y', strtotime($expirace_raw));
}
if ($poznamka_vstup !== '') {
    $bits[] = $poznamka_vstup;
}
$finalni_poznamka = '[Vzorek - ' . $user_name . ' - ' . $datum . ']: ' . implode(' · ', $bits);

$id_status = STATUS_VZOREK_MA;
$nazev_db = mysqli_real_escape_string($conn, $nazev_etiketa);
$sarze_db = mysqli_real_escape_string($conn, $sarze);
$pozn_db = mysqli_real_escape_string($conn, $finalni_poznamka);
$uid_sql = $user_id ? (int)$user_id : 'NULL';

$sql = "INSERT INTO pozadavky_nabidky
        (id_pozadavek, id_dodavatel, cena_nabidka, mena, id_status, id_user_posledni_zmena,
         poznamka_nakup, sarze, nazev_na_etikete, expirace)
        VALUES
        ($id_pozadavek, $id_dodavatel, 0, 'CZK', $id_status, $uid_sql,
         '$pozn_db', " . ($sarze !== '' ? "'$sarze_db'" : 'NULL') . ",
         '$nazev_db', $expirace_sql)";

if (!mysqli_query($conn, $sql)) {
    die('Chyba při ukládání nabídky: ' . mysqli_error($conn));
}

$new_offer_id = (int)mysqli_insert_id($conn);

$hist = "Zapsán fyzický vzorek z etikety (VZOREK MÁME). Dodavatel: $dodavatel_raw. " . implode(' · ', $bits);
zapis_do_historie($conn, $id_pozadavek, $new_offer_id, 'zalozeni', $hist, '', (string)$id_status);

$off_row = [
    'id' => $new_offer_id,
    'id_pozadavek' => $id_pozadavek,
    'req_id' => $id_pozadavek,
    'id_status' => $id_status,
    'poznamka_cena' => '',
];
nabidka_mark_vzorek_dorazil($conn, $off_row);

include_once('telegram.php');
$sur_nazev = 'Neznámá surovina';
$q_sur = mysqli_query($conn, "SELECT s.nazev FROM pozadavky p JOIN suroviny s ON p.id_surovina = s.id WHERE p.id = $id_pozadavek");
if ($q_sur && ($r_sur = mysqli_fetch_assoc($q_sur))) {
    $sur_nazev = $r_sur['nazev'];
}

$is_dev = (strpos($_SERVER['REQUEST_URI'] ?? '', 'dev-vzorky') !== false);
$base_url = $is_dev ? 'https://docs.lifefood.eu/dev-vzorky' : 'https://docs.lifefood.eu/vzorky';
$link = $base_url . '/index.php?Pozadavek=1&req_id=' . $id_pozadavek;

$esc = function_exists('telegram_escape') ? 'telegram_escape' : 'htmlspecialchars';
$msg = "🧪 <b>NÁKUP: Nadějný vzorek u vývoje (VZOREK MÁME)</b>\n\n";
$msg .= "📌 <b>ID:</b> Požadavek #$id_pozadavek | Nabídka #$new_offer_id\n";
$msg .= '<b>Surovina:</b> ' . $esc($sur_nazev) . "\n";
$msg .= '<b>Dodavatel (etiketa):</b> ' . $esc($dodavatel_raw) . "\n";
$msg .= '<b>Název na obalu:</b> ' . $esc($nazev_etiketa) . "\n";
if ($sarze !== '') {
    $msg .= '<b>Šarže:</b> ' . $esc($sarze) . "\n";
}
$msg .= '<b>Zapsal/a:</b> ' . $esc($user_name) . "\n";
$msg .= "\n<i>Dožeňte cenu / TDS — nabídka je ve větvi VZOREK MÁME.</i>";
$msg .= "\n\n👉 <a href='" . htmlspecialchars($link, ENT_QUOTES, 'UTF-8') . "'>Otevřít v systému</a>";
sendTelegram($msg, 'nakup');

echo 'OK';
