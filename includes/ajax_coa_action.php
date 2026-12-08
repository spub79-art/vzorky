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
include_once __DIR__ . '/nabidka_gates.php';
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
if ($id <= 0 || !in_array($action, ['approve', 'approve_vyhrady', 'doplnit'], true)) {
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

if ($action === 'approve' || $action === 'approve_vyhrady') {
    $state = kvalita_parse_checklist($off['coa_checklist'] ?? '');
    $qr = mysqli_query($conn, "SELECT bio, vegan, bezlepek, kosher, halal FROM pozadavky WHERE id = $rid LIMIT 1");
    $req = $qr ? mysqli_fetch_assoc($qr) : [];
    $steps = coa_checklist_steps($req ?: []);
    $prog = kvalita_checklist_progress($steps, $state);

    $vyhrady_text = '';
    if ($action === 'approve_vyhrady') {
        $items = json_decode((string)($_POST['coa_vyhrady_json'] ?? ''), true);
        if (!is_array($items) || empty($items)) {
            echo json_encode(['ok' => false, 'error' => 'Chybí důvody výhrad.']);
            exit;
        }
        $parts = [];
        foreach ($items as $it) {
            $sid = preg_replace('/[^a-z0-9_]/', '', (string)($it['id'] ?? ''));
            $note = trim((string)($it['note'] ?? ''));
            $label = trim((string)($it['label'] ?? $sid));
            if ($note === '') {
                echo json_encode(['ok' => false, 'error' => 'Ke každé výhradě doplňte důvod.']);
                exit;
            }
            if ($sid !== '' && $sid !== 'obecne') {
                $state[$sid] = 'vyhrada';
            }
            $parts[] = ($label !== '' ? $label : $sid) . ': ' . $note;
        }
        $vyhrady_text = implode('; ', $parts);
        $json = mysqli_real_escape_string($conn, json_encode($state, JSON_UNESCAPED_UNICODE));
        mysqli_query($conn, "UPDATE pozadavky_nabidky SET coa_checklist = '$json' WHERE id = $id");
    } elseif (empty($prog['all_clean'])) {
        echo json_encode(['ok' => false, 'error' => 'Nejdřív odboukej všechny body checklistu COA.']);
        exit;
    }

    $set_extra = '';
    if (function_exists('coa_has_vyhrady_column') && coa_has_vyhrady_column($conn)) {
        if ($vyhrady_text !== '') {
            $esc = mysqli_real_escape_string($conn, mb_substr($vyhrady_text, 0, 2000));
            $set_extra = ", coa_vyhrady_text = '$esc'";
        } else {
            $set_extra = ', coa_vyhrady_text = NULL';
        }
    }

    mysqli_query($conn, "UPDATE pozadavky_nabidky SET coa_schvaleno = 1, updated_at = NOW()$set_extra WHERE id = $id");
    if (function_exists('nabidka_brana_set') && nabidka_brana_tables_ready($conn)) {
        nabidka_brana_set($conn, $id, 'coa_ok', [
            'id_user' => $_SESSION['uid'] ?? null,
            'duvod' => $vyhrady_text !== '' ? 'COA OK s výhradami' : 'COA OK',
        ]);
    }
    $hist = $vyhrady_text !== ''
        ? ('Systémová akce: COA OK s výhradami: ' . $vyhrady_text)
        : 'Systémová akce: COA OK (šarže / rozbor schválen kvalitou)';
    zapis_do_historie($conn, $rid, $id, 'status', $hist, '0', '1');
    @file_put_contents(__DIR__ . '/last_change.txt', time());
    @file_put_contents('last_change.txt', time());
    echo json_encode(['ok' => true, 'action' => $action]);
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
