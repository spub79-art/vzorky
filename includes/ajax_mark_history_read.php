<?php
/**
 * Označit vlákno historie jako přečtené.
 * POST: id_pozadavek, id_nabidka (0 = požadavek)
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
include_once __DIR__ . '/historie_cteni_helpers.php';

session_ensure_identity($conn);
$uid = (int)($_SESSION['uid'] ?? 0);
if ($uid <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Chybí identifikace uživatele.']);
    exit;
}

if (!historie_cteni_table_exists($conn)) {
    echo json_encode(['ok' => false, 'error' => 'Chybí migrace migrate_historie_cteni.sql']);
    exit;
}

$rid = (int)($_POST['id_pozadavek'] ?? 0);
$nid = (int)($_POST['id_nabidka'] ?? 0);
if ($rid <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Chybí id_pozadavek.']);
    exit;
}

if (!historie_mark_read($conn, $uid, $rid, $nid)) {
    echo json_encode(['ok' => false, 'error' => 'Uložení selhalo.']);
    exit;
}

echo json_encode(['ok' => true, 'id_pozadavek' => $rid, 'id_nabidka' => $nid]);
