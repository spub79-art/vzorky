<?php
/**
 * DEV-only smoke test relačních bran.
 * Volání: /dev-vzorky/includes/dev_test_brana.php?offer_id=40
 */
header('Content-Type: text/plain; charset=utf-8');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/boardFunctions.php';
require_once __DIR__ . '/nabidka_gates.php';

$is_dev = (defined('IS_DEV') && IS_DEV)
    || (strpos($_SERVER['REQUEST_URI'] ?? '', 'dev-vzorky') !== false);
if (!$is_dev) {
    http_response_code(403);
    echo "FORBIDDEN — jen DEV\n";
    exit;
}

$offer_id = (int)($_GET['offer_id'] ?? 0);
echo "=== nabidka_brana smoke ===\n";
echo "tables_ready=" . (nabidka_brana_tables_ready($conn) ? 'YES' : 'NO') . "\n";
echo "gate_columns=" . (nabidka_gates_has_columns($conn) ? 'YES' : 'NO') . "\n";

$qd = mysqli_query($conn, "SELECT id, kod, nazev, rule_kod FROM nabidka_brana_def ORDER BY poradi");
echo "\n-- def --\n";
while ($qd && ($r = mysqli_fetch_assoc($qd))) {
    echo "#{$r['id']} {$r['kod']} rule=" . ($r['rule_kod'] ?? '-') . " | {$r['nazev']}\n";
}

if ($offer_id <= 0) {
    echo "\nDoplň ?offer_id=NN pro test load/set/clear/reeval\n";
    exit;
}

$q = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
$off = $q ? mysqli_fetch_assoc($q) : null;
if (!$off) {
    echo "Nabídka #$offer_id neexistuje\n";
    exit;
}

echo "\n-- offer #$offer_id status={$off['id_status']} cena={$off['cena_nabidka']} --\n";
$brany = nabidka_brana_load($conn, $offer_id, $off);
foreach ($brany as $k => $v) {
    echo "  $k=" . ($v ? '1' : '0') . "\n";
}

$action = $_GET['action'] ?? '';
if ($action === 'set_cena_ok') {
    $r = nabidka_brana_set($conn, $offer_id, 'cena_ok', ['duvod' => 'dev_test set']);
    echo "\nset cena_ok => " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
if ($action === 'clear_cena_ok') {
    $r = nabidka_brana_clear($conn, $offer_id, 'cena_ok', ['duvod' => 'dev_test clear']);
    echo "\nclear cena_ok => " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}
if ($action === 'reeval') {
    $n = nabidka_brana_reeval($conn, $offer_id, ['duvod' => 'dev_test reeval']);
    echo "\nreeval cleared=$n\n";
}
if ($action === 'reject_demo') {
    // dočasně nastav cenu 0 a zkus set — musí reject
    $cena_bak = $off['cena_nabidka'];
    mysqli_query($conn, "UPDATE pozadavky_nabidky SET cena_nabidka = 0 WHERE id = $offer_id");
    $off0 = $off;
    $off0['cena_nabidka'] = 0;
    $r = nabidka_brana_set($conn, $offer_id, 'cena_ok', ['duvod' => 'dev_test reject_demo']);
    mysqli_query($conn, "UPDATE pozadavky_nabidky SET cena_nabidka = " . (float)$cena_bak . " WHERE id = $offer_id");
    echo "\nreject_demo (cena=0) => " . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
    echo "(cena restored to $cena_bak)\n";
}

if ($action !== '') {
    echo "\n-- after --\n";
    $brany2 = nabidka_brana_load($conn, $offer_id);
    foreach ($brany2 as $k => $v) {
        echo "  $k=" . ($v ? '1' : '0') . "\n";
    }
}

$ql = mysqli_query($conn, "SELECT l.id, d.kod, l.akce, l.duvod, l.created_at
    FROM nabidka_brana_log l
    JOIN nabidka_brana_def d ON d.id = l.id_brana
    WHERE l.id_nabidka = $offer_id
    ORDER BY l.id DESC LIMIT 8");
echo "\n-- log (last 8) --\n";
while ($ql && ($r = mysqli_fetch_assoc($ql))) {
    echo "#{$r['id']} {$r['created_at']} {$r['akce']} {$r['kod']} | {$r['duvod']}\n";
}
