<?php
/**
 * Překlasifikace typu přílohy nabídky (spec/lab/other).
 * Soubor zůstane; badge „chybí TDS/COA“ se obnoví podle nového stavu.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include_once __DIR__ . '/db_connect.php';
include_once __DIR__ . '/permissions.php';
include_once __DIR__ . '/boardFunctions.php';
include_once __DIR__ . '/offer_files_ui.php';

header('Content-Type: application/json; charset=utf-8');

session_ensure_identity($conn);

if (!userCanReclassifyOfferFiles()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Nemáte oprávnění měnit typ dokumentu.']);
    exit;
}

$id_nabidka = (int)($_POST['id'] ?? 0);
$token = trim((string)($_POST['token'] ?? '')); // filename~oldType
$new_type = strtolower(trim((string)($_POST['type'] ?? '')));

if ($id_nabidka <= 0 || $token === '' || !in_array($new_type, ['spec', 'lab', 'other'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Neplatná data.']);
    exit;
}

if (strpos($token, '~') === false) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Neplatný token souboru.']);
    exit;
}

$parts = explode('~', $token, 2);
$fname = $parts[0];
$old_type = strtolower(trim($parts[1] ?? 'other'));
if ($old_type !== 'spec' && $old_type !== 'lab') {
    $old_type = 'other';
}
if ($fname === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Chybí název souboru.']);
    exit;
}
if ($old_type === $new_type) {
    echo json_encode(['ok' => true, 'noop' => true]);
    exit;
}

$q = mysqli_query($conn, "
    SELECT pn.id, pn.id_pozadavek, pn.seznam_souboru, pn.link_dokumentace,
           s.nazev AS surovina_nazev, d.nazev AS dodavatel_nazev
    FROM pozadavky_nabidky pn
    JOIN pozadavky p ON pn.id_pozadavek = p.id
    JOIN suroviny s ON p.id_surovina = s.id
    LEFT JOIN dodavatele d ON pn.id_dodavatel = d.id
    WHERE pn.id = $id_nabidka
    LIMIT 1
");
$off = $q ? mysqli_fetch_assoc($q) : null;
if (!$off) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Nabídka nenalezena.']);
    exit;
}

$files = nabidka_parse_files_list($off['seznam_souboru'] ?? '');
$found = false;
$new_list = [];
foreach ($files as $f) {
    if (!$found && $f['name'] === $fname && $f['type'] === $old_type) {
        $f['type'] = $new_type;
        $f['token'] = $fname . '~' . $new_type;
        $found = true;
    }
    $new_list[] = $f['name'] . '~' . $f['type'];
}

if (!$found) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Soubor v nabídce nenalezen (možná už byl přesunut).']);
    exit;
}

$new_str = implode('^', $new_list);
$new_sql = mysqli_real_escape_string($conn, $new_str);
mysqli_query($conn, "UPDATE pozadavky_nabidky SET seznam_souboru = '$new_sql' WHERE id = $id_nabidka");

$labels = [
    'spec' => 'TDS',
    'lab' => 'COA',
    'other' => 'Ostatní',
];
$old_l = $labels[$old_type] ?? $old_type;
$new_l = $labels[$new_type] ?? $new_type;
$msg = "Překlasifikováno: $fname ($old_l → $new_l)";
if ($old_type === 'spec' || $old_type === 'lab') {
    $msg .= ' — chybí správný ' . $labels[$old_type] . ', nákup má dodat.';
}
zapis_do_historie($conn, (int)$off['id_pozadavek'], $id_nabidka, 'soubor', $msg, $old_type, $new_type);

// Po překlasifikaci na TDS ve stavu CENA OK → fronta kvality
if ($new_type === 'spec' && function_exists('nabidka_auto_predani_kvalite_po_tds')) {
    nabidka_auto_predani_kvalite_po_tds($conn, $id_nabidka);
}

@file_put_contents(__DIR__ . '/last_change.txt', time());
@file_put_contents('last_change.txt', time());

$off['seznam_souboru'] = $new_str;
[$has_spec, $has_lab] = nabidka_parse_file_flags($new_str);

ob_start();
nabidka_render_files_tiles($off, [
    'context' => (!empty($_POST['context']) && $_POST['context'] === 'fronta') ? 'fronta' : 'detail',
    'can_reclassify' => true,
    'surovina_nazev' => $off['surovina_nazev'] ?? '',
    'show_missing' => true,
]);
$html = ob_get_clean();

echo json_encode([
    'ok' => true,
    'has_spec' => $has_spec,
    'has_lab' => $has_lab,
    'seznam_souboru' => $new_str,
    'html' => $html,
    'message' => $msg,
]);
