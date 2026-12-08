<?php
/**
 * Binární brány nabídky — fakta oddělená od monolitického id_status.
 *
 * Vrstva A: odvození z id_status + existujících sloupců.
 * Vrstva B: pokud existují gate_* sloupce, mají prioritu; id_status = odvozený cache.
 */

if (!defined('STATUS_NABIDKA_BEZ_CENY')) {
    include_once __DIR__ . '/boardFunctions.php';
}

/** Má tabulka nabídek fyzické gate_ sloupce? */
function nabidka_gates_has_columns($conn) {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (!$conn || !function_exists('pf_has_column')) {
        include_once __DIR__ . '/portfolio_helpers.php';
    }
    if (!$conn || !function_exists('pf_has_column')) {
        return $cache = false;
    }
    return $cache = pf_has_column($conn, 'pozadavky_nabidky', 'gate_cena_ok');
}

/**
 * SQL fragment pro SELECT (kompatibilní i bez migrace).
 */
function nabidka_gates_sql_select($conn) {
    if (nabidka_gates_has_columns($conn)) {
        return 'pn.gate_cena_ok, pn.gate_tds_ok, pn.gate_nutri_ok, pn.gate_objednano, pn.gate_test1_ok,';
    }
    return 'NULL AS gate_cena_ok, NULL AS gate_tds_ok, NULL AS gate_nutri_ok, NULL AS gate_objednano, NULL AS gate_test1_ok,';
}

/**
 * Odvození bran z řádku nabídky.
 *
 * @return array{
 *   has_price:bool,cena_ok:bool,has_tds:bool,tds_ok:bool,nutri_ok:bool,
 *   objednano:bool,vzorek_dorazil:bool,coa_ok:bool,test1_ok:bool,test2_ok:bool,
 *   led:bool,ko:bool,vzorek_mame:bool,bez_ceny:bool
 * }
 */
function nabidka_gates_from_row(array $off) {
    $st = (int)($off['id_status'] ?? 0);
    $cena = (float)($off['cena_nabidka'] ?? 0);
    list($has_spec, $has_lab) = function_exists('nabidka_parse_files')
        ? nabidka_parse_files($off['seznam_souboru'] ?? '')
        : [false, false];
    if (!function_exists('nabidka_parse_files')) {
        $has_spec = $has_lab = false;
        foreach (explode('^', (string)($off['seznam_souboru'] ?? '')) as $f) {
            if ($f === '') continue;
            $pts = explode('~', $f);
            if (($pts[1] ?? '') === 'spec') $has_spec = true;
            if (($pts[1] ?? '') === 'lab') $has_lab = true;
        }
    }

    $ko = function_exists('nabidkaJeZamitnuta') ? nabidkaJeZamitnuta($st) : in_array($st, [5, 7], true);
    $led = function_exists('nabidkaJeOdlozena') ? nabidkaJeOdlozena($st) : ($st === 15);
    $rank = function_exists('nabidka_workflow_status_rank') ? nabidka_workflow_status_rank($st) : 0;

    $vzorek_dorazil = false;
    if (function_exists('nabidkaMaVzorekDorazeny')) {
        $vzorek_dorazil = nabidkaMaVzorekDorazeny($off);
    } else {
        $d = $off['vzorek_dorazil'] ?? null;
        $vzorek_dorazil = ($d !== null && $d !== '' && $d !== '0000-00-00');
    }

    $coa_ok = true;
    if (array_key_exists('coa_schvaleno', $off)) {
        $coa_ok = !empty($off['coa_schvaleno']) || !$has_lab;
    }

    $is_waiting_price = in_array($st, [STATUS_NABIDKA_BEZ_CENY, STATUS_VZOREK_MA], true);
    $derived = [
        'has_price' => (!$is_waiting_price && $cena > 0),
        'cena_ok' => !$ko && !$led && !$is_waiting_price && $st !== 2 && $rank >= 30,
        'has_tds' => $has_spec,
        'tds_ok' => !$ko && !$led && $rank >= 50,
        'nutri_ok' => !$ko && !$led && $rank >= 60,
        'objednano' => !$ko && !$led && $rank >= 70,
        'vzorek_dorazil' => $vzorek_dorazil,
        'coa_ok' => $coa_ok,
        'test1_ok' => ($st === STATUS_TEST1_OK) || ($st === 6),
        'test2_ok' => ($st === 6),
        'led' => $led,
        'ko' => $ko,
        'vzorek_mame' => ($st === STATUS_VZOREK_MA),
        'bez_ceny' => ($st === STATUS_NABIDKA_BEZ_CENY),
    ];
    if ($st === 2 && $cena > 0) {
        $derived['has_price'] = true;
        $derived['cena_ok'] = false;
    }

    // Vrstva B: fyzické sloupce mají prioritu (NULL = neznámé → nechat derived)
    foreach (['cena_ok' => 'gate_cena_ok', 'tds_ok' => 'gate_tds_ok', 'nutri_ok' => 'gate_nutri_ok',
              'objednano' => 'gate_objednano', 'test1_ok' => 'gate_test1_ok'] as $gate => $col) {
        if (array_key_exists($col, $off) && $off[$col] !== null && $off[$col] !== '') {
            $derived[$gate] = ((int)$off[$col] === 1);
        }
    }

    return $derived;
}

/**
 * Oprávnění akce vůči branám (ne výčtu status ID).
 *
 * @param string $action edit_price|order|…
 */
function nabidka_can(array $off, $action, array $perms = []) {
    $g = nabidka_gates_from_row($off);
    $can_nakup = !empty($perms['can_nakup']) || (function_exists('userCanNakup') && userCanNakup());

    switch ($action) {
        case 'edit_price':
            if (!$can_nakup) {
                return false;
            }
            if ($g['ko'] || $g['led'] || $g['test2_ok']) {
                return false;
            }
            // Po finálním TEST 2 OK ne; jinak nákup smí opravit cenu (vrátí se na CENA OK)
            return true;

        case 'dohnat_vzorek_mame':
            return $can_nakup && $g['vzorek_mame'] && !$g['ko'] && !$g['led'];

        default:
            return false;
    }
}

/**
 * Odvození id_status cache z bran (kompatibilní s fázemi / číselníkem).
 */
function nabidka_status_from_gates(array $g) {
    if (!empty($g['ko'])) {
        return 5;
    }
    if (!empty($g['led'])) {
        return STATUS_NABIDKA_ODLOZENO;
    }
    if (!empty($g['test2_ok'])) {
        return 6;
    }
    if (!empty($g['test1_ok'])) {
        return STATUS_TEST1_OK;
    }
    if (!empty($g['vzorek_mame']) && empty($g['has_price'])) {
        return STATUS_VZOREK_MA;
    }
    if (!empty($g['bez_ceny']) && empty($g['has_price'])) {
        return STATUS_NABIDKA_BEZ_CENY;
    }
    if (!empty($g['objednano']) && !empty($g['vzorek_dorazil'])) {
        return 10; // Dorazilo / test
    }
    if (!empty($g['objednano'])) {
        return 11;
    }
    if (!empty($g['nutri_ok'])) {
        return 8;
    }
    if (!empty($g['tds_ok'])) {
        return 13;
    }
    if (!empty($g['has_tds']) && !empty($g['cena_ok'])) {
        return 12; // u kvality / nebo 3 s TDS
    }
    if (!empty($g['cena_ok'])) {
        return 3;
    }
    if (!empty($g['has_price'])) {
        return 2;
    }
    if (!empty($g['vzorek_mame'])) {
        return STATUS_VZOREK_MA;
    }
    return STATUS_NABIDKA_BEZ_CENY;
}

/**
 * Po úpravě ceny: shodit jen cena_ok; zachovat tds/nutri/objednano brány.
 * Vrací nový id_status (cache) a SQL fragmenty pro gate_*.
 *
 * @return array{new_status:int,gate_sql:string,gates:array}
 */
function nabidka_gates_after_price_edit(array $off, $cena, $bez_ceny = false) {
    $g = nabidka_gates_from_row($off);
    $cena = (float)$cena;

    if ($bez_ceny || $cena <= 0) {
        $g['has_price'] = false;
        $g['cena_ok'] = false;
        $g['bez_ceny'] = true;
        $g['vzorek_mame'] = false;
        $new_status = STATUS_NABIDKA_BEZ_CENY;
    } else {
        $g['has_price'] = true;
        $g['cena_ok'] = false; // musí znovu CENA OK
        $g['bez_ceny'] = false;
        $g['vzorek_mame'] = false;
        // Zachovat tds_ok, nutri_ok, objednano, test1 — status cache ale čeká na CENA OK → 2
        $new_status = 2;
    }

    $gate_sql = '';
    // Volající doplní SET pokud has columns
    return [
        'new_status' => $new_status,
        'gates' => $g,
        'gate_sets' => [
            'gate_cena_ok' => 0,
            // ostatní neměnit
        ],
    ];
}

/**
 * SQL SET pro gate sloupce při price edit (jen gate_cena_ok = 0).
 */
function nabidka_gates_price_edit_sql($conn) {
    if (!nabidka_gates_has_columns($conn)) {
        return '';
    }
    return ', gate_cena_ok = 0';
}

/**
 * Dual-write: nastav bránu + přepočti id_status z aktuálního řádku po změně.
 * Volá se po workflow akcích.
 */
function nabidka_gates_set($conn, $offer_id, array $sets, array $row_hint = []) {
    $offer_id = (int)$offer_id;
    if ($offer_id <= 0 || !nabidka_gates_has_columns($conn)) {
        return false;
    }

    $allowed = ['gate_cena_ok', 'gate_tds_ok', 'gate_nutri_ok', 'gate_objednano', 'gate_test1_ok'];
    $parts = [];
    foreach ($sets as $col => $val) {
        if (!in_array($col, $allowed, true)) {
            continue;
        }
        $parts[] = $col . ' = ' . ((int)$val ? 1 : 0);
    }
    if (empty($parts)) {
        return false;
    }

    $ok = mysqli_query($conn, 'UPDATE pozadavky_nabidky SET ' . implode(', ', $parts) . " WHERE id = $offer_id");
    if (!$ok) {
        return false;
    }

    // Načíst řádek a přepočítat status cache (pokud caller chce)
    if (!empty($row_hint['recompute_status'])) {
        $q = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
        $row = $q ? mysqli_fetch_assoc($q) : null;
        if ($row) {
            $g = nabidka_gates_from_row($row);
            // Po nastavení bran z hintu přepsat
            foreach ($sets as $col => $val) {
                $map = [
                    'gate_cena_ok' => 'cena_ok',
                    'gate_tds_ok' => 'tds_ok',
                    'gate_nutri_ok' => 'nutri_ok',
                    'gate_objednano' => 'objednano',
                    'gate_test1_ok' => 'test1_ok',
                ];
                if (isset($map[$col])) {
                    $g[$map[$col]] = ((int)$val === 1);
                }
            }
            $st = (int)nabidka_status_from_gates($g);
            // Nevpisovat KO/led přes recompute omylem
            if (!nabidkaJeZamitnuta($st) && !nabidkaJeOdlozena($st)) {
                mysqli_query($conn, "UPDATE pozadavky_nabidky SET id_status = $st WHERE id = $offer_id");
            }
        }
    }
    return true;
}

/**
 * Synchronizace bran ze statusu po workflow kroku (dual-write).
 */
function nabidka_gates_sync_from_status($conn, $offer_id, $new_status) {
    if (!nabidka_gates_has_columns($conn)) {
        return false;
    }
    $offer_id = (int)$offer_id;
    $st = (int)$new_status;
    $rank = nabidka_workflow_status_rank($st);

    $sets = [
        'gate_cena_ok' => ($st !== 2 && $st !== STATUS_NABIDKA_BEZ_CENY && $st !== STATUS_VZOREK_MA && $rank >= 30) ? 1 : 0,
        'gate_tds_ok' => ($rank >= 50) ? 1 : 0,
        'gate_nutri_ok' => ($rank >= 60) ? 1 : 0,
        'gate_objednano' => ($rank >= 70) ? 1 : 0,
        'gate_test1_ok' => ($st === STATUS_TEST1_OK || $rank >= 90) ? 1 : 0,
    ];
    // Monotónní: necháme OR s existujícími (nesnižovat tds/nutri při sync ze statusu 3 po CENA OK)
    $q = mysqli_query($conn, "SELECT gate_cena_ok, gate_tds_ok, gate_nutri_ok, gate_objednano, gate_test1_ok
                              FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
    $cur = $q ? mysqli_fetch_assoc($q) : null;
    if ($cur) {
        foreach ($sets as $col => $val) {
            // Při CENA OK (3) z ceny: nastavit cena_ok=1, ale NESNÍŽIT vyšší brány
            if ($col === 'gate_cena_ok') {
                continue; // explicit níže
            }
            if ((int)($cur[$col] ?? 0) === 1) {
                $sets[$col] = 1;
            }
        }
    }

    if ($st === 2 || $st === STATUS_NABIDKA_BEZ_CENY || $st === STATUS_VZOREK_MA) {
        $sets['gate_cena_ok'] = 0;
    } elseif ($rank >= 30) {
        $sets['gate_cena_ok'] = 1;
    }

    $parts = [];
    foreach ($sets as $col => $val) {
        $parts[] = "$col = " . (int)$val;
    }
    return mysqli_query($conn, 'UPDATE pozadavky_nabidky SET ' . implode(', ', $parts) . " WHERE id = $offer_id");
}
