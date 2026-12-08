<?php
// Pomocné funkce pro vizualizaci nástěnky

if (!defined('STATUS_NABIDKA_BEZ_CENY')) {
    define('STATUS_NABIDKA_BEZ_CENY', 14);
}
if (!defined('STATUS_NABIDKA_ODLOZENO')) {
    define('STATUS_NABIDKA_ODLOZENO', 15);
}
/** Malý / 1. technologický test OK — zůstává ve 3. fázi (nearchivuje). */
if (!defined('STATUS_TEST1_OK')) {
    define('STATUS_TEST1_OK', 16);
}
/** Fyzický vzorek u vývoje (opsáno z etikety) — čeká na Nákup dohnat cenu/TDS. */
if (!defined('STATUS_VZOREK_MA')) {
    define('STATUS_VZOREK_MA', 17);
}

/**
 * Statusy nabídky v 1. fázi (výběr / cena).
 * „Bez ceny“ a „VZOREK MÁME“ zůstávají vlevo, dokud nákup nedoplní nabídku.
 */
function nabidkaFaze1Statusy() {
    return [2, STATUS_NABIDKA_BEZ_CENY, STATUS_VZOREK_MA];
}

/** Má tabulka nabídek sloupec dodací lhůty? */
function nabidka_has_lhuta_column($conn) {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (!$conn) {
        return $cache = false;
    }
    if (function_exists('pf_has_column')) {
        return $cache = pf_has_column($conn, 'pozadavky_nabidky', 'dodaci_lhuta_dny');
    }
    $q = @mysqli_query($conn, "SHOW COLUMNS FROM pozadavky_nabidky LIKE 'dodaci_lhuta_dny'");
    return $cache = ($q && mysqli_num_rows($q) > 0);
}

/**
 * Předvolby dodací lhůty pro formulář nabídky (hodnota = dny).
 * @return array<string,string> value => label
 */
function nabidka_lhuta_presets() {
    return [
        '' => '— neuvedeno —',
        '14' => '2 týdny',
        '28' => '4 týdny',
        '42' => '6 týdnů',
        '56' => '8 týdnů',
        '84' => '12 týdnů',
        '112' => '16 týdnů',
        'custom' => 'Vlastní (počet dní)…',
    ];
}

/** Normalizace POST hodnoty na INT dny nebo null. */
function nabidka_parse_lhuta_post($raw) {
    if ($raw === null || $raw === '') {
        return null;
    }
    $n = (int)round((float)str_replace(',', '.', (string)$raw));
    if ($n <= 0) {
        return null;
    }
    if ($n > 3650) {
        $n = 3650;
    }
    return $n;
}

/**
 * Krátký text u šneka: 16t / 45d.
 * @param int $days
 */
function nabidka_format_lhuta($days) {
    $days = (int)$days;
    if ($days <= 0) {
        return '';
    }
    if ($days >= 14 && $days % 7 === 0) {
        return ((int)($days / 7)) . 't';
    }
    return $days . 'd';
}

/** Lidský tooltip. */
function nabidka_lhuta_title($days) {
    $days = (int)$days;
    if ($days <= 0) {
        return '';
    }
    if ($days >= 14 && $days % 7 === 0) {
        $w = (int)($days / 7);
        return 'Dlouhé dodání: ' . $w . ' ' . ($w === 1 ? 'týden' : ($w < 5 ? 'týdny' : 'týdnů'))
            . ' (' . $days . ' dní)';
    }
    return 'Dlouhé dodání: ' . $days . ' ' . ($days === 1 ? 'den' : ($days < 5 ? 'dny' : 'dní'));
}

/**
 * HTML badge šneka (vidí všichni).
 * @param int $days
 * @param string $size sm|md|lg
 */
function render_lhuta_badge($days, $size = 'md') {
    $days = (int)$days;
    if ($days <= 0) {
        return '';
    }
    $label = nabidka_format_lhuta($days);
    $title = htmlspecialchars(nabidka_lhuta_title($days), ENT_QUOTES, 'UTF-8');
    $size = in_array($size, ['sm', 'md', 'lg'], true) ? $size : 'md';
    return '<span class="lhuta-badge lhuta-badge-' . $size . '" title="' . $title . '" aria-label="' . $title . '">'
        . '<span class="lhuta-snail" aria-hidden="true">🐌</span>'
        . '<span class="lhuta-num">' . htmlspecialchars($label) . '</span>'
        . '</span>';
}

/**
 * Nejdelší dodací lhůta mezi aktivními nabídkami požadavku.
 * @param array $offers
 * @return int 0 = žádná
 */
function nabidka_max_lhuta_from_offers(array $offers) {
    $max = 0;
    foreach ($offers as $off) {
        if (empty($off['id'])) {
            continue;
        }
        $st = (int)($off['id_status'] ?? 0);
        if (function_exists('nabidkaJeSkryta') && nabidkaJeSkryta($st)) {
            continue;
        }
        $d = (int)($off['dodaci_lhuta_dny'] ?? 0);
        if ($d > $max) {
            $max = $d;
        }
    }
    return $max;
}

/** Statusy nabídky ve 2. fázi (dokumentace / TDS / objednávka). Stav 11 (Objednáno) je ve 3. fázi — Dorazilo označuje Vývoj. */
function nabidkaFaze2Statusy() {
    return [3, 8, 9, 12, 13];
}

/** Statusy nabídky ve 3. fázi (vzorek / lab) — včetně „Objednáno“ čekajícího na Dorazilo a TEST 1 OK. */
function nabidkaFaze3Statusy() {
    return [11, 10, 4, STATUS_TEST1_OK];
}

/** Prošla schválením TDS kvalitou (stav 13+ v pořadí workflow). */
function nabidkaProslaKvalitouTds($status_id) {
    return nabidka_workflow_status_rank($status_id) >= 50;
}

/**
 * Má nabídka být ve 3. sloupci (Testování)?
 * Jen po schválení TDS kvalitou — předčasné dorazení před KVALITA OK zůstává ve 2. fázi.
 *
 * @param array|int $off_or_status řádek nabídky (preferováno) nebo id_status
 */
function nabidkaJeVeFazi3($off_or_status) {
    if (is_array($off_or_status)) {
        $off = $off_or_status;
        $st = (int)($off['id_status'] ?? 0);
    } else {
        $off = null;
        $st = (int)$off_or_status;
    }
    if (!in_array($st, nabidkaFaze3Statusy(), true)) {
        return false;
    }
    // Objednáno — jen po NUTRI OK (= po kvalitě)
    if ($st === 11) {
        return true;
    }
    // 10 / 4: předčasný skok před kvalitou → ne do 3. sloupce
    if ($off && function_exists('nabidkaMaPredcasneDorazeni') && nabidkaMaPredcasneDorazeni($off)) {
        $pozn = (string)($off['poznamka_cena'] ?? '');
        if (preg_match('/\[WF_EARLY_DORAZIL:(\d+)\]/', $pozn, $m)) {
            return nabidkaProslaKvalitouTds((int)$m[1]);
        }
        // Legacy marker bez zdroje — raději ve 2. sloupci (přehlednost pro kvalitu)
        return false;
    }
    return true;
}

/** Zamítnutá nabídka (KO). Status 8 u nabídky = NUTRI OK — neplést s id_status 8 u požadavku (odloženo). */
function nabidkaJeZamitnuta($status_id) {
    return in_array((int)$status_id, [5, 7], true);
}

/** Nabídka odložena k ledu — není KO, lze oživit. */
function nabidkaJeOdlozena($status_id) {
    return (int)$status_id === STATUS_NABIDKA_ODLOZENO;
}

/** Skryté na nástěnce (KO nebo led) — zobrazí se po zapnutí filtru KO. */
function nabidkaJeSkryta($status_id) {
    return nabidkaJeZamitnuta($status_id) || nabidkaJeOdlozena($status_id);
}

/** SQL fragment pro aktivní nabídky (ne KO, ne led). */
function nabidka_sql_not_skryte() {
    return 'NOT IN (5, 7, ' . STATUS_NABIDKA_ODLOZENO . ')';
}

/**
 * Dopravné z poznámky nákupu — bere poslední výskyt (při opakované úpravě).
 * @return float|null
 */
function nabidka_parse_dopravne($poznamka) {
    if ($poznamka === null || $poznamka === '') {
        return null;
    }
    if (!preg_match_all('/\[Dopravné:\s*([0-9.,]+)\s*Kč\/MJ\]/ui', $poznamka, $m) || empty($m[1])) {
        return null;
    }
    $last = end($m[1]);
    return (float)str_replace(',', '.', $last);
}

/** Odstraní všechny značky [Dopravné: …] z poznámky. */
function nabidka_strip_dopravne($poznamka) {
    $clean = preg_replace('/\[Dopravné:\s*[0-9.,]+\s*Kč\/MJ\]\s*/ui', '', (string)$poznamka);
    return trim($clean);
}

/**
 * Nastaví (nebo zruší) dopravné v poznámce — vždy max. jedna značka na začátku.
 * @param string $poznamka
 * @param mixed $dopravne prázdné = bez dopravného
 */
function nabidka_apply_dopravne($poznamka, $dopravne) {
    $clean = nabidka_strip_dopravne($poznamka);
    if ($dopravne === null || $dopravne === '') {
        return $clean;
    }
    $num = (float)str_replace(',', '.', (string)$dopravne);
    if ($num <= 0) {
        return $clean;
    }
    $fmt = (floor($num) == $num)
        ? (string)(int)$num
        : rtrim(rtrim(number_format($num, 2, '.', ''), '0'), '.');
    return "[Dopravné: {$fmt} Kč/MJ]\n" . $clean;
}

function nabidka_ma_led_columns($conn) {
    if (!function_exists('pf_has_column')) {
        @include_once(__DIR__ . '/portfolio_helpers.php');
    }
    return function_exists('pf_has_column') && pf_has_column($conn, 'pozadavky_nabidky', 'status_pred_ledem');
}

/**
 * Odešle jednu nabídku k ledu. Vrací false pokud nelze.
 */
function nabidka_odesli_k_ledu($conn, $offer_id, $poznamka, $req_id = 0) {
    $offer_id = (int)$offer_id;
    if ($offer_id <= 0) {
        return false;
    }
    $res = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row) {
        return false;
    }
    $cur_st = (int)$row['id_status'];
    if ($cur_st === 6 || nabidkaJeSkryta($cur_st)) {
        return false;
    }
    $req_id = $req_id > 0 ? $req_id : (int)$row['id_pozadavek'];
    $has_led_col = nabidka_ma_led_columns($conn);
    $hist = mysqli_real_escape_string($conn, "🧊 Odloženo k ledu: $poznamka");
    $led = STATUS_NABIDKA_ODLOZENO;
    $delegace_clear = ($has_led_col && function_exists('wf_delegace_has_columns') && wf_delegace_has_columns($conn))
        ? 'wf_delegace_komu = NULL, wf_delegace_od = NULL, wf_delegace_duvod = NULL, wf_delegace_vytvoreno = NULL,'
        : '';

    if ($has_led_col) {
        $sql = "UPDATE pozadavky_nabidky SET
            status_pred_ledem = IF(status_pred_ledem IS NULL, id_status, status_pred_ledem),
            id_status = $led,
            $delegace_clear
            poznamka_cena = CONCAT(IFNULL(poznamka_cena,''), '\n⚙️ Systém: $hist'),
            updated_at = NOW()
            WHERE id = $offer_id";
    } else {
        $sql = "UPDATE pozadavky_nabidky SET id_status = $led,
            poznamka_cena = CONCAT(IFNULL(poznamka_cena,''), '\n⚙️ Systém: $hist'),
            updated_at = NOW()
            WHERE id = $offer_id";
    }
    if (!mysqli_query($conn, $sql)) {
        return false;
    }
    zapis_do_historie($conn, $req_id, $offer_id, 'status', $poznamka, (string)$cur_st, (string)$led);
    return true;
}

/** Odleduje nabídku — vrátí obnovený status nebo 0. */
function nabidka_odleduj($conn, $offer_id, $poznamka = '') {
    $offer_id = (int)$offer_id;
    $res = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $offer_id LIMIT 1");
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row || !nabidkaJeOdlozena($row['id_status'])) {
        return 0;
    }
    $req_id = (int)$row['id_pozadavek'];
    $restore = (int)($row['status_pred_ledem'] ?? 0);
    if ($restore <= 0 || in_array($restore, [5, 7, 6, STATUS_NABIDKA_ODLOZENO], true)) {
        $restore = 2;
    }
    $note = $poznamka !== '' ? $poznamka : 'Odledováno';
    $hist = mysqli_real_escape_string($conn, "🧊 Nabídka odledována (návrat ke stavu #$restore): $note");
    $has_led_col = nabidka_ma_led_columns($conn);

    if ($has_led_col) {
        mysqli_query($conn, "UPDATE pozadavky_nabidky SET id_status = $restore, status_pred_ledem = NULL,
            poznamka_cena = CONCAT(IFNULL(poznamka_cena,''), '\n⚙️ Systém: $hist'), updated_at = NOW() WHERE id = $offer_id");
    } else {
        mysqli_query($conn, "UPDATE pozadavky_nabidky SET id_status = $restore,
            poznamka_cena = CONCAT(IFNULL(poznamka_cena,''), '\n⚙️ Systém: $hist'), updated_at = NOW() WHERE id = $offer_id");
    }
    zapis_do_historie($conn, $req_id, $offer_id, 'status', $note, (string)STATUS_NABIDKA_ODLOZENO, (string)$restore);
    return $restore;
}

/** Počet aktivních / odledovaných sourozeneckých nabídek (bez sebe). */
function nabidka_sibling_counts(array $offers, $current_id) {
    $active = 0;
    $frozen = 0;
    foreach ($offers as $o) {
        if (empty($o['id']) || (int)$o['id'] === (int)$current_id) {
            continue;
        }
        $s = (int)($o['id_status'] ?? 0);
        if (nabidkaJeOdlozena($s)) {
            $frozen++;
        } elseif (!nabidkaJeSkryta($s)) {
            $active++;
        }
    }
    return ['active' => $active, 'frozen' => $frozen];
}

function wf_delegace_dept_label($dept) {
    $map = ['nakup' => 'Nákup', 'vyvoj' => 'Vývoj', 'kvalita' => 'Kvalita'];
    return $map[$dept] ?? $dept;
}

function wf_delegace_has_columns($conn) {
    if (!function_exists('pf_has_column')) {
        @include_once(__DIR__ . '/portfolio_helpers.php');
    }
    return function_exists('pf_has_column') && pf_has_column($conn, 'pozadavky_nabidky', 'wf_delegace_komu');
}

/** @return string SQL fragment pro SELECT nabídky */
function wf_delegace_sql_select($conn) {
    if (wf_delegace_has_columns($conn)) {
        return 'pn.wf_delegace_komu, pn.wf_delegace_od, pn.wf_delegace_duvod, pn.wf_delegace_vytvoreno,';
    }
    return 'NULL AS wf_delegace_komu, NULL AS wf_delegace_od, NULL AS wf_delegace_duvod, NULL AS wf_delegace_vytvoreno,';
}

function wf_delegace_is_active(array $offer) {
    $komu = trim($offer['wf_delegace_komu'] ?? '');
    return $komu !== '' && in_array($komu, ['nakup', 'kvalita', 'vyvoj'], true);
}

/**
 * Přepíše workflow actor podle aktivní delegace (Souhrn + nástěnka).
 *
 * @return array workflow pole
 */
function wf_delegace_apply_workflow(array $wf, array $offer) {
    if (!wf_delegace_is_active($offer)) {
        return $wf;
    }
    $komu = $offer['wf_delegace_komu'];
    $od = $offer['wf_delegace_od'] ?? '';
    $duvod = trim($offer['wf_delegace_duvod'] ?? '');
    $action = $duvod !== '' ? $duvod : 'Vyřešit předchozí krok';

    $wf['actor'] = $komu;
    $wf['actor_label'] = wf_delegace_dept_label($komu);
    $wf['dept_actions'] = ['nakup' => null, 'vyvoj' => null, 'kvalita' => null];
    $wf['dept_actions'][$komu] = $action;
    $wf['dept_next'] = ['nakup' => null, 'vyvoj' => null, 'kvalita' => null];
    if ($od !== '' && $od !== $komu) {
        $wf['dept_next'][$od] = 'Po vyřešení pokračovat ve workflow';
    }
    $wf['kontext_short'] = '↪ ' . wf_delegace_dept_label($od) . ' → ' . wf_delegace_dept_label($komu);
    return $wf;
}

/** HTML banner na kartě nabídky */
function wf_delegace_banner_html(array $offer) {
    if (!wf_delegace_is_active($offer)) {
        return '';
    }
    $komu = wf_delegace_dept_label($offer['wf_delegace_komu']);
    $od = wf_delegace_dept_label($offer['wf_delegace_od'] ?? '');
    $duvod = htmlspecialchars(trim($offer['wf_delegace_duvod'] ?? ''));
    $html = '<div class="offer-delegace-banner" title="Workflow odbočka — stav nabídky beze změny">';
    $html .= '<i class="glyphicon glyphicon-share-alt"></i> <strong>Předáno ' . htmlspecialchars($komu) . '</strong>';
    if ($od !== '') {
        $html .= ' <span class="text-muted">(od ' . htmlspecialchars($od) . ')</span>';
    }
    if ($duvod !== '') {
        $html .= '<br><span class="offer-delegace-reason">' . $duvod . '</span>';
    }
    $html .= '</div>';
    return $html;
}

// Přidali jsme parametr $is_spread (ve výchozím stavu true, abychom nic nerozbili, než to propojíme)
function getUniqueColor($id, $is_spread = true) {
    if (!$is_spread) {
        return '#e2e6ea'; // Neutrální jemná šedá pro nabídky, co jsou poslušně v jedné fázi
    }

    $hash = md5('salt_lf_' . $id);
    return sprintf("#%02x%02x%02x",
        (int)((hexdec(substr($hash, 0, 2)) + 255) / 2),
        (int)((hexdec(substr($hash, 2, 2)) + 255) / 2),
        (int)((hexdec(substr($hash, 4, 2)) + 255) / 2)
    );
}

// =========================================================================
// VYKRESLENÍ ŠTÍTKŮ (BIO, Vegan, atd.)
// =========================================================================
/**
 * Množství zadané vývojem (při schválení ceny / objednávce vzorku).
 */
function formatPozadovaneMnozstvi($qty) {
    $qty = trim((string)($qty ?? ''));
    return $qty !== '' ? $qty : null;
}

/**
 * Množství zadané při zakládání požadavku (sloupce Mnozstvi + mj).
 */
function formatPozadavekMnozstvi($row) {
    $m = $row['Mnozstvi'] ?? $row['mnozstvi'] ?? null;
    if ($m === null || $m === '' || (float)$m == 0) return null;
    $mj = trim((string)($row['mj'] ?? 'kg'));
    $num = (float)$m;
    $formatted = (floor($num) == $num)
        ? (string)(int)$num
        : rtrim(rtrim(number_format($num, 3, ',', ' '), '0'), ',');
    return $formatted . ($mj !== '' ? ' ' . $mj : '');
}

/** Nabídka už prošla schválením ceny — měla by mít vyplněnou poptávku vývoje. */
function nabidkaPotrebujePoptavku($status_id) {
    return in_array((int)$status_id, [3, 4, 6, 8, 9, 10, 11, 12, 13]);
}

/**
 * Vývoj schválil cenu (CENA OK).
 * Preferuje bránu cena_ok / stav; množství vzorku už není důkaz schválení
 * (hodí se až k objednání / 2. testu).
 *
 * @param array|string|null $arg řádek nabídky, nebo legacy string pozadovane_mnozstvi
 */
function nabidkaMaCenuSchvalenouVyvojem($arg) {
    if (is_array($arg)) {
        if (function_exists('nabidka_gates_from_row')) {
            $g = nabidka_gates_from_row($arg);
            if (!empty($g['cena_ok'])) {
                return true;
            }
        }
        $st = (int)($arg['id_status'] ?? 0);
        // Po CENA OK typicky status 3+ (ne čeká na cenu / VZOREK MÁME / bez ceny)
        if ($st === 3 || ($st >= 8 && !in_array($st, [14, 17, 5, 7, 15], true)) || $st === 12 || $st === 13 || $st === 9 || $st === 16 || $st === 4 || $st === 10 || $st === 11 || $st === 6) {
            if ((float)($arg['cena_nabidka'] ?? 0) > 0) {
                return true;
            }
        }
        return formatPozadovaneMnozstvi($arg['pozadovane_mnozstvi'] ?? '') !== null;
    }
    return formatPozadovaneMnozstvi($arg) !== null;
}

/** Kam se vrátit po doplnění dokumentace (status 9). */
function nabidkaStatusPoDoplneniDokumentace($poznamka_cena) {
    if (preg_match('/\[WF_RETURN:(\d+)\]/', (string)$poznamka_cena, $m)) {
        $st = (int)$m[1];
        if (in_array($st, [3, 12, 13], true)) {
            return $st;
        }
    }
    return 3;
}

/**
 * Přílohy nabídky — TDS (spec) a COA (lab).
 * @return array{0:bool,1:bool}
 */
function nabidka_parse_file_flags($seznam_souboru) {
    $has_spec = false;
    $has_lab = false;
    foreach (explode('^', (string)$seznam_souboru) as $f) {
        if ($f === '') continue;
        $pts = explode('~', $f);
        if (($pts[1] ?? '') === 'spec') $has_spec = true;
        elseif (($pts[1] ?? '') === 'lab') $has_lab = true;
    }
    return [$has_spec, $has_lab];
}

/** Pořadí nabídky ve workflow (pro odhad dokončených kroků). */
function nabidka_workflow_status_rank($st) {
    static $map = [
        STATUS_VZOREK_MA => 5,
        14 => 10,
        2 => 20,
        9 => 25,
        3 => 30,
        12 => 40,
        13 => 50,
        8 => 60,
        11 => 70,
        10 => 80,
        4 => 80,
        STATUS_TEST1_OK => 90,
        6 => 100,
    ];
    return $map[(int)$st] ?? 0;
}

/** Definice kroků stepperu v detailu požadavku. */
function nabidka_workflow_step_defs() {
    return [
        ['id' => 'tds',     'label' => 'TDS',     'title' => 'Specifikace (TDS)',           'icon' => 'glyphicon-file'],
        ['id' => 'cena',    'label' => 'Cena',    'title' => 'Cena vložena',                'icon' => 'glyphicon-usd'],
        ['id' => 'cena_ok', 'label' => 'CENA OK', 'title' => 'Schváleno vývojem',           'icon' => 'glyphicon-ok-circle'],
        ['id' => 'kvalita', 'label' => 'Kvalita', 'title' => 'TDS schváleno kvalitou',      'icon' => 'glyphicon-certificate'],
        ['id' => 'nutri',   'label' => 'Nutri',   'title' => 'Nutriční schválení',          'icon' => 'glyphicon-leaf'],
        ['id' => 'vzorek',  'label' => 'Vzorek',  'title' => 'Vzorek fyzicky dorazil',   'icon' => 'glyphicon-gift'],
        ['id' => 'coa',     'label' => 'COA',     'title' => 'Analýza vzorku (COA)',        'icon' => 'glyphicon-flask'],
        ['id' => 'test',    'label' => 'Test',    'title' => 'Technologický test (TEST OK)', 'icon' => 'glyphicon-flag'],
    ];
}

/** Fyzické dorazení vzorku (datum) — nezávislé na workflow statusu. */
function nabidkaMaVzorekDorazeny($off_or_date) {
    if (is_array($off_or_date)) {
        $d = $off_or_date['vzorek_dorazil'] ?? null;
    } else {
        $d = $off_or_date;
    }
    return $d !== null && $d !== '' && $d !== '0000-00-00';
}

/**
 * Marker v poznamka_cena — předčasné dorazení (mimo standardní postup).
 */
function nabidka_early_dorazil_marker() {
    return '[WF_EARLY_DORAZIL]';
}

function nabidkaMaPredcasneDorazeni($off) {
    if (!is_array($off)) {
        return false;
    }
    if (!nabidkaMaVzorekDorazeny($off)) {
        return false;
    }
    $pozn = (string)($off['poznamka_cena'] ?? '');
    return strpos($pozn, nabidka_early_dorazil_marker()) !== false;
}

/**
 * Odchylky od klasického postupu — pro banner na kartě.
 * @return array{code:string,title:string,hint:string}|null
 */
function nabidka_out_of_flow(array $p) {
    $st = (int)($p['id_status'] ?? 0);
    if (nabidkaJeZamitnuta($st) || nabidkaJeOdlozena($st) || $st === 6) {
        return null;
    }

    if (nabidkaMaPredcasneDorazeni($p)) {
        if (!nabidkaProslaKvalitouTds($st) || (in_array($st, [10, 4], true) && !nabidkaJeVeFazi3($p))) {
            return [
                'code' => 'dorazil_predcasne',
                'title' => 'Vzorek fyzicky dorazil — čeká schválení TDS',
                'hint' => 'Fyzicky je tady, ale do 3. sloupce (testování) patří až po KVALITA OK. Dokončete kontrolu TDS / postup.',
            ];
        }
        if (in_array($st, [10, 4], true)) {
            return [
                'code' => 'dorazil_predcasne',
                'title' => 'Mimo postup: vzorek v labu předčasně',
                'hint' => 'Dorazilo dřív než OBJEDNÁNO. Dokončete chybějící kroky — nabídka tu „nemá co dělat“ jako standard.',
            ];
        }
    }

    [$has_spec, $has_lab] = nabidka_parse_file_flags($p['seznam_souboru'] ?? '');
    if (!$has_lab && in_array($st, [10, 4, STATUS_TEST1_OK], true)) {
        return [
            'code' => 'lab_bez_coa',
            'title' => 'V labu chybí COA',
            'hint' => 'COA (+ šarže) doplňte, až budete mít dokument.',
        ];
    }
    $coa_ok = array_key_exists('coa_schvaleno', $p) ? !empty($p['coa_schvaleno']) : true;
    if ($has_lab && !$coa_ok && in_array($st, [10, 4, 11, STATUS_TEST1_OK], true)) {
        return [
            'code' => 'coa_ceka_kvalitu',
            'title' => 'COA čeká na schválení kvality',
            'hint' => 'Dokument je nahraný — ideálně COA OK od kvality. TEST OK jde i bez schválení (s vědomím rizika).',
        ];
    }

    return null;
}

/**
 * Označí fyzické dorazení vzorku.
 * - Z OBJEDNÁNO (11) / už v labu → stav 10 (3. sloupec).
 * - Před KVALITA OK → jen datum + marker, stav se nemění (zůstává ve 2. sloupci).
 * - Po kvalitě (13/8), ale dřív než OBJEDNÁNO → stav 10 + early marker (smí do 3. sloupce).
 *
 * @return array{advanced:bool,status:int,early:bool}|false
 */
function nabidka_mark_vzorek_dorazil($conn, array $row, $datum = null) {
    $id = (int)($row['id'] ?? 0);
    $req_id = (int)($row['req_id'] ?? $row['id_pozadavek'] ?? 0);
    if ($id <= 0 || $req_id <= 0) {
        return false;
    }

    $st = (int)($row['id_status'] ?? 0);
    if ($st === 6 || nabidkaJeZamitnuta($st) || nabidkaJeOdlozena($st)) {
        return false;
    }

    $today = $datum ?: date('Y-m-d');
    $today_sql = mysqli_real_escape_string($conn, $today);
    $already = nabidkaMaVzorekDorazeny($row);
    $already_lab = in_array($st, [10, 4], true);

    $early = !in_array($st, [11, 10, 4], true);
    $passed_quality = nabidkaProslaKvalitouTds($st);
    // Před schválením TDS kvalitou: neposouvat do 3. sloupce
    $keep_status = ($early && !$passed_quality);

    $marker = nabidka_early_dorazil_marker();
    $marker_tagged = '[WF_EARLY_DORAZIL:' . $st . ']';
    $pozn = (string)($row['poznamka_cena'] ?? '');
    $marker_sql = '';
    if ($early && strpos($pozn, $marker) === false) {
        $marker_esc = mysqli_real_escape_string($conn, "\n" . $marker_tagged);
        $marker_sql = ", poznamka_cena = CONCAT(IFNULL(poznamka_cena,''), '$marker_esc')";
    }

    if ($already && ($already_lab || $keep_status)) {
        return ['advanced' => false, 'status' => $st, 'early' => nabidkaMaPredcasneDorazeni($row) || $keep_status];
    }

    if ($keep_status) {
        $ok = mysqli_query($conn, "UPDATE pozadavky_nabidky SET
            vzorek_dorazil = IF(vzorek_dorazil IS NULL OR vzorek_dorazil = '0000-00-00', '$today_sql', vzorek_dorazil),
            updated_at = NOW()
            $marker_sql
            WHERE id = $id");
        if (!$ok) {
            return false;
        }
        if (!$already) {
            $d_fmt = date('j.n.Y', strtotime($today));
            zapis_do_historie(
                $conn,
                $req_id,
                $id,
                'status',
                "Vzorek fyzicky dorazil předčasně ($d_fmt) — zůstává ve 2. sloupci do KVALITA OK",
                (string)$st,
                (string)$st
            );
        }
        return ['advanced' => true, 'status' => $st, 'early' => true];
    }

    $ok = mysqli_query($conn, "UPDATE pozadavky_nabidky SET
        vzorek_dorazil = IF(vzorek_dorazil IS NULL OR vzorek_dorazil = '0000-00-00', '$today_sql', vzorek_dorazil),
        id_status = 10,
        updated_at = NOW()
        $marker_sql
        WHERE id = $id");
    if (!$ok) {
        return false;
    }

    mysqli_query($conn, "UPDATE pozadavky SET id_status = 10 WHERE id = $req_id");
    $check = mysqli_query($conn, "SELECT id FROM technologicke_testy WHERE id_nabidka = $id");
    if ($check && mysqli_num_rows($check) == 0) {
        mysqli_query($conn, "INSERT INTO technologicke_testy (id_nabidka) VALUES ($id)");
    }

    if (!$already || !$already_lab) {
        if ($early) {
            $d_fmt = date('j.n.Y', strtotime($today));
            zapis_do_historie(
                $conn,
                $req_id,
                $id,
                'status',
                "Mimo postup: vzorek dorazil předčasně ($d_fmt) → 3. sloupec (lab)",
                (string)$st,
                '10'
            );
        } else {
            zapis_do_historie($conn, $req_id, $id, 'status', 'Vzorek fyzicky dorazil → DORAZILO (lab)', (string)$st, '10');
        }
    }

    return ['advanced' => true, 'status' => 10, 'early' => $early];
}

/**
 * Po nahrání TDS ve stavu 3 automaticky předá kvalitě (12).
 * @return bool true pokud došlo k posunu
 */
function nabidka_auto_predani_kvalite_po_tds($conn, $id_nabidka) {
    $id = (int)$id_nabidka;
    if ($id <= 0) {
        return false;
    }
    $res = mysqli_query($conn, "SELECT id, id_pozadavek, id_status, seznam_souboru, pozadovane_mnozstvi
        FROM pozadavky_nabidky WHERE id = $id LIMIT 1");
    $row = $res ? mysqli_fetch_assoc($res) : null;
    if (!$row || (int)$row['id_status'] !== 3) {
        return false;
    }
    [$has_spec] = nabidka_parse_file_flags($row['seznam_souboru'] ?? '');
    if (!$has_spec) {
        return false;
    }
    if (!nabidkaMaCenuSchvalenouVyvojem($row['pozadovane_mnozstvi'] ?? '')) {
        return false;
    }

    $ok = mysqli_query($conn, "UPDATE pozadavky_nabidky SET id_status = 12, updated_at = NOW() WHERE id = $id AND id_status = 3");
    if (!$ok || mysqli_affected_rows($conn) < 1) {
        return false;
    }
    $req_id = (int)$row['id_pozadavek'];
    mysqli_query($conn, "UPDATE pozadavky SET id_status = 3 WHERE id = $req_id");
    zapis_do_historie($conn, $req_id, $id, 'status', 'TDS nahráno → automaticky předáno kvalitě', '3', '12');

    if (!function_exists('sendTelegram')) {
        include_once(__DIR__ . '/telegram.php');
    }
    if (function_exists('sendTelegram')) {
        $info_q = mysqli_query($conn, "SELECT s.nazev AS sur_nazev, d.nazev AS dod_nazev
            FROM pozadavky_nabidky pn
            JOIN pozadavky p ON pn.id_pozadavek = p.id
            JOIN suroviny s ON p.id_surovina = s.id
            LEFT JOIN dodavatele d ON pn.id_dodavatel = d.id
            WHERE pn.id = $id");
        if ($info_q && $info_r = mysqli_fetch_assoc($info_q)) {
            $sur = htmlspecialchars($info_r['sur_nazev']);
            $dod = htmlspecialchars($info_r['dod_nazev'] ?: 'Neznámý dodavatel');
            $kdo = htmlspecialchars($_SESSION['username'] ?? 'systém');
            $is_dev = (!empty($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], 'dev-vzorky') !== false);
            $base_url = $is_dev ? 'https://docs.lifefood.eu/dev-vzorky' : 'https://docs.lifefood.eu/vzorky';
            $link = "\n\n👉 <a href='" . $base_url . "/index.php?Pozadavek=1&req_id=" . $req_id . "'>Otevřít detail</a>";
            $msg = "🔍 <b>KVALITA: Čeká se na kontrolu dokumentů</b>\n<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<b>Posunul/a:</b> $kdo (auto po TDS)";
            sendTelegram($msg . $link, 'kvalita');
        }
    }
    return true;
}

function nabidka_workflow_step_done($step_id, $st, $rank, $has_spec, $has_lab, $cena, $cena_ok_qty, $has_vzorek_dorazil = false, $coa_ok = false) {
    switch ($step_id) {
        case 'tds':     return $has_spec;
        case 'cena':    return $cena > 0;
        case 'cena_ok': return $cena_ok_qty !== null || $rank >= 40;
        case 'kvalita': return $rank >= 50;
        case 'nutri':   return $rank >= 60;
        case 'vzorek':  return $has_vzorek_dorazil || $rank >= 80;
        case 'coa':     return $has_lab && $coa_ok;
        case 'test':    return (int)$st === 6;
        default:        return false;
    }
}

function nabidka_hex_to_rgba($hex, $alpha = 0.08) {
    $hex = ltrim((string)$hex, '#');
    if (strlen($hex) !== 6 || !ctype_xdigit($hex)) {
        return 'rgba(108,117,125,' . (float)$alpha . ')';
    }
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    return 'rgba(' . $r . ',' . $g . ',' . $b . ',' . (float)$alpha . ')';
}

/** Barvy karty / řádku stepperu — stejná logika jako rd-offer-card v detailu. */
function nabidka_offer_card_colors(array $off) {
    $st = (int)($off['id_status'] ?? 0);
    $is_ko = nabidkaJeZamitnuta($st);
    $is_frozen = nabidkaJeOdlozena($st);
    $accent = $off['barva_hex'] ?? '#ccc';
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $accent)) {
        $accent = '#ccc';
    }

    $bg = nabidka_hex_to_rgba($accent, 0.09);
    $opacity = '1';
    if ($is_ko) {
        $bg = '#fafafa';
        $opacity = '0.75';
    } elseif ($is_frozen) {
        $bg = '#f4f6f8';
        $accent = '#95a5a6';
        $opacity = '0.75';
    }

    return [
        'accent' => $accent,
        'bg' => $bg,
        'opacity' => $opacity,
    ];
}

/**
 * Stav kroků jedné nabídky pro stepper v detailu.
 * @return array{mode:string,steps:array,subtitle:string}
 */
function nabidka_workflow_for_offer(array $off) {
    $st = (int)($off['id_status'] ?? 0);
    [$has_spec, $has_lab] = nabidka_parse_file_flags($off['seznam_souboru'] ?? '');
    $cena = (float)($off['cena_nabidka'] ?? 0);
    $cena_ok_qty = formatPozadovaneMnozstvi($off['pozadovane_mnozstvi'] ?? '');
    $rank = nabidka_workflow_status_rank($st);
    $delegace = function_exists('wf_delegace_is_active') && wf_delegace_is_active($off);

    if (nabidkaJeZamitnuta($st)) {
        $mode = 'ko';
    } elseif (nabidkaJeOdlozena($st)) {
        $mode = 'led';
    } else {
        $mode = 'active';
    }

    $has_vzorek = nabidkaMaVzorekDorazeny($off);
    $coa_ok = array_key_exists('coa_schvaleno', $off) ? !empty($off['coa_schvaleno']) : $has_lab;
    $steps_out = [];
    $found_current = false;
    foreach (nabidka_workflow_step_defs() as $def) {
        $done = nabidka_workflow_step_done($def['id'], $st, $rank, $has_spec, $has_lab, $cena, $cena_ok_qty, $has_vzorek, $coa_ok);
        $state = 'pending';

        if ($mode === 'ko') {
            $state = $done ? 'done' : ($found_current ? 'pending' : 'ko');
            if ($state === 'ko') $found_current = true;
        } elseif ($mode === 'led') {
            $state = $done ? 'done' : ($found_current ? 'pending' : 'led');
            if ($state === 'led') $found_current = true;
        } elseif ($done) {
            $state = 'done';
        } elseif (!$found_current) {
            $state = $delegace ? 'delegated' : 'current';
            $found_current = true;
        }

        if ($def['id'] === 'coa' && $mode === 'active' && $rank >= 70 && $state === 'pending') {
            if (!$has_lab || !$coa_ok) {
                $state = 'warn';
            }
        }

        $steps_out[] = array_merge($def, ['state' => $state]);
    }

    $dod = $off['dodavatel_nazev'] ?? 'Dodavatel';
    $subtitle = '';
    if ($mode === 'ko') {
        $subtitle = 'zamítnuto';
    } elseif ($mode === 'led') {
        $subtitle = 'k ledu';
    } elseif ($st == 2) {
        $subtitle = $delegace
            ? '↪ ' . wf_delegace_dept_label($off['wf_delegace_komu'] ?? '')
            : 'čeká CENA OK';
    } elseif ($st == STATUS_VZOREK_MA) {
        $subtitle = 'vzorek máme';
    } elseif ($st == STATUS_NABIDKA_BEZ_CENY) {
        $subtitle = 'bez ceny';
    } elseif ($cena_ok_qty !== null) {
        $subtitle = $cena_ok_qty;
    } elseif (nabidkaPotrebujePoptavku($st)) {
        $subtitle = '⚠ nezadáno';
    } else {
        $subtitle = $off['status_nazev'] ?? '';
    }

    return [
        'mode' => $mode,
        'steps' => $steps_out,
        'subtitle' => $subtitle,
        'dodavatel' => $dod,
        'offer_id' => (int)($off['id'] ?? 0),
        'colors' => nabidka_offer_card_colors($off),
    ];
}

/** HTML matice kroků (fialový panel v detailu požadavku). */
function render_detail_workflow_matrix(array $offers) {
    $cols = [];
    foreach ($offers as $off) {
        if (empty($off['id'])) continue;
        $cols[] = nabidka_workflow_for_offer($off);
    }

    if (empty($cols)) {
        return '<span class="text-muted">Zatím žádná nabídka.</span>';
    }

    $html = '<div class="rd-wf-matrix">';
    foreach ($cols as $col) {
        $mode = $col['mode'];
        $row_class = 'rd-wf-row rd-wf-row-accent';
        if ($mode === 'ko') $row_class .= ' rd-wf-row-ko';
        elseif ($mode === 'led') $row_class .= ' rd-wf-row-led';

        $c = $col['colors'];
        $row_style = 'border-left-color:' . htmlspecialchars($c['accent']) . ';'
            . 'background:' . htmlspecialchars($c['bg']) . ';'
            . 'opacity:' . htmlspecialchars($c['opacity']) . ';';

        $html .= '<div class="' . $row_class . '" style="' . $row_style . '" title="#' . $col['offer_id'] . '">';
        $html .= '<div class="rd-wf-row-head">';
        $html .= '<strong class="rd-wf-row-name">' . htmlspecialchars($col['dodavatel']) . '</strong>';
        $sub_class = 'rd-wf-row-sub';
        if ($col['subtitle'] === '⚠ nezadáno') $sub_class .= ' text-danger';
        elseif ($mode === 'ko') $sub_class .= ' text-danger';
        elseif ($mode === 'led') $sub_class .= ' text-muted';
        $html .= '<span class="' . $sub_class . '">' . htmlspecialchars($col['subtitle']) . '</span>';
        $html .= '</div>';

        $html .= '<div class="rd-wf-track">';
        $step_count = count($col['steps']);
        foreach ($col['steps'] as $i => $step) {
            $tip = $step['title'];
            if ($step['state'] === 'delegated') {
                $tip .= ' · odbočka';
            } elseif ($step['state'] === 'warn') {
                $tip .= ' · chybí COA';
            } elseif ($step['state'] === 'ko') {
                $tip .= ' · KO';
            } elseif ($step['state'] === 'led') {
                $tip .= ' · odloženo';
            }
            $html .= '<div class="rd-wf-step rd-wf-step-' . htmlspecialchars($step['state']) . '" title="' . htmlspecialchars($tip) . '">';
            $html .= '<span class="rd-wf-step-icon"><i class="glyphicon ' . htmlspecialchars($step['icon']) . '"></i></span>';
            $html .= '<span class="rd-wf-step-label">' . htmlspecialchars($step['label']) . '</span>';
            $html .= '</div>';
            if ($i < $step_count - 1) {
                $conn_class = 'rd-wf-connector';
                if ($step['state'] === 'done') {
                    $conn_class .= ' rd-wf-connector-done';
                }
                $html .= '<span class="' . $conn_class . '"></span>';
            }
        }
        $html .= '</div></div>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * Shrnutí poptávek vývoje z pole nabídek (včetně chybějících hodnot).
 */
function summarizePoptavkyVyvoje($offers) {
    $lines = [];
    foreach ($offers as $off) {
        if (empty($off['id'])) continue;
        $st = (int)($off['id_status'] ?? 0);
        if (in_array($st, [5, 7, STATUS_NABIDKA_ODLOZENO], true)) continue;

        $dod = htmlspecialchars($off['dodavatel_nazev'] ?? 'Dodavatel');
        $qty = formatPozadovaneMnozstvi($off['pozadovane_mnozstvi'] ?? '');

        if ($st == 2) {
            if (function_exists('wf_delegace_is_active') && wf_delegace_is_active($off)) {
                $komu = wf_delegace_dept_label($off['wf_delegace_komu'] ?? '');
                $lines[] = "<strong>$dod</strong>: <span class='text-warning'>↪ řeší $komu</span>";
            } else {
                $lines[] = "<strong>$dod</strong>: <span class='text-muted'>čeká na CENA OK</span>";
            }
        } elseif ($st == STATUS_NABIDKA_BEZ_CENY) {
            $lines[] = "<strong>$dod</strong>: <span class='text-muted'>bez ceny</span>";
        } elseif ($qty !== null) {
            $lines[] = "<strong>$dod</strong>: " . htmlspecialchars($qty);
        } elseif (nabidkaPotrebujePoptavku($st)) {
            $lines[] = "<strong>$dod</strong>: <span class='text-danger'>⚠ nezadáno</span>";
        }
    }
    return $lines;
}

function renderBadges($row) {
    if (isset($row['priorita']) && $row['priorita'] == 1) {
        echo '<span class="badge-modern badge-urgent"><i class="glyphicon glyphicon-flash"></i> URGENTNÍ</span>';
    }
    if (isset($row['bio']) && $row['bio'] == 1) {
        echo '<span class="badge-modern badge-bio"><i class="glyphicon glyphicon-leaf"></i> BIO</span>';
    }
    if (isset($row['vegan']) && $row['vegan'] == 1) {
        echo '<span class="badge-modern badge-vegan"><i class="glyphicon glyphicon-apple"></i> Vegan</span>';
    }
    if (isset($row['bezlepek']) && $row['bezlepek'] == 1) {
        echo '<span class="badge-modern badge-bezlepek"><i class="glyphicon glyphicon-grain"></i> Bezlepek</span>';
    }
    if (isset($row['kosher']) && $row['kosher'] == 1) {
        echo '<span class="badge-modern badge-kosher">Kosher</span>';
    }
    if (isset($row['halal']) && $row['halal'] == 1) {
        echo '<span class="badge-modern badge-halal">Halal</span>';
    }
}
// =========================================================================
// UNIVERZÁLNÍ ZÁPIS DO HISTORIE POŽADAVKU (UNIFIED TIMELINE)
// =========================================================================
function zapis_do_historie($conn, $id_pozadavek, $id_nabidka, $typ_zaznamu, $text_hodnota = '', $stara_hodnota = '', $nova_hodnota = '') {
    $id_user = $_SESSION['uid'] ?? 0;
    $jmeno = is_array($_SESSION['username']) ? $_SESSION['username'][0] : ($_SESSION['username'] ?? 'Systém');

    // Ochrana proti SQL injection
    $text_db = mysqli_real_escape_string($conn, $text_hodnota);
    $stara_db = mysqli_real_escape_string($conn, $stara_hodnota);
    $nova_db = mysqli_real_escape_string($conn, $nova_hodnota);

    $sql = "INSERT INTO historie_pozadavku 
            (id_pozadavek, id_nabidka, typ_zaznamu, id_user, jmeno_user, text_hodnota, stara_hodnota, nova_hodnota) 
            VALUES 
            ($id_pozadavek, $id_nabidka, '$typ_zaznamu', $id_user, '$jmeno', '$text_db', '$stara_db', '$nova_db')";

    mysqli_query($conn, $sql);
}
// =========================================================================
// POMOCNÉ FUNKCE PRO CELÝ SYSTÉM
// =========================================================================

// Vypočítá kontrastní barvu textu (bílá/tmavá) k libovolnému pozadí
function getContrastColor($hexcolor) {
    $hexcolor = trim($hexcolor, '#');
    if (strlen($hexcolor) == 3) {
        $r = hexdec(substr($hexcolor,0,1).substr($hexcolor,0,1));
        $g = hexdec(substr($hexcolor,1,1).substr($hexcolor,1,1));
        $b = hexdec(substr($hexcolor,2,1).substr($hexcolor,2,1));
    } else {
        $r = hexdec(substr($hexcolor,0,2));
        $g = hexdec(substr($hexcolor,2,2));
        $b = hexdec(substr($hexcolor,4,2));
    }
    $yiq = (($r*299)+($g*587)+($b*114))/1000;
    return ($yiq >= 140) ? '#2c3e50' : '#ffffff';
}

// Vygeneruje hotový HTML štítek statusu přímo z číselníku v databázi
function getStatusHtml($conn, $status_id) {
    static $status_cache = null;

    // Načteme číselník jen jednou při prvním zavolání, pak už to jede z paměti (cache)
    if ($status_cache === null) {
        $status_cache = [];
        $res = mysqli_query($conn, "SELECT id, nazev, barva_hex FROM ciselnik_statusu");
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $status_cache[(int)$row['id']] = $row;
            }
        }
    }

    $id = (int)$status_id;
    if (isset($status_cache[$id])) {
        $bg = htmlspecialchars($status_cache[$id]['barva_hex']);
        $name = htmlspecialchars($status_cache[$id]['nazev']);
        $color = getContrastColor($bg);
        return '<span class="badge" style="background-color: ' . $bg . '; color: ' . $color . ';">' . $name . '</span>';
    }

    return '<span class="badge" style="background-color: #999;">Neznámý stav</span>';
}
// =========================================================================
// VYKRESLENÍ JEDNOHO ŘÁDKU HISTORIE (DRY PRINCIP)
// =========================================================================
function renderHistoryRow($h, $is_adm, $current_uid) {
    $is_system = !in_array($h['typ_zaznamu'], ['komentar', 'komentar_urgentni']);
    $is_urgent_msg = ($h['typ_zaznamu'] === 'komentar_urgentni');
    $is_mine = ($current_uid > 0 && $h['id_user'] == $current_uid);
    $can_delete = ($is_mine || $is_adm);

    // Ikony podle typu záznamu
    $icon = 'glyphicon-cog text-muted';
    if ($h['typ_zaznamu'] == 'prirazeni') $icon = 'glyphicon-briefcase text-info';
    if ($h['typ_zaznamu'] == 'urgence') $icon = 'glyphicon-flash text-warning';
    if ($h['typ_zaznamu'] == 'poptavka') $icon = 'glyphicon-scale text-info';
    if ($h['typ_zaznamu'] == 'zalozeni') $icon = 'glyphicon-plus text-success';
    if ($h['typ_zaznamu'] == 'soubor') $icon = 'glyphicon-file text-info';
    if ($h['typ_zaznamu'] == 'workflow_delegace') $icon = 'glyphicon-share-alt text-warning';
    if ($h['typ_zaznamu'] == 'status') {
        if (in_array($h['nova_hodnota'], ['5', '7'])) $icon = 'glyphicon-ban-circle text-danger';
        elseif (in_array($h['nova_hodnota'], ['6', '8'])) $icon = 'glyphicon-ok-sign text-success';
        else $icon = 'glyphicon-share-alt text-primary';
    }
    if (!$is_system) {
        $icon = $is_urgent_msg ? 'glyphicon-exclamation-sign text-danger' : 'glyphicon-pencil text-primary';
    }

    // Přiřazení čistých CSS tříd místo inline stylů
    $row_class = $is_system ? 'sys-text' : 'usr-text';
    if (isset($h['skryto']) && $h['skryto'] == 1) {
        $row_class .= ' is-hidden';
        $is_hidden = true;
    } else {
        $is_hidden = false;
    }

    $text_class = $is_urgent_msg ? 'history-urgent-text' : '';

    ?>
    <div class="history-row <?= $row_class ?>">
        <i class="glyphicon <?= $icon ?> history-row-icon"></i>
        [<?= htmlspecialchars($h['jmeno_user']) ?> - <?= date('j.n. H:i', strtotime($h['vytvoreno'])) ?>]
        <?= $is_hidden ? '<b class="text-danger" style="text-decoration: none;">(SKRYTO)</b>' : '' ?>:

        <span class="<?= $text_class ?>" id="comment_text_<?= $h['id'] ?>"><?= nl2br(htmlspecialchars($h['text_hodnota'])) ?></span>

        <?php if ($can_delete && !$is_hidden): ?>
            <span class="history-actions">
                <?php if (!$is_system): ?>
                    <i class="glyphicon glyphicon-pencil text-primary history-action-btn btn-edit-history" data-id="<?= $h['id'] ?>" data-text="<?= htmlspecialchars($h['text_hodnota'], ENT_QUOTES) ?>" title="Upravit poznámku"></i>
                <?php endif; ?>
                <i class="glyphicon glyphicon-remove text-danger history-action-btn btn-delete-history" data-id="<?= $h['id'] ?>" title="Skrýt záznam"></i>
            </span>
        <?php endif; ?>
    </div>
    <?php
}

/**
 * Rychlý souhrn požadavku pro hover u názvu na plachtě.
 * $hist_req = historie požadavku; $hist_off_map = historie nabídek [id_nabidka => rows]
 */
function req_card_summary_html($conn, array $row, array $hist_req = [], array $hist_off_map = []) {
    $rid = (int)($row['id'] ?? 0);
    $date_created = !empty($row['datumPozadavek']) ? strtotime($row['datumPozadavek']) : false;

    $zadavatel = '';
    if (!empty($hist_req)) {
        foreach (array_reverse($hist_req) as $hr) {
            if (($hr['typ_zaznamu'] ?? '') === 'zalozeni') {
                $zadavatel = trim((string)($hr['jmeno_user'] ?? ''));
                break;
            }
        }
        if ($zadavatel === '') {
            foreach (array_reverse($hist_req) as $hr) {
                $jn = trim((string)($hr['jmeno_user'] ?? ''));
                if ($jn !== '') {
                    $zadavatel = $jn;
                    break;
                }
            }
        }
    }

    $nakup = trim((string)($row['nakupci_jmeno'] ?? ''));
    $req_st = (int)($row['id_status'] ?? 0);
    $req_st_label = '';
    if (in_array($req_st, [5, 7, 8], true)) {
        $req_st_label = strip_tags(getStatusHtml($conn, $req_st));
        if ($req_st_label === '') {
            $req_st_label = $req_st === 8 ? 'K ledu' : ($req_st === 7 ? 'Zrušeno' : 'KO');
        }
    }

    $certs = [];
    if (!empty($row['bio'])) $certs[] = 'BIO';
    if (!empty($row['vegan'])) $certs[] = 'Vegan';
    if (!empty($row['bezlepek'])) $certs[] = 'Bezlepek';
    if (!empty($row['kosher'])) $certs[] = 'Kosher';
    if (!empty($row['halal'])) $certs[] = 'Halal';

    $offers = is_array($row['nabidky_pole'] ?? null) ? $row['nabidky_pole'] : [];
    $off_lines = [];
    $led_n = 0;
    $ko_n = 0;
    foreach ($offers as $off) {
        if (empty($off['id'])) continue;
        $st = (int)($off['id_status'] ?? 0);
        $dod = trim((string)($off['dodavatel_nazev'] ?? ('#' . (int)$off['id'])));
        $st_html = getStatusHtml($conn, $st);
        if (function_exists('nabidkaJeOdlozena') && nabidkaJeOdlozena($st)) {
            $led_n++;
        }
        if (function_exists('nabidkaJeZamitnuta') && nabidkaJeZamitnuta($st)) {
            $ko_n++;
        }
        $off_dor = trim((string)($off['predpokladane_doruceni'] ?? ''));
        if ($off_dor === '0000-00-00') {
            $off_dor = '';
        }
        $off_lines[] = '<li><b>' . htmlspecialchars($dod) . '</b> '
            . '<span class="text-muted">#' . (int)$off['id'] . '</span> '
            . $st_html
            . ($off_dor !== '' ? ' · <span class="text-muted">dor. ' . date('j.n.Y', strtotime($off_dor)) . '</span>' : '')
            . '</li>';
    }

    // Poslední zmínky o ledu / odložení z historie
    $led_notes = [];
    $scan = $hist_req;
    foreach ($offers as $off) {
        $oid = (int)($off['id'] ?? 0);
        if ($oid > 0 && !empty($hist_off_map[$oid]) && is_array($hist_off_map[$oid])) {
            foreach ($hist_off_map[$oid] as $h) {
                $scan[] = $h;
            }
        }
    }
    foreach ($scan as $h) {
        $txt = (string)($h['text_hodnota'] ?? '');
        $low = mb_strtolower($txt, 'UTF-8');
        if (strpos($low, 'ledu') === false && strpos($low, 'odlož') === false && strpos($low, 'odloz') === false) {
            continue;
        }
        $when = !empty($h['vytvoreno']) ? date('j.n.Y', strtotime($h['vytvoreno'])) : '';
        $who = trim((string)($h['jmeno_user'] ?? ''));
        $snip = trim(preg_replace('/\s+/', ' ', $txt));
        if (mb_strlen($snip, 'UTF-8') > 90) {
            $snip = mb_substr($snip, 0, 87, 'UTF-8') . '…';
        }
        $led_notes[] = ($when !== '' ? $when . ' · ' : '')
            . ($who !== '' ? htmlspecialchars($who) . ': ' : '')
            . htmlspecialchars($snip);
        if (count($led_notes) >= 3) {
            break;
        }
    }

    $dor = '';
    foreach ($offers as $off) {
        if (empty($off['id'])) {
            continue;
        }
        $st = (int)($off['id_status'] ?? 0);
        if (function_exists('nabidkaJeSkryta') && nabidkaJeSkryta($st)) {
            continue;
        }
        $cand = trim((string)($off['predpokladane_doruceni'] ?? ''));
        if ($cand === '' || $cand === '0000-00-00') {
            continue;
        }
        if ($dor === '' || strcmp($cand, $dor) < 0) {
            $dor = $cand;
        }
    }

    ob_start();
    ?>
    <div class="req-sum-inner">
        <div class="req-sum-head">
            <strong><?= htmlspecialchars($row['surovina_nazev'] ?? '') ?></strong>
            <span class="text-muted">#<?= $rid ?></span>
        </div>
        <ul class="req-sum-list">
            <li><span class="req-sum-k">Zadal</span>
                <?= $zadavatel !== '' ? htmlspecialchars($zadavatel) : '<span class="text-muted">—</span>' ?>
            </li>
            <li><span class="req-sum-k">Kdy</span>
                <?= $date_created ? date('j.n.Y H:i', $date_created) : '—' ?>
            </li>
            <li><span class="req-sum-k">Nákup</span>
                <?= $nakup !== '' ? htmlspecialchars($nakup) : '<em class="text-muted">volné</em>' ?>
            </li>
            <?php if ($req_st_label !== ''): ?>
                <li><span class="req-sum-k">Stav</span> <?= htmlspecialchars($req_st_label) ?></li>
            <?php endif; ?>
            <?php if (!empty($row['priorita'])): ?>
                <li><span class="req-sum-k">Priorita</span> <span class="text-danger">URGENT</span></li>
            <?php endif; ?>
            <?php if ($certs): ?>
                <li><span class="req-sum-k">Cert.</span> <?= htmlspecialchars(implode(', ', $certs)) ?></li>
            <?php endif; ?>
            <?php if (!empty($row['zakaznici_seznam'])): ?>
                <li><span class="req-sum-k">Zákazník</span> <?= htmlspecialchars($row['zakaznici_seznam']) ?></li>
            <?php endif; ?>
            <?php if (!empty($row['produkty_seznam'])): ?>
                <li><span class="req-sum-k">Produkt</span> <?= htmlspecialchars($row['produkty_seznam']) ?></li>
            <?php endif; ?>
            <?php
            $qty = function_exists('formatPozadavekMnozstvi') ? formatPozadavekMnozstvi($row) : '';
            if ($qty !== '' && $qty !== null): ?>
                <li><span class="req-sum-k">Množství</span> <?= htmlspecialchars($qty) ?></li>
            <?php endif; ?>
            <?php if ($dor !== ''): ?>
                <li><span class="req-sum-k">Dor. nejdřív</span> <?= date('j.n.Y', strtotime($dor)) ?></li>
            <?php endif; ?>
            <li><span class="req-sum-k">Nabídky</span>
                <?= count($off_lines) ?>
                <?php if ($led_n > 0): ?> · <span class="text-warning"><?= (int)$led_n ?> na ledu</span><?php endif; ?>
                <?php if ($ko_n > 0): ?> · <span class="text-muted"><?= (int)$ko_n ?> KO</span><?php endif; ?>
            </li>
        </ul>
        <?php if ($off_lines): ?>
            <ul class="req-sum-offers"><?= implode('', array_slice($off_lines, 0, 6)) ?></ul>
            <?php if (count($off_lines) > 6): ?>
                <div class="text-muted req-sum-more">+<?= count($off_lines) - 6 ?> další</div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($led_notes): ?>
            <div class="req-sum-led">
                <div class="req-sum-led-h"><i class="glyphicon glyphicon-pause"></i> Led / odložení</div>
                <?php foreach ($led_notes as $ln): ?>
                    <div class="req-sum-led-row"><?= $ln ?></div>
                <?php endforeach; ?>
            </div>
        <?php elseif ($led_n > 0): ?>
            <div class="req-sum-led">
                <div class="req-sum-led-h"><i class="glyphicon glyphicon-pause"></i> <?= (int)$led_n ?> nabídek na ledu</div>
            </div>
        <?php endif; ?>
        <?php
        $note = trim((string)($row['poznamka'] ?? ''));
        if ($note !== ''):
            $note_short = mb_strlen($note, 'UTF-8') > 140 ? mb_substr($note, 0, 137, 'UTF-8') . '…' : $note;
            ?>
            <div class="req-sum-note"><span class="req-sum-k">Zadání</span> <?= htmlspecialchars($note_short) ?></div>
        <?php endif; ?>
    </div>
    <?php
    return trim(ob_get_clean());
}
?>