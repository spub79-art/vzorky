<?php
/**
 * Nastavení / zrušení předpokládaného doručení vzorku u požadavku.
 * POST: id, datum (YYYY-MM-DD nebo prázdné = smazat)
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

$chk = @mysqli_query($conn, "SHOW COLUMNS FROM pozadavky LIKE 'predpokladane_doruceni'");
if (!$chk || mysqli_num_rows($chk) === 0) {
    echo json_encode(['ok' => false, 'error' => 'Chybí migrace migrate_predpokladane_doruceni.sql']);
    exit;
}

$id = (int)($_POST['id'] ?? 0);
$raw = trim((string)($_POST['datum'] ?? ''));
if ($id <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Chybí ID.']);
    exit;
}

if ($raw === '') {
    $ok = mysqli_query($conn, "UPDATE pozadavky SET predpokladane_doruceni = NULL WHERE id = $id");
    if ($ok) {
        zapis_do_historie($conn, $id, 0, 'komentar', 'Zrušen termín předpokládaného doručení vzorku.');
    }
} else {
    $ts = strtotime($raw);
    if (!$ts) {
        echo json_encode(['ok' => false, 'error' => 'Neplatné datum.']);
        exit;
    }
    $d = date('Y-m-d', $ts);
    $ok = mysqli_query($conn, "UPDATE pozadavky SET predpokladane_doruceni = '$d' WHERE id = $id");
    if ($ok) {
        zapis_do_historie($conn, $id, 0, 'komentar', 'Předpokládané doručení vzorku: ' . date('j.n.Y', $ts));
    }
}

if (empty($ok)) {
    echo json_encode(['ok' => false, 'error' => 'Uložení selhalo.']);
    exit;
}

@file_put_contents(__DIR__ . '/../last_change.txt', time());
echo json_encode(['ok' => true, 'id' => $id, 'datum' => $raw === '' ? null : date('Y-m-d', strtotime($raw))]);
