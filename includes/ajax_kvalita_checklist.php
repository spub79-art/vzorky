<?php
/**
 * Uložení / načtení checklistu fronty kvality (TDS) nebo COA.
 * POST/GET: id, step, val, kind=tds|coa
 */
session_start();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['username'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Nepovolený přístup.']);
    exit;
}

include_once(__DIR__ . '/db_connect.php');
include_once(__DIR__ . '/permissions.php');
include_once(__DIR__ . '/kvalita_fronta_helpers.php');

$perms = loadSessionPermissions();
$is_adm = !empty($perms['is_adm']);
$is_quality = !empty($_SESSION['kvalita']) && (int)$_SESSION['kvalita'] === 1;

if (!$is_adm && !$is_quality) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Jen kvalita / admin.']);
    exit;
}

$kind = strtolower(trim((string)($_POST['kind'] ?? $_GET['kind'] ?? 'tds')));
if ($kind !== 'coa') {
    $kind = 'tds';
}

$col = $kind === 'coa' ? 'coa_checklist' : 'kvalita_checklist';
if ($kind === 'coa') {
    if (!coa_has_columns($conn)) {
        echo json_encode(['ok' => false, 'error' => 'Chybí migrace migrate_coa_checklist.sql']);
        exit;
    }
} elseif (!kvalita_has_checklist_column($conn)) {
    echo json_encode(['ok' => false, 'error' => 'Chybí migrace migrate_kvalita_checklist.sql']);
    exit;
}

$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
if ($id <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Chybí ID nabídky.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $r = mysqli_query($conn, "SELECT `$col` AS cl FROM pozadavky_nabidky WHERE id = $id LIMIT 1");
    $row = $r ? mysqli_fetch_assoc($r) : null;
    echo json_encode([
        'ok' => true,
        'kind' => $kind,
        'state' => kvalita_parse_checklist($row['cl'] ?? ''),
    ]);
    exit;
}

$step = preg_replace('/[^a-z0-9_]/', '', (string)($_POST['step'] ?? ''));
$raw_val = strtolower(trim((string)($_POST['val'] ?? '0')));
if ($step === '') {
    echo json_encode(['ok' => false, 'error' => 'Chybí krok.']);
    exit;
}

// Checklist UI je binární; „vyhrada“ se nastaví až při schválení s výhradami.
$mode = ($raw_val === '1' || $raw_val === 'ok' || $raw_val === 'true') ? 'ok' : '';

$r = mysqli_query($conn, "SELECT id, `$col` AS cl FROM pozadavky_nabidky WHERE id = $id LIMIT 1");
$row = $r ? mysqli_fetch_assoc($r) : null;
if (!$row) {
    echo json_encode(['ok' => false, 'error' => 'Nabídka nenalezena.']);
    exit;
}

$state = kvalita_parse_checklist($row['cl'] ?? '');
if ($mode === 'vyhrada') {
    $state[$step] = 'vyhrada';
} elseif ($mode === 'ok') {
    $state[$step] = 1;
} else {
    unset($state[$step]);
}

$json = mysqli_real_escape_string($conn, json_encode($state, JSON_UNESCAPED_UNICODE));
$ok = mysqli_query($conn, "UPDATE pozadavky_nabidky SET `$col` = '$json', updated_at = NOW() WHERE id = $id");
if (!$ok) {
    echo json_encode(['ok' => false, 'error' => 'Uložení selhalo.']);
    exit;
}

@file_put_contents(__DIR__ . '/../last_change.txt', time());

echo json_encode(['ok' => true, 'kind' => $kind, 'state' => $state]);
