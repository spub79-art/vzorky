<?php
/**
 * Krabice od bot — nerozklíčované fyzické vzorky u požadavku.
 */

function krabice_has_columns($conn) {
    if (!function_exists('pf_has_column')) {
        @include_once(__DIR__ . '/portfolio_helpers.php');
    }
    return function_exists('pf_has_column') && pf_has_column($conn, 'pozadavky', 'krabice_stav');
}

function krabice_sql_select($conn) {
    if (!krabice_has_columns($conn)) {
        return "NULL AS krabice_stav, NULL AS krabice_datum, NULL AS krabice_poznamka,
                NULL AS krabice_id_nabidka, NULL AS krabice_uzavreno,";
    }
    return "p.krabice_stav, p.krabice_datum, p.krabice_poznamka, p.krabice_id_nabidka, p.krabice_uzavreno,";
}

function krabice_je_aktivni(array $req) {
    return ($req['krabice_stav'] ?? '') === 'aktivni';
}

function krabice_count_aktivni($conn) {
    if (!krabice_has_columns($conn)) {
        return 0;
    }
    $q = mysqli_query($conn, "SELECT COUNT(*) AS c FROM pozadavky WHERE krabice_stav = 'aktivni'");
    $row = $q ? mysqli_fetch_assoc($q) : null;
    return (int)($row['c'] ?? 0);
}

/**
 * SQL fragment — aktivní krabice nepatří na nástěnku / do souhrnu (jen do Krabice od bot).
 * Použití: ... WHERE ... " . krabice_sql_exclude_aktivni($conn)
 */
function krabice_sql_exclude_aktivni($conn, $alias = 'p') {
    if (!krabice_has_columns($conn)) {
        return '';
    }
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias);
    if ($a === '') {
        $a = 'p';
    }
    return " AND ($a.krabice_stav IS NULL OR $a.krabice_stav <> 'aktivni')";
}

/** HTML panel v detailu požadavku. */
function render_krabice_panel(array $req, array $offers, array $perms) {
    if (($req['krabice_stav'] ?? '') === '') {
        return '';
    }

    $stav = $req['krabice_stav'];
    $datum = !empty($req['krabice_datum']) ? date('j.n.Y', strtotime($req['krabice_datum'])) : '—';
    $pozn = trim($req['krabice_poznamka'] ?? '');
    $is_vyvoj = !empty($perms['is_vyvoj']) || !empty($perms['is_adm']);
    $req_id = (int)$req['id'];

    $cls = 'rd-krabice-panel';
    $title = 'Krabice od bot';
    if ($stav === 'aktivni') {
        $cls .= ' rd-krabice-aktivni';
        $badge = '<span class="label label-warning">neznámý dodavatel</span>';
    } elseif ($stav === 'prirazeno') {
        $cls .= ' rd-krabice-prirazeno';
        $nid = (int)($req['krabice_id_nabidka'] ?? 0);
        $badge = '<span class="label label-success">přiřazeno' . ($nid ? ' → nab. #' . $nid : '') . '</span>';
    } else {
        $cls .= ' rd-krabice-vyrazeno';
        $badge = '<span class="label label-default">vyřazeno</span>';
    }

    $html = '<div class="' . $cls . '">';
    $html .= '<div class="rd-krabice-head"><i class="glyphicon glyphicon-inbox"></i> <strong>' . $title . '</strong> ' . $badge;
    $html .= ' <a href="index.php?Krabice=1" class="btn btn-xs btn-default" style="margin-left:6px;">Zobrazit krabici</a>';
    $html .= '</div>';
    $html .= '<div class="rd-krabice-body">';
    $html .= '<div>Dorazilo: <strong>' . htmlspecialchars($datum) . '</strong>';
    if ($pozn !== '') {
        $html .= ' · ' . htmlspecialchars($pozn);
    }
    $html .= '</div>';

    if ($stav === 'aktivni' && $is_vyvoj) {
        $html .= '<div class="rd-krabice-actions">';
        $active_offers = [];
        foreach ($offers as $off) {
            if (empty($off['id'])) continue;
            $st = (int)($off['id_status'] ?? 0);
            if (nabidkaJeZamitnuta($st) || nabidkaJeOdlozena($st)) continue;
            $active_offers[] = $off;
        }
        if (!empty($active_offers)) {
            $html .= '<select class="form-control input-sm rd-krabice-offer-select" style="max-width:220px;display:inline-block;width:auto;">';
            $html .= '<option value="">— přiřadit k nabídce —</option>';
            foreach ($active_offers as $off) {
                $html .= '<option value="' . (int)$off['id'] . '">'
                    . htmlspecialchars(($off['dodavatel_nazev'] ?? 'Dodavatel') . ' (#' . $off['id'] . ')')
                    . '</option>';
            }
            $html .= '</select> ';
            $html .= '<button type="button" class="btn btn-xs btn-success btn-krabice-assign" data-req="' . $req_id . '">'
                . '<i class="glyphicon glyphicon-link"></i> Přiřadit</button> ';
        } else {
            $html .= '<span class="text-muted" style="font-size:12px;">Zatím není nabídka k přiřazení.</span> ';
        }
        $html .= '<button type="button" class="btn btn-xs btn-default btn-krabice-discard" data-req="' . $req_id . '">'
            . '<i class="glyphicon glyphicon-trash"></i> Vyřadit</button>';
        $html .= '</div>';
    }

    $html .= '</div></div>';
    return $html;
}
