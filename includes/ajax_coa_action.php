<?php
/**
 * Akce fronty COA: approve | doplnit
 * approve → coa_schvaleno=1 (status beze změny)
 * doplnit → urgentní historie + TG nákup (status beze změny)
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
include_once __DIR__ . '/kvalita_fronta_helpers.php';
include_once __DIR__ . '/telegram.php';

session_ensure_identity($conn);
$perms = loadSessionPermissions();
$is_adm = !empty($perms['is_adm']);
$is_quality = !empty($_SESSION['kvalita']) && (int)$_SESSION['kvalita'] === 1;

if (!$is_adm && !$is_quality) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Jen kvalita / admin.']);
    exit;
}

if (!coa_has_columns($conn)) {
    echo json_encode(['ok' => false, 'error' => 'Chybí migrace migrate_coa_checklist.sql']);
    exit;
}

$id = (int)($_POST['id'] ?? 0);
$action = strtolower(trim((string)($_POST['action'] ?? '')));
if ($id <= 0 || !in_array($action, ['approve', 'doplnit'], true)) {
    echo json_encode(['ok' => false, 'error' => 'Neplatná data.']);
    exit;
}

$q = mysqli_query($conn, "
    SELECT pn.*, p.id AS id_pozadavek, s.nazev AS surovina_nazev, d.nazev AS dodavatel_nazev
    FROM pozadavky_nabidky pn
    JOIN pozadavky p ON pn.id_pozadavek = p.id
    JOIN suroviny s ON p.id_surovina = s.id
    LEFT JOIN dodavatele d ON pn.id_dodavatel = d.id
    WHERE pn.id = $id
    LIMIT 1
");
$off = $q ? mysqli_fetch_assoc($q) : null;
if (!$off) {
    echo json_encode(['ok' => false, 'error' => 'Nabídka nenalezena.']);
    exit;
}

$rid = (int)$off['id_pozadavek'];
$sur = $off['surovina_nazev'] ?? '—';
$dod = $off['dodavatel_nazev'] ?? '—';

if ($action === 'approve') {
    $steps = coa_checklist_steps([
        'bio' => 0, 'vegan' => 0, 'bezlepek' => 0, 'kosher' => 0, 'halal' => 0,
    ]);
    // Progress dle uloženého checklistu — plný check na FE; backend jen flag
    $state = kvalita_parse_checklist($off['coa_checklist'] ?? '');
    // Načíst certy požadavku pro korektní steps
    $qr = mysqli_query($conn, "SELECT bio, vegan, bezlepek, kosher, halal FROM pozadavky WHERE id = $rid LIMIT 1");
    $req = $qr ? mysqli_fetch_assoc($qr) : [];
    $steps = coa_checklist_steps($req ?: []);
    $prog = kvalita_checklist_progress($steps, $state);
    if (!$prog['all_required']) {
        echo json_encode(['ok' => false, 'error' => 'Nejdřív odboukej všechny body checklistu COA.']);
        exit;
    }

    mysqli_query($conn, "UPDATE pozadavky_nabidky SET coa_schvaleno = 1, updated_at = NOW() WHERE id = $id");
    zapis_do_historie($conn, $rid, $id, 'status', 'Systémová akce: COA OK (šarže / rozbor schválen kvalitou)', '0', '1');
    @file_put_contents(__DIR__ . '/last_change.txt', time());
    @file_put_contents('last_change.txt', time());
    echo json_encode(['ok' => true, 'action' => 'approve']);
    exit;
}

// doplnit
$note = trim((string)($_POST['poznamka'] ?? ''));
if ($note === '') {
    echo json_encode(['ok' => false, 'error' => 'Zadejte důvod doplnění COA.']);
    exit;
}
$text = 'COA — doplnit: ' . $note;
zapis_do_historie($conn, $rid, $id, 'komentar_urgentni', $text);

$kdo = is_array($_SESSION['username'] ?? null)
    ? ($_SESSION['username'][0] ?? 'Kvalita')
    : (string)($_SESSION['username'] ?? 'Kvalita');
$link = '';
if (function_exists('digest_base_url')) {
    $link = "\n" . digest_base_url() . '/index.php?Pozadavek=1';
}
$msg = "⚠️ <b>COA — kvalita žádá doplnění</b>\n"
    . "<b>Surovina:</b> $sur\n"
    . "<b>Dodavatel:</b> $dod\n"
    . "<b>Důvod:</b> " . htmlspecialchars($note) . "\n"
    . "<b>Od:</b> $kdo";
if (function_exists('sendTelegram')) {
    @sendTelegram($msg . $link, 'nakup');
}

@file_put_contents(__DIR__ . '/last_change.txt', time());
@file_put_contents('last_change.txt', time());
echo json_encode(['ok' => true, 'action' => 'doplnit']);
