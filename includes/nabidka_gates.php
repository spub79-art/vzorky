<?php
/**
 * Binární brány nabídky — fakta oddělená od monolitického id_status.
 *
 * Vrstva A: odvození z id_status + existujících sloupců.
 * Vrstva B: dočasné gate_* sloupce (priorita nad A).
 * Vrstva C: číselník nabidka_brana_def + vazba nabidka_brana + log (cíl).
 * id_status = odvozený cache.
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

    // Vrstva C: přednačtené kódy z vazby ($off['_brany'] = ['cena_ok' => true, ...])
    if (!empty($off['_brany']) && is_array($off['_brany'])) {
        foreach (['cena_ok', 'tds_ok', 'nutri_ok', 'objednano', 'vzorek_dorazil', 'coa_ok', 'test1_ok', 'test2_ok'] as $gate) {
            if (array_key_exists($gate, $off['_brany'])) {
                $derived[$gate] = !empty($off['_brany'][$gate]);
            }
        }
    }

    return $derived;
}

/** Výchozí mapa kódů bran (vše false). */
function nabidka_brana_empty_map() {
    return [
        'cena_ok' => false,
        'tds_ok' => false,
        'nutri_ok' => false,
        'objednano' => false,
        'vzorek_dorazil' => false,
        'coa_ok' => false,
        'test1_ok' => false,
        'test2_ok' => false,
    ];
}

/** gate_* sloupec pro dual-write (jen existující dočasné). */
function nabidka_brana_gate_col($kod) {
    static $map = [
        'cena_ok' => 'gate_cena_ok',
        'tds_ok' => 'gate_tds_ok',
        'nutri_ok' => 'gate_nutri_ok',
        'objednano' => 'gate_objednano',
        'test1_ok' => 'gate_test1_ok',
    ];
    return $map[$kod] ?? null;
}

/** Existují relační tabulky bran? */
function nabidka_brana_tables_ready($conn) {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (!$conn) {
        return $cache = false;
    }
    if (!function_exists('pf_has_table')) {
        include_once __DIR__ . '/portfolio_helpers.php';
    }
    if (!function_exists('pf_has_table')) {
        $q = @mysqli_query($conn, "SHOW TABLES LIKE 'nabidka_brana_def'");
        return $cache = ($q && mysqli_num_rows($q) > 0);
    }
    return $cache = pf_has_table($conn, 'nabidka_brana_def');
}

/**
 * Načti platné kódy bran nabídky (vazba AND podmínky z def).
 * @return array<string,bool>
 */
function nabidka_brana_load($conn, $offer_id, array $off = []) {
    $out = nabidka_brana_empty_map();
    $offer_id = (int)$offer_id;
    if ($offer_id <= 0 || !nabidka_brana_tables_ready($conn)) {
        return $out;
    }
    $sql = "SELECT d.kod, d.rule_kod
            FROM nabidka_brana b
            JOIN nabidka_brana_def d ON d.id = b.id_brana AND d.aktivni = 1
            WHERE b.id_nabidka = $offer_id";
    $q = mysqli_query($conn, $sql);
    if (!$q) {
        return $out;
    }
    if (empty($off)) {
        $qr = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
        $off = $qr ? (mysqli_fetch_assoc($qr) ?: []) : [];
    }
    while ($row = mysqli_fetch_assoc($q)) {
        $kod = (string)$row['kod'];
        if (!array_key_exists($kod, $out)) {
            $out[$kod] = false;
        }
        if (nabidka_brana_rule_ok($row['rule_kod'] ?? null, $off)) {
            $out[$kod] = true;
        }
        // Vazba existuje, ale pravidlo nesedí → brána neplatí (řádek necháme, clear řeší reeval)
    }
    return $out;
}

/** Připoj `_brany` do řádku nabídky (pro nabidka_gates_from_row / can). */
function nabidka_brana_attach($conn, array $off) {
    $id = (int)($off['id'] ?? 0);
    if ($id <= 0 || !nabidka_brana_tables_ready($conn)) {
        return $off;
    }
    $off['_brany'] = nabidka_brana_load($conn, $id, $off);
    return $off;
}

/**
 * Batch: připoj `_brany` ke všem nabídkám v poli (1 SQL).
 * @param array<int,array> $offers keyed by offer id nebo list
 * @return array stejná struktura
 */
function nabidka_brana_attach_many($conn, array $offers) {
    if (empty($offers) || !nabidka_brana_tables_ready($conn)) {
        return $offers;
    }
    $by_id = [];
    $ids = [];
    foreach ($offers as $k => $off) {
        $id = (int)($off['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $ids[] = $id;
        $by_id[$id] = $k;
    }
    if (empty($ids)) {
        return $offers;
    }
    $ids = array_values(array_unique($ids));
    $in = implode(',', $ids);
    foreach ($ids as $id) {
        $k = $by_id[$id];
        $offers[$k]['_brany'] = nabidka_brana_empty_map();
    }
    $sql = "SELECT b.id_nabidka, d.kod, d.rule_kod
            FROM nabidka_brana b
            JOIN nabidka_brana_def d ON d.id = b.id_brana AND d.aktivni = 1
            WHERE b.id_nabidka IN ($in)";
    $q = mysqli_query($conn, $sql);
    while ($q && ($row = mysqli_fetch_assoc($q))) {
        $id = (int)$row['id_nabidka'];
        if (!isset($by_id[$id])) {
            continue;
        }
        $k = $by_id[$id];
        $kod = (string)$row['kod'];
        if (!isset($offers[$k]['_brany'][$kod])) {
            $offers[$k]['_brany'][$kod] = false;
        }
        if (nabidka_brana_rule_ok($row['rule_kod'] ?? null, $offers[$k])) {
            $offers[$k]['_brany'][$kod] = true;
        }
    }
    return $offers;
}

/**
 * Mapování workflow status → kód brány (explicitní set s logem).
 * @return string|null
 */
function nabidka_brana_kod_for_status($status) {
    $st = (int)$status;
    $map = [
        3 => 'cena_ok',
        13 => 'tds_ok',
        8 => 'nutri_ok',
        11 => 'objednano',
        10 => 'vzorek_dorazil',
        4 => 'vzorek_dorazil',
        STATUS_TEST1_OK => 'test1_ok',
        6 => 'test2_ok',
    ];
    return $map[$st] ?? null;
}

/**
 * Pojmenovaná pravidla vůči obsahu nabídky.
 * null / prázdné = bez podmínky.
 */
function nabidka_brana_rule_ok($rule_kod, array $off) {
    $rule = trim((string)$rule_kod);
    if ($rule === '') {
        return true;
    }
    $cena = (float)($off['cena_nabidka'] ?? 0);
    switch ($rule) {
        case 'cena_gt_0':
            return $cena > 0;
        case 'cena_ge_0':
            return $cena >= 0;
        default:
            return true;
    }
}

/** ID brány z kódu (cache). */
function nabidka_brana_def_id($conn, $kod) {
    static $map = null;
    if ($map === null) {
        $map = [];
        if (nabidka_brana_tables_ready($conn)) {
            $q = mysqli_query($conn, "SELECT id, kod FROM nabidka_brana_def WHERE aktivni = 1");
            while ($q && ($r = mysqli_fetch_assoc($q))) {
                $map[(string)$r['kod']] = (int)$r['id'];
            }
        }
    }
    return $map[(string)$kod] ?? 0;
}

function nabidka_brana_snapshot(array $off, $kod) {
    $bits = [
        'kod' => $kod,
        'id_status' => (int)($off['id_status'] ?? 0),
        'cena' => (float)($off['cena_nabidka'] ?? 0),
        'mena' => (string)($off['mena'] ?? ''),
        'qty' => (string)($off['pozadovane_mnozstvi'] ?? ''),
    ];
    return json_encode($bits, JSON_UNESCAPED_UNICODE);
}

function nabidka_brana_log_write($conn, $offer_id, $id_brana, $akce, $user_id, $duvod, $snapshot) {
    $offer_id = (int)$offer_id;
    $id_brana = (int)$id_brana;
    $akce = in_array($akce, ['set', 'clear', 'reject'], true) ? $akce : 'set';
    $uid = ($user_id === null || $user_id === '') ? 'NULL' : (int)$user_id;
    $duvod_sql = $duvod === null || $duvod === ''
        ? 'NULL'
        : ("'" . mysqli_real_escape_string($conn, (string)$duvod) . "'");
    $snap_sql = $snapshot === null || $snapshot === ''
        ? 'NULL'
        : ("'" . mysqli_real_escape_string($conn, (string)$snapshot) . "'");
    return mysqli_query(
        $conn,
        "INSERT INTO nabidka_brana_log (id_nabidka, id_brana, akce, created_at, id_user, duvod, snapshot)
         VALUES ($offer_id, $id_brana, '$akce', NOW(), $uid, $duvod_sql, $snap_sql)"
    );
}

/**
 * Nastav bránu (vazba + log). Selže / reject, pokud rule_kod nesedí.
 * Dual-write i do gate_* pokud existují.
 *
 * @return array{ok:bool,reason?:string}
 */
function nabidka_brana_set($conn, $offer_id, $kod, array $opts = []) {
    $offer_id = (int)$offer_id;
    $kod = (string)$kod;
    if ($offer_id <= 0 || $kod === '' || !nabidka_brana_tables_ready($conn)) {
        return ['ok' => false, 'reason' => 'tables_or_id'];
    }
    $id_brana = nabidka_brana_def_id($conn, $kod);
    if ($id_brana <= 0) {
        return ['ok' => false, 'reason' => 'unknown_kod'];
    }

    $q = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
    $off = $q ? mysqli_fetch_assoc($q) : null;
    if (!$off) {
        return ['ok' => false, 'reason' => 'offer_missing'];
    }

    $qd = mysqli_query($conn, "SELECT rule_kod FROM nabidka_brana_def WHERE id = $id_brana LIMIT 1");
    $def = $qd ? mysqli_fetch_assoc($qd) : null;
    $rule = $def['rule_kod'] ?? null;
    $user_id = $opts['id_user'] ?? ($_SESSION['uid'] ?? null);
    $duvod = $opts['duvod'] ?? ('set:' . $kod);
    $snap = nabidka_brana_snapshot($off, $kod);

    if (!nabidka_brana_rule_ok($rule, $off)) {
        nabidka_brana_log_write($conn, $offer_id, $id_brana, 'reject', $user_id, $duvod . ' (rule fail: ' . $rule . ')', $snap);
        return ['ok' => false, 'reason' => 'rule_fail', 'rule' => $rule];
    }

    $uid = ($user_id === null || $user_id === '') ? 'NULL' : (int)$user_id;
    $duvod_sql = "'" . mysqli_real_escape_string($conn, (string)$duvod) . "'";
    $snap_sql = "'" . mysqli_real_escape_string($conn, $snap) . "'";
    $ok = mysqli_query(
        $conn,
        "INSERT INTO nabidka_brana (id_nabidka, id_brana, nastaveno_at, id_user, duvod, snapshot)
         VALUES ($offer_id, $id_brana, NOW(), $uid, $duvod_sql, $snap_sql)
         ON DUPLICATE KEY UPDATE
           nastaveno_at = NOW(),
           id_user = $uid,
           duvod = $duvod_sql,
           snapshot = $snap_sql"
    );
    if (!$ok) {
        return ['ok' => false, 'reason' => 'db'];
    }
    nabidka_brana_log_write($conn, $offer_id, $id_brana, 'set', $user_id, $duvod, $snap);

    // Dual-write gate_* (jen dočasné sloupce)
    $col = nabidka_brana_gate_col($kod);
    if ($col && nabidka_gates_has_columns($conn)) {
        mysqli_query($conn, "UPDATE pozadavky_nabidky SET $col = 1 WHERE id = $offer_id");
    }

    return ['ok' => true];
}

/**
 * Shoď bránu (vazba + log) + dual-write gate_*.
 * @return array{ok:bool,reason?:string}
 */
function nabidka_brana_clear($conn, $offer_id, $kod, array $opts = []) {
    $offer_id = (int)$offer_id;
    $kod = (string)$kod;
    if ($offer_id <= 0 || $kod === '' || !nabidka_brana_tables_ready($conn)) {
        return ['ok' => false, 'reason' => 'tables_or_id'];
    }
    $id_brana = nabidka_brana_def_id($conn, $kod);
    if ($id_brana <= 0) {
        return ['ok' => false, 'reason' => 'unknown_kod'];
    }

    $q = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
    $off = $q ? mysqli_fetch_assoc($q) : [];
    $user_id = $opts['id_user'] ?? ($_SESSION['uid'] ?? null);
    $duvod = $opts['duvod'] ?? ('clear:' . $kod);
    $snap = nabidka_brana_snapshot($off ?: [], $kod);

    mysqli_query($conn, "DELETE FROM nabidka_brana WHERE id_nabidka = $offer_id AND id_brana = $id_brana");
    nabidka_brana_log_write($conn, $offer_id, $id_brana, 'clear', $user_id, $duvod, $snap);

    $col = nabidka_brana_gate_col($kod);
    if ($col && nabidka_gates_has_columns($conn)) {
        mysqli_query($conn, "UPDATE pozadavky_nabidky SET $col = 0 WHERE id = $offer_id");
    }

    return ['ok' => true];
}

/**
 * Re-eval: u vazeb, jejichž rule_kod už nesedí, clear.
 * @return int počet shozených
 */
function nabidka_brana_reeval($conn, $offer_id, array $opts = []) {
    $offer_id = (int)$offer_id;
    if ($offer_id <= 0 || !nabidka_brana_tables_ready($conn)) {
        return 0;
    }
    $q = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
    $off = $q ? mysqli_fetch_assoc($q) : null;
    if (!$off) {
        return 0;
    }
    $sql = "SELECT d.kod, d.rule_kod
            FROM nabidka_brana b
            JOIN nabidka_brana_def d ON d.id = b.id_brana
            WHERE b.id_nabidka = $offer_id AND d.rule_kod IS NOT NULL AND d.rule_kod != ''";
    $qr = mysqli_query($conn, $sql);
    $cleared = 0;
    while ($qr && ($row = mysqli_fetch_assoc($qr))) {
        if (!nabidka_brana_rule_ok($row['rule_kod'], $off)) {
            $r = nabidka_brana_clear($conn, $offer_id, $row['kod'], [
                'id_user' => $opts['id_user'] ?? null,
                'duvod' => $opts['duvod'] ?? ('reeval fail:' . $row['rule_kod']),
            ]);
            if (!empty($r['ok'])) {
                $cleared++;
            }
        }
    }
    return $cleared;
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

        case 'cena_ok':
            // Vývoj / admin / Kamila za Terezu: má cenu, ne KO/led, ještě není platné cena_ok
            $can_cena = !empty($perms['is_vyvoj']) || !empty($perms['is_adm'])
                || !empty($_SESSION['vyvoj']) || !empty($_SESSION['adm'])
                || (function_exists('userCanCenaOk') && userCanCenaOk())
                || (function_exists('userIsKamilaZaTerezu') && userIsKamilaZaTerezu());
            if (!$can_cena) {
                return false;
            }
            if ($g['ko'] || $g['led'] || $g['cena_ok']) {
                return false;
            }
            return !empty($g['has_price']);

        case 'tds_ok':
            $is_kvalita = !empty($perms['is_kvalita']) || !empty($_SESSION['kvalita']);
            $is_adm = !empty($perms['is_adm']) || !empty($_SESSION['adm']);
            if (!$is_kvalita && !$is_adm) {
                return false;
            }
            if ($g['ko'] || $g['led'] || $g['tds_ok']) {
                return false;
            }
            return !empty($g['cena_ok']) && !empty($g['has_tds']);

        case 'nutri_ok':
            $is_vyvoj = !empty($perms['is_vyvoj']) || !empty($_SESSION['vyvoj']);
            $is_adm = !empty($perms['is_adm']) || !empty($_SESSION['adm']);
            if (!$is_vyvoj && !$is_adm) {
                return false;
            }
            if ($g['ko'] || $g['led'] || $g['nutri_ok']) {
                return false;
            }
            return !empty($g['tds_ok']) && !empty($g['has_tds']);

        case 'order':
            if (!$can_nakup) {
                return false;
            }
            if ($g['ko'] || $g['led'] || $g['objednano']) {
                return false;
            }
            return !empty($g['nutri_ok']);

        case 'mark_dorazil':
            $is_vyvoj = !empty($perms['is_vyvoj']) || !empty($_SESSION['vyvoj']);
            $is_adm = !empty($perms['is_adm']) || !empty($_SESSION['adm']);
            if (!$is_vyvoj && !$is_adm) {
                return false;
            }
            if ($g['ko'] || $g['led'] || $g['test2_ok'] || $g['vzorek_dorazil']) {
                return false;
            }
            return true;

        case 'test1_ok':
            $is_vyvoj = !empty($perms['is_vyvoj']) || !empty($_SESSION['vyvoj']);
            $is_adm = !empty($perms['is_adm']) || !empty($_SESSION['adm']);
            if (!$is_vyvoj && !$is_adm) {
                return false;
            }
            if ($g['ko'] || $g['led'] || $g['test1_ok'] || $g['test2_ok']) {
                return false;
            }
            return !empty($g['vzorek_dorazil']) && !empty($g['objednano']);

        case 'test2_ok':
            $is_vyvoj = !empty($perms['is_vyvoj']) || !empty($_SESSION['vyvoj']);
            $is_adm = !empty($perms['is_adm']) || !empty($_SESSION['adm']);
            if (!$is_vyvoj && !$is_adm) {
                return false;
            }
            if ($g['ko'] || $g['led'] || $g['test2_ok']) {
                return false;
            }
            // Finální test až po TEST 1 — ne rovnou po dorazil
            return !empty($g['test1_ok']);

        default:
            return false;
    }
}

/**
 * Poslední lidská poznámka z poznamka_cena (ne systémové řádky).
 */
function nabidka_brana_last_human_note($poznamka_cena) {
    $text = trim((string)$poznamka_cena);
    if ($text === '') {
        return '';
    }
    $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $line = trim($lines[$i]);
        if ($line === '' || strpos($line, '⚙️') !== false || stripos($line, 'Systém') !== false) {
            continue;
        }
        // "[Jméno - 8.12. 10:20]: text"
        if (preg_match('/^\[.+?\]:\s*(.+)$/u', $line, $m)) {
            return trim($m[1]);
        }
        return $line;
    }
    return '';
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
 * Po úpravě ceny: shodit relační bránu cena_ok (+ log) a re-eval pravidel.
 * Volat z ajax_update_offer po úspěšném UPDATE.
 */
function nabidka_brana_after_price_edit($conn, $offer_id, array $opts = []) {
    $offer_id = (int)$offer_id;
    if ($offer_id <= 0) {
        return;
    }
    if (nabidka_brana_tables_ready($conn)) {
        nabidka_brana_clear($conn, $offer_id, 'cena_ok', [
            'id_user' => $opts['id_user'] ?? ($_SESSION['uid'] ?? null),
            'duvod' => $opts['duvod'] ?? 'úprava ceny — znovu CENA OK',
        ]);
        nabidka_brana_reeval($conn, $offer_id, $opts);
    }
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
    $offer_id = (int)$offer_id;
    $st = (int)$new_status;
    $rank = nabidka_workflow_status_rank($st);

    $want = [
        'cena_ok' => ($st !== 2 && $st !== STATUS_NABIDKA_BEZ_CENY && $st !== STATUS_VZOREK_MA && $rank >= 30),
        'tds_ok' => ($rank >= 50),
        'nutri_ok' => ($rank >= 60),
        'objednano' => ($rank >= 70),
        'vzorek_dorazil' => in_array($st, [10, 4, STATUS_TEST1_OK, 6], true) || $rank >= 80,
        'test1_ok' => ($st === STATUS_TEST1_OK || $st === 6 || $rank >= 90),
        'test2_ok' => ($st === 6),
    ];

    // Relační vazby: monotónní set (nesnižovat tds/nutri při CENA OK), clear jen cena_ok při návratu na 2
    if (nabidka_brana_tables_ready($conn)) {
        if ($st === 2 || $st === STATUS_NABIDKA_BEZ_CENY || $st === STATUS_VZOREK_MA) {
            nabidka_brana_clear($conn, $offer_id, 'cena_ok', ['duvod' => 'sync status ' . $st]);
        }
        foreach ($want as $kod => $on) {
            if ($kod === 'cena_ok') {
                if ($on) {
                    nabidka_brana_set($conn, $offer_id, 'cena_ok', ['duvod' => 'sync status ' . $st]);
                }
                continue;
            }
            if ($on) {
                nabidka_brana_set($conn, $offer_id, $kod, ['duvod' => 'sync status ' . $st]);
            }
        }
    }

    if (!nabidka_gates_has_columns($conn)) {
        return nabidka_brana_tables_ready($conn);
    }

    $sets = [
        'gate_cena_ok' => $want['cena_ok'] ? 1 : 0,
        'gate_tds_ok' => $want['tds_ok'] ? 1 : 0,
        'gate_nutri_ok' => $want['nutri_ok'] ? 1 : 0,
        'gate_objednano' => $want['objednano'] ? 1 : 0,
        'gate_test1_ok' => $want['test1_ok'] ? 1 : 0,
    ];
    $q = mysqli_query($conn, "SELECT gate_cena_ok, gate_tds_ok, gate_nutri_ok, gate_objednano, gate_test1_ok
                              FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
    $cur = $q ? mysqli_fetch_assoc($q) : null;
    if ($cur) {
        foreach ($sets as $col => $val) {
            if ($col === 'gate_cena_ok') {
                continue;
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
