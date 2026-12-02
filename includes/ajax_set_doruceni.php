<?php
/**
 * Nastavení / zrušení předpokládaného doručení vzorku u nabídky.
 * POST: id (id nabídky), datum (YYYY-MM-DD nebo prázdné = smazat)
 */
session_start();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['username'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Nepovolený přístup.']);
    exit;
}

include_once __DIR__ . '/db_connect.php';
include_once __DIR__ . '/permissions.php';
include_once __DIR__ . '/boardFunctions.php';

session_ensure_identity($conn);
$perms = loadSessionPermissions();
$can = !empty($perms['is_adm']) || !empty($perms['can_nakup']) || !empty($perms['is_vyvoj']);
if (!$can) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Nemáte oprávnění.']);
    exit;
}

$chk = @mysqli_query($conn, "SHOW COLUMNS FROM pozadavky_nabidky LIKE 'predpokladane_doruceni'");
if (!$chk || mysqli_num_rows($chk) === 0) {
    echo json_encode(['ok' => false, 'error' => 'Chybí migrace migrate_doruceni_na_nabidku.sql']);
    exit;
}

$id = (int)($_POST['id'] ?? 0);
$raw = trim((string)($_POST['datum'] ?? ''));
if ($id <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Chybí ID nabídky.']);
    exit;
}

$res = mysqli_query($conn, "SELECT id, id_pozadavek FROM pozadavky_nabidky WHERE id = $id LIMIT 1");
$row = $res ? mysqli_fetch_assoc($res) : null;
if (!$row) {
    echo json_encode(['ok' => false, 'error' => 'Nabídka neexistuje.']);
    exit;
}
$req_id = (int)$row['id_pozadavek'];

if ($raw === '') {
    $ok = mysqli_query($conn, "UPDATE pozadavky_nabidky SET predpokladane_doruceni = NULL WHERE id = $id");
    if ($ok) {
        zapis_do_historie($conn, $req_id, $id, 'komentar', 'Zrušen termín předpokládaného doručení vzorku.');
    }
} else {
    $ts = strtotime($raw);
    if (!$ts) {
        echo json_encode(['ok' => false, 'error' => 'Neplatné datum.']);
        exit;
    }
    $d = date('Y-m-d', $ts);
    $ok = mysqli_query($conn, "UPDATE pozadavky_nabidky SET predpokladane_doruceni = '$d' WHERE id = $id");
    if ($ok) {
        zapis_do_historie($conn, $req_id, $id, 'komentar', 'Předpokládané doručení vzorku: ' . date('j.n.Y', $ts));
    }
}

if (empty($ok)) {
    echo json_encode(['ok' => false, 'error' => 'Uložení selhalo.']);
    exit;
}

@file_put_contents(__DIR__ . '/../last_change.txt', time());
echo json_encode(['ok' => true, 'id' => $id, 'datum' => $raw === '' ? null : date('Y-m-d', strtotime($raw))]);
