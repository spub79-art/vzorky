<?php
include_once("db_connect.php");
include_once("boardFunctions.php");
include_once("boardOfferRow.php");
include_once("krabice_helpers.php");
include_once(__DIR__ . '/historie_cteni_helpers.php');

@mysqli_query($conn, "SET SESSION group_concat_max_len = 10000");

$has_pozadavky_produkty = false;
$pp_check = @mysqli_query($conn, "SHOW TABLES LIKE 'pozadavky_produkty'");
if ($pp_check && mysqli_num_rows($pp_check) > 0) {
    $has_pozadavky_produkty = true;
}
$produkty_sql_extra = $has_pozadavky_produkty
    ? "(SELECT GROUP_CONCAT(CONCAT(COALESCE(zp.nazev, '—'), ' → ', pr.nazev) ORDER BY zp.nazev, pr.nazev SEPARATOR ' · ')
         FROM pozadavky_produkty pp
         JOIN produkty pr ON pp.id_produkt = pr.id AND pr.ukonceny = 0
         LEFT JOIN zakaznici zp ON pr.id_zakaznik = zp.id
         WHERE pp.id_pozadavek = p.id) AS produkty_seznam,
       (SELECT GROUP_CONCAT(pp.id_produkt ORDER BY pp.id_produkt SEPARATOR ',')
         FROM pozadavky_produkty pp
         JOIN produkty pr ON pp.id_produkt = pr.id AND pr.ukonceny = 0
         WHERE pp.id_pozadavek = p.id) AS produkty_ids,
       (SELECT MAX(pr.priorita)
         FROM pozadavky_produkty pp
         JOIN produkty pr ON pp.id_produkt = pr.id AND pr.ukonceny = 0
         WHERE pp.id_pozadavek = p.id) AS produkt_urgent,"
    : "NULL AS produkty_seznam, NULL AS produkty_ids, NULL AS produkt_urgent,";

if (!isset($can_nakup)) {
    include_once("permissions.php");
    $perms = loadSessionPermissions();
    $can_nakup = $perms['can_nakup'];
    $can_nakup_minus = $perms['can_nakup_minus'] ?? false;
    $can_claim_nakup = $perms['can_claim_nakup'];
    $current_uid = $perms['current_uid'];
}
if (!isset($can_nakup_minus)) {
    include_once("permissions.php");
    $can_nakup_minus = !empty(loadSessionPermissions()['can_nakup_minus']);
}
$is_adm = (!empty($_SESSION['adm']) && $_SESSION['adm'] == 1);
$is_orders = (!empty($_SESSION['orders']) && $_SESSION['orders'] == 1);
$is_vyvoj = (!empty($_SESSION['vyvoj']) && $_SESSION['vyvoj'] == 1);
$is_quality = (!empty($_SESSION['kvalita']) && $_SESSION['kvalita'] == 1);
$is_cumil = (!empty($_SESSION['cumil']) && $_SESSION['cumil'] == 1);
if (!isset($current_uid)) {
    $current_uid = (int)($_SESSION['uid'] ?? 0);
}
$users_tbl = defined('DB_TBL_USERS') ? DB_TBL_USERS : 'users';

$last_change_time = file_exists('last_change.txt') ? file_get_contents('last_change.txt') : time();

// ==============================================================================
// 1. ČISTÝ DOTAZ NA POŽADAVKY
// ==============================================================================
$sql_req = "SELECT p.*, s.nazev AS surovina_nazev, u_nak.jmeno AS nakupci_jmeno,
        $produkty_sql_extra
        (SELECT GROUP_CONCAT(z.nazev SEPARATOR ', ') 
         FROM pozadavky_zakaznici pz 
         JOIN zakaznici z ON pz.id_zakaznik = z.id 
         WHERE pz.id_pozadavek = p.id) as zakaznici_seznam,
         (SELECT GROUP_CONCAT(pz.id_zakaznik SEPARATOR ',') 
         FROM pozadavky_zakaznici pz 
         WHERE pz.id_pozadavek = p.id) as zakaznici_ids
        FROM pozadavky p 
        LEFT JOIN suroviny s ON p.id_surovina = s.id 
        LEFT JOIN $users_tbl u_nak ON p.id_nakupci = u_nak.id
        WHERE p.id_status != 6" . krabice_sql_exclude_aktivni($conn) . " ORDER BY p.datumPozadavek DESC";

$res_req = mysqli_query($conn, $sql_req);
$pozadavky = [];
$req_ids = [];

if ($res_req) {
    while ($row = mysqli_fetch_assoc($res_req)) {
        $row['nabidky_pole'] = [];
        $pozadavky[$row['id']] = $row;
        $req_ids[] = $row['id'];
    }
}

// ==============================================================================
// 2. ČISTÝ DOTAZ NA NABÍDKY (Asociativní pole!)
// ==============================================================================
if (!empty($req_ids)) {
    $ids_str = implode(',', $req_ids);
    $sql_off = "SELECT pn.*, d.nazev AS dodavatel_nazev, cs.barva_hex 
                FROM pozadavky_nabidky pn
                LEFT JOIN dodavatele d ON pn.id_dodavatel = d.id
                LEFT JOIN ciselnik_statusu cs ON pn.id_status = cs.id
                WHERE pn.id_pozadavek IN ($ids_str)";

    $res_off = mysqli_query($conn, $sql_off);
    $offs_flat = [];
    if ($res_off) {
        while ($off = mysqli_fetch_assoc($res_off)) {
            $offs_flat[] = $off;
        }
    }
    if (!empty($offs_flat) && function_exists('nabidka_brana_attach_many')) {
        include_once __DIR__ . '/nabidka_gates.php';
        $offs_flat = nabidka_brana_attach_many($conn, $offs_flat);
    }
    foreach ($offs_flat as $off) {
        $pozadavky[$off['id_pozadavek']]['nabidky_pole'][] = $off;
    }
}

$f1 = $f2 = $f3 = [];

$history_req = [];
$history_off = [];
$res_hist = mysqli_query($conn, "SELECT * FROM historie_pozadavku ORDER BY vytvoreno DESC");
if ($res_hist) {
    while ($h = mysqli_fetch_assoc($res_hist)) {
        // Pokud je záznam skrytý a uživatel NENÍ admin, rovnou ho přeskočíme
        if (isset($h['skryto']) && $h['skryto'] == 1 && !$is_adm) {
            continue;
        }

        if ($h['id_nabidka'] == 0) {
            $history_req[$h['id_pozadavek']][] = $h;
        } else {
            $history_off[$h['id_nabidka']][] = $h;
        }
    }
}

foreach ($pozadavky as $row) {
    $p1_active = $p2_active = $p3_active = $has_any_active = false;
    $p1_visible = $p2_visible = $p3_visible = false;

    // Odloženo nebo zrušeno
    $is_req_cancelled = in_array((int)$row['id_status'], [5, 7, 8]);
    $row['req_nab_led'] = 0;

    if (!empty($row['nabidky_pole'])) {
        foreach ($row['nabidky_pole'] as $pts) {
            if (empty($pts['id'])) continue;
            if (nabidkaJeOdlozena((int)$pts['id_status'])) {
                $row['req_nab_led']++;
            }
        }
        foreach ($row['nabidky_pole'] as $pts) {
            if (empty($pts['id'])) continue;

            $s_id = (int)$pts['id_status'];
            // KO / led neovlivňují zařazení do sloupců — jinak karta „protéká“ do 1. fáze
            // vedle aktivní nabídky (např. #66: jedna na ledu + jedna ve 2. fázi).
            if (nabidkaJeSkryta($s_id)) {
                continue;
            }
            $has_any_active = true;

            if (nabidkaJeVeFazi3($pts)) {
                $p3_active = true; $p3_visible = true;
            } elseif (in_array($s_id, nabidkaFaze2Statusy(), true)
                || (in_array($s_id, nabidkaFaze3Statusy(), true) && !nabidkaJeVeFazi3($pts))) {
                // 2. fáze včetně předčasného dorazení před KVALITA OK (nesmí do 3. sloupce)
                $p2_active = true; $p2_visible = true;
            } else {
                // bez ceny, cena ke schválení (2) i ostatní výběrové stavy → 1. fáze
                $p1_active = true; $p1_visible = true;
            }
        }
    }

    if (!$has_any_active) {
        $p1_active = true;
        $row['buyer_must_act'] = !$is_req_cancelled;
    } else {
        $row['buyer_must_act'] = false;
    }

    // Kam připojit KO/led řádky při zapnutém filtru (nejvyšší aktivní fáze)
    $row['led_attach_col'] = $p3_visible ? 3 : ($p2_visible ? 2 : 1);

    $visible_phases = ($p1_visible ? 1 : 0) + ($p2_visible ? 1 : 0) + ($p3_visible ? 1 : 0);
    $is_spread = ($visible_phases > 1);
    $row['color_bg'] = getUniqueColor($row['id'], $is_spread);

    if ($is_req_cancelled) {
        $f1[] = $row;
    } else {
        if ($p1_active) $f1[] = $row;
        if ($p2_active) $f2[] = $row;
        if ($p3_active) $f3[] = $row;
    }
}

$activity_map = historie_last_activity_map($history_req, $history_off);
historie_sort_column_by_activity($f1, $activity_map);
historie_sort_column_by_activity($f2, $activity_map);
historie_sort_column_by_activity($f3, $activity_map);

$hist_cteni = historie_load_cteni($conn, (int)$current_uid, array_keys($pozadavky));
$hist_unread_req = [];
$hist_unread_off = [];
foreach ($history_req as $rid => $rows) {
    $key = (int)$rid . ':0';
    $hist_unread_req[(int)$rid] = historie_thread_unread_count($rows, $hist_cteni[$key] ?? null, (int)$current_uid);
}
foreach ($history_off as $nid => $rows) {
    $rid = (int)($rows[0]['id_pozadavek'] ?? 0);
    $key = $rid . ':' . (int)$nid;
    $hist_unread_off[(int)$nid] = historie_thread_unread_count($rows, $hist_cteni[$key] ?? null, (int)$current_uid);
}
?>

<?php
$has_doruceni_col = false;
$doruceni_chk = @mysqli_query($conn, "SHOW COLUMNS FROM pozadavky_nabidky LIKE 'predpokladane_doruceni'");
if ($doruceni_chk && mysqli_num_rows($doruceni_chk) > 0) {
    $has_doruceni_col = true;
}
$ocekavane_vzorky = [];
if ($has_doruceni_col) {
    foreach ($pozadavky as $pr) {
        if (in_array((int)$pr['id_status'], [5, 6, 7, 8], true)) {
            continue;
        }
        if (empty($pr['nabidky_pole']) || !is_array($pr['nabidky_pole'])) {
            continue;
        }
        foreach ($pr['nabidky_pole'] as $off) {
            if (empty($off['id'])) {
                continue;
            }
            $dor = $off['predpokladane_doruceni'] ?? '';
            if ($dor === '' || $dor === '0000-00-00') {
                continue;
            }
            $st = (int)($off['id_status'] ?? 0);
            if (function_exists('nabidkaJeSkryta') && nabidkaJeSkryta($st)) {
                continue;
            }
            $ocekavane_vzorky[] = [
                'req_id' => (int)$pr['id'],
                'offer_id' => (int)$off['id'],
                'surovina_nazev' => $pr['surovina_nazev'] ?? '',
                'dodavatel_nazev' => $off['dodavatel_nazev'] ?? '',
                'predpokladane_doruceni' => $dor,
            ];
        }
    }
    usort($ocekavane_vzorky, function ($a, $b) {
        return strcmp($a['predpokladane_doruceni'], $b['predpokladane_doruceni']);
    });
}
$show_kvalita_fronta = !empty($is_quality) || !empty($is_adm);

// Fronta kvality — jen připravit data/funkce (shell až po ukotveném baru)
if ($show_kvalita_fronta) {
    include __DIR__ . '/listKvalitaFronta.php';
}
?>
<div id="board-action-bar">
    <div class="board-action-left">
        <?php if ($show_kvalita_fronta && function_exists('kvalita_render_view_toggle')) {
            kvalita_render_view_toggle();
        } ?>
    </div>
    <div class="board-action-right">
        <button type="button" id="btnStavBoard" class="btn btn-default btn-sm" style="font-weight:bold;" title="Provozní přehled fází a stavů">
            <i class="glyphicon glyphicon-stats"></i> Stav
        </button>
        <?php if (defined('IS_DEV') && IS_DEV): ?>
            <button type="button" id="btnWfMapa" class="btn btn-default btn-sm" style="font-weight:bold;" title="Mapa stavů workflow nabídky">
                <i class="glyphicon glyphicon-road"></i> Mapa
            </button>
        <?php endif; ?>
        <?php if ($has_doruceni_col): ?>
            <button type="button" id="btnOcekavaneVzorky" class="btn btn-default btn-sm" style="font-weight:bold;">
                <i class="glyphicon glyphicon-calendar"></i> Očekávané vzorky
                <?php if (!empty($ocekavane_vzorky)): ?>
                    <span class="badge" style="background:#e67e22;"><?= count($ocekavane_vzorky) ?></span>
                <?php endif; ?>
            </button>
        <?php endif; ?>
        <?php if ($can_nakup): ?>
            <button id="btnOpenExportModal" class="btn btn-primary btn-sm" style="font-weight: bold;">
                <i class="glyphicon glyphicon-list-alt"></i> Generátor "Co sháníme"
            </button>
        <?php endif; ?>
    </div>
</div>

<div class="modal fade" id="mStavBoard" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content modal-modern">
            <div class="modal-header modal-header-modern" style="background:#34495e;color:#fff;">
                <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;">&times;</button>
                <h4 class="modal-title"><i class="glyphicon glyphicon-stats"></i> Stav nástěnky</h4>
            </div>
            <div class="modal-body modal-body-modern" id="mStavBoardBody">
                <p class="text-muted" style="margin:0;">Načítám…</p>
            </div>
        </div>
    </div>
</div>

<?php if (defined('IS_DEV') && IS_DEV):
    if (!function_exists('board_wf_mapa_render_legend')) {
        include_once __DIR__ . '/board_wf_mapa_helpers.php';
    }
    ?>
<div class="modal fade" id="mWfMapa" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-dialog-1400 wf-mapa-dialog" role="document">
        <div class="modal-content modal-modern">
            <div class="modal-header modal-header-modern" style="background:#6f42c1;color:#fff;">
                <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;">&times;</button>
                <h4 class="modal-title"><i class="glyphicon glyphicon-road"></i> Mapa stavů nabídky</h4>
            </div>
            <div class="modal-body modal-body-modern" id="mWfMapaBody">
                <?= board_wf_mapa_render_legend() ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($show_kvalita_fronta && function_exists('kvalita_render_shell')) {
    kvalita_render_shell();
} ?>

<?php if ($has_doruceni_col): ?>
<div class="modal fade" id="mOcekavaneVzorky" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content modal-modern">
            <div class="modal-header modal-header-modern" style="background:#f39c12;color:#fff;">
                <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;">&times;</button>
                <h4 class="modal-title"><i class="glyphicon glyphicon-calendar"></i> Očekávané vzorky</h4>
            </div>
            <div class="modal-body modal-body-modern">
                <?php if (empty($ocekavane_vzorky)): ?>
                    <p class="text-muted" style="margin:0;">Žádná nabídka nemá vyplněný termín doručení.</p>
                <?php else: ?>
                    <table class="table table-condensed" style="margin:0;font-size:13px;">
                        <thead>
                        <tr>
                            <th>Termín</th>
                            <th>Surovina / dodavatel</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($ocekavane_vzorky as $ov):
                            $ov_ts = strtotime($ov['predpokladane_doruceni']);
                            $ov_overdue = ($ov_ts && $ov_ts < strtotime('today'));
                            ?>
                            <tr<?= $ov_overdue ? ' style="background:#fdecea;"' : '' ?>>
                                <td style="white-space:nowrap;font-weight:bold;<?= $ov_overdue ? 'color:#c0392b;' : '' ?>">
                                    <?= date('j.n.Y', $ov_ts) ?>
                                </td>
                                <td>
                                    <strong>#<?= (int)$ov['req_id'] ?></strong>
                                    <?= htmlspecialchars($ov['surovina_nazev'] ?? '') ?>
                                    <div class="text-muted" style="font-size:11px;">
                                        nabídka #<?= (int)$ov['offer_id'] ?>
                                        · <?= htmlspecialchars($ov['dodavatel_nazev'] ?? '') ?>
                                    </div>
                                </td>
                                <td class="text-right">
                                    <button type="button" class="btn btn-xs btn-default btn-open-detail" data-id="<?= (int)$ov['req_id'] ?>" data-dismiss="modal">
                                        Detail
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="row" id="board-container">
    <?php
    $cols = [
        ['data'=>$f1, 't'=>'1. Fáze: Výběr', 'c'=>'info', 'id'=>1],
        ['data'=>$f2, 't'=>'2. Fáze: Dokumenty', 'c'=>'success', 'id'=>2],
        ['data'=>$f3, 't'=>'3. Fáze: Testování', 'c'=>'warning', 'id'=>3]
    ];

    foreach ($cols as $col): ?>
        <div class="col-lg-4 board-col">
            <div class="panel panel-<?= $col['c'] ?> board-panel">
                <div class="panel-heading board-panel-heading">
                    <b><?= $col['t'] ?></b>
                    <span class="badge pull-right">
                        <?php
                        $active_count = 0;
                        foreach($col['data'] as $item) {
                            if (!in_array((int)$item['id_status'], [5, 7, 8])) $active_count++;
                        }
                        echo $active_count;
                        ?>
                    </span>
                </div>
                <div class="panel-body board-panel-body">
                    <?php foreach ($col['data'] as $row):
                        $is_total_cancel = in_array((int)$row['id_status'], [5, 7, 8]);
                        $is_postponed = ((int)$row['id_status'] == 8);

                        $all_offers_for_this = [];

                        if (!empty($row['nabidky_pole'])) {
                            $led_attach = (int)($row['led_attach_col'] ?? 1);
                            foreach($row['nabidky_pole'] as $pts) {
                                if (!empty($pts['id'])) {
                                    $s_id = (int)$pts['id_status'];
                                    $is_ko = nabidkaJeSkryta($s_id);

                                    $phase_of_offer = 1;
                                    if ($is_ko) {
                                        // Led/KO drží u karty v aktivním sloupci, ne ve fiktivní 1. fázi
                                        $phase_of_offer = $led_attach;
                                    } elseif (nabidkaJeVeFazi3($pts)) {
                                        $phase_of_offer = 3;
                                    } elseif (in_array($s_id, nabidkaFaze2Statusy(), true)
                                        || (in_array($s_id, nabidkaFaze3Statusy(), true) && !nabidkaJeVeFazi3($pts))) {
                                        $phase_of_offer = 2;
                                    } elseif (in_array($s_id, nabidkaFaze1Statusy(), true)) {
                                        $phase_of_offer = 1;
                                    }

                                    if ($is_total_cancel && $col['id'] == 1) {
                                        $all_offers_for_this[] = $pts;
                                    } elseif (!$is_total_cancel && $phase_of_offer == $col['id']) {
                                        $all_offers_for_this[] = $pts;
                                    }
                                }
                            }
                        }

                        if (empty($all_offers_for_this) && $col['id'] != 1) {
                            continue;
                        }

                        $is_urgent = ($row['buyer_must_act'] && $can_nakup && $col['id'] == 1 && !$is_total_cancel);

                        $id_nakupci = (int)($row['id_nakupci'] ?? 0);
                        $nakupci_jmeno = trim($row['nakupci_jmeno'] ?? '');
                        $is_my_nakup_req = ($id_nakupci > 0 && $id_nakupci === $current_uid);

                        $is_grey = ($row['color_bg'] == '#e2e6ea');
                        if (!$is_grey) {
                            list($r, $g, $b) = sscanf($row['color_bg'], "#%02x%02x%02x");
                            $card_bg = $is_total_cancel ? '#f9f9f9' : "rgba($r, $g, $b, 0.08)";
                        } else {
                            $card_bg = $is_total_cancel ? '#f9f9f9' : '#fafafa';
                        }

                        $border_top_color = $is_total_cancel ? '#ccc' : ($is_grey ? '#d1d5da' : $row['color_bg']);

                        // offer-rejected = schování za filtr KO/Led. Jen když je k ledu/KO CELÝ požadavek.
                        // Když nákup odloží poslední nabídku, požadavek zůstává aktivní (buyer_must_act).
                        $card_classes = "req-card " . ($is_urgent ? 'req-card-urgent needs-my-action ' : '');
                        if ($is_total_cancel) {
                            $card_classes .= ' offer-rejected';
                        } elseif (!empty($row['buyer_must_act']) && $col['id'] == 1 && !$is_urgent) {
                            // Vývoj / ostatní: karta zůstane vidět jako „čeká na novou nabídku“
                            $card_classes .= ' needs-new-offer';
                        }

                        $status_class = $is_postponed ? 'is-postponed' : ($is_total_cancel ? 'is-cancelled' : 'is-active');
                        $badge_text_color = getContrastColor($row['color_bg']);
                        $unread_req = (int)($hist_unread_req[(int)$row['id']] ?? 0);
                        $unread_card = $unread_req;
                        foreach ($all_offers_for_this as $pt_u) {
                            $unread_card += (int)($hist_unread_off[(int)$pt_u['id']] ?? 0);
                        }
                        if ($unread_card > 0) {
                            $card_classes .= ' has-unread-chat';
                        }
                        ?>

                        <div class="<?= $card_classes ?>" data-req-id="<?= $row['id'] ?>" data-req-name="<?= htmlspecialchars(strtolower($row['surovina_nazev'])) ?>" data-urgent="<?= $row['priorita'] ?>" data-nakupci-id="<?= $id_nakupci ?>" style="background-color: <?= $card_bg ?>; border-top-color: <?= $border_top_color ?>;">

                            <div class="req-header">
                                <div class="req-title-row btn-open-detail hover-text-primary" data-id="<?= $row['id'] ?>">

                                    <?php
                                    $date_created = strtotime($row['datumPozadavek']);
                                    $diff_hours = (time() - $date_created) / 3600;

                                    $aging_style = "";
                                    $aging_icon = "";

                                    if (!$is_total_cancel) {
                                        if ($diff_hours > 100) {
                                            $aging_style = "color: #d9534f; font-weight: bold;";
                                            $aging_icon = " <span title='Více než 100h v procesu!'>🔥</span>";
                                        } elseif ($diff_hours > 72) {
                                            $aging_style = "color: #f0ad4e;";
                                        }
                                    }
                                    ?>
                                    <?php
                                    $req_sum_html = req_card_summary_html(
                                        $conn,
                                        $row,
                                        $history_req[$row['id']] ?? [],
                                        $history_off
                                    );
                                    ?>
                                    <span class="req-title-hover">
                                        <strong class="req-title <?= $status_class ?>" style="<?= $aging_style ?>">
                                            <?= htmlspecialchars($row['surovina_nazev']) ?>
                                            <span class="text-muted" style="font-weight:normal; font-size: 11px; margin-left: 5px; <?= $aging_style ? 'color:inherit;' : '' ?>">
                                                (<?= date('j.n.', $date_created) ?>)
                                            </span>
                                            <?= $aging_icon ?>
                                        </strong>
                                        <span class="req-summary-src" hidden><?= $req_sum_html ?></span>
                                    </span>

                                    <div class="req-actions" style="pointer-events: none;">
                                        <i class="glyphicon <?= ($row['priorita'] == 1) ? 'glyphicon-exclamation-sign text-danger' : 'glyphicon-unchecked text-muted' ?> btn-toggle-priority no-detail-trigger"
                                           style="pointer-events: auto; cursor:pointer; margin-right: 8px;"
                                           data-id="<?= $row['id'] ?>"
                                           data-prio="<?= $row['priorita'] ?>"
                                           title="Přepnout urgentní prioritu"></i>

                                        <?php if (!$is_total_cancel): ?>
                                            <i class="glyphicon glyphicon-flash text-warning btn-urge-task no-detail-trigger"
                                               style="pointer-events: auto; cursor: pointer; font-size: 14px; margin-right: 8px;"
                                               data-id="<?= $row['id'] ?>"
                                               data-sur="<?= htmlspecialchars($row['surovina_nazev']) ?>"
                                               title="Urgovat řešitele (Pošle upozornění zodpovědnému oddělení na Telegram)"></i>
                                        <?php endif; ?>

                                        <?php if (!$is_orders && !$is_total_cancel): ?>
                                            <i class="glyphicon glyphicon-bell text-info btn-ping-purchasing no-detail-trigger"
                                               style="pointer-events: auto; cursor: pointer; font-size: 14px; margin-right: 8px;"
                                               data-id="<?= $row['id'] ?>"
                                               data-sur="<?= htmlspecialchars($row['surovina_nazev']) ?>"
                                               title="Vyžádat dohledání další nabídky od Nákupu"></i>
                                        <?php endif; ?>

                                        <?php if ($can_claim_nakup && !$is_total_cancel && !$is_my_nakup_req): ?>
                                                <i class="glyphicon glyphicon-hand-up <?= ($id_nakupci > 0) ? 'text-warning' : 'text-primary' ?> btn-claim-request no-detail-trigger"
                                                   style="pointer-events: auto; cursor: pointer; font-size: 14px; margin-right: 8px;"
                                                   data-id="<?= $row['id'] ?>"
                                                   data-resitel-id="<?= $id_nakupci ?>"
                                                   data-resitel-jmeno="<?= htmlspecialchars($nakupci_jmeno, ENT_QUOTES) ?>"
                                                   title="<?= $id_nakupci > 0 ? 'Převzít (nyní: ' . htmlspecialchars($nakupci_jmeno, ENT_QUOTES) . ')' : 'Převzít požadavek' ?>"></i>
                                        <?php endif; ?>
                                        <?php if (!$is_total_cancel && ($is_my_nakup_req || ($is_adm && $id_nakupci > 0))): ?>
                                                <i class="glyphicon glyphicon-log-out text-muted btn-release-request no-detail-trigger"
                                                   style="pointer-events: auto; cursor: pointer; font-size: 14px; margin-right: 8px;"
                                                   data-id="<?= $row['id'] ?>"
                                                   title="Vzdávám to (uvolnit požadavek)"></i>
                                        <?php endif; ?>

                                        <?php if (($is_vyvoj || $is_adm) && in_array((int)$row['id_status'], [5, 7, 8])): ?>
                                            <i class="glyphicon glyphicon-play text-success btn-revive-req no-detail-trigger"
                                               style="pointer-events: auto; cursor: pointer; margin-right: 8px;"
                                               data-id="<?= $row['id'] ?>"
                                               title="Oživit požadavek (Vrátit mezi aktivní k řešení)"></i>
                                        <?php endif; ?>

                                        <?php if (($is_vyvoj || $is_adm) && !$is_total_cancel): ?>
                                            <i class="glyphicon glyphicon-pause text-muted btn-postpone-req no-detail-trigger"
                                               style="pointer-events: auto; cursor: pointer; margin-right: 8px;"
                                               data-id="<?= $row['id'] ?>"
                                               title="Odložit k ledu (Schovat z aktivních, zůstane v historii)"></i>
                                        <?php endif; ?>

                                        <?php if (($is_vyvoj || $is_adm) && $row['id_status'] == 1): ?>
                                            <i class="glyphicon glyphicon-pencil btn-edit-req no-detail-trigger"
                                               style="pointer-events: auto; cursor: pointer; margin-right: 8px;"
                                               data-id="<?= $row['id'] ?>"
                                               data-sur="<?= htmlspecialchars($row['surovina_nazev']) ?>"
                                               data-bio="<?= $row['bio'] ?>"
                                               data-vegan="<?= $row['vegan'] ?>"
                                               data-bezlepek="<?= $row['bezlepek'] ?>"
                                               data-kosher="<?= $row['kosher'] ?>"
                                               data-halal="<?= $row['halal'] ?>"
                                               data-prio="<?= $row['priorita'] ?>"
                                               data-mnozstvi="<?= htmlspecialchars($row['Mnozstvi'] ?? $row['mnozstvi'] ?? '') ?>"
                                               data-mj="<?= htmlspecialchars($row['mj'] ?? 'kg') ?>"
                                               data-note="<?= htmlspecialchars($row['poznamka'] ?? '') ?>"
                                               data-zakaznici-ids="<?= htmlspecialchars($row['zakaznici_ids'] ?? '') ?>"
                                               data-produkty-ids="<?= htmlspecialchars($row['produkty_ids'] ?? '') ?>"
                                               title="Editovat požadavek"></i>

                                            <i class="glyphicon glyphicon-trash text-danger btn-delete-req no-detail-trigger"
                                               style="pointer-events: auto; cursor: pointer;"
                                               data-id="<?= $row['id'] ?>"
                                               title="Zrušit požadavek (KO)"></i>
                                        <?php endif; ?>

                                        <span class="req-id-badge <?= $status_class ?> no-detail-trigger" <?php if(!$is_total_cancel) echo "style='background-color: ".$row['color_bg']."; color: ".$badge_text_color.";'"; ?> title="Otevřít detail">
                <i class="glyphicon glyphicon-zoom-in" style="font-size: 11px; margin-right: 2px;"></i><?= $row['id'] ?>
            </span>
                                    </div>
                                </div>

                                <?php renderBadges($row); ?>

                                <?php
                                $zadane_mnozstvi = formatPozadavekMnozstvi($row);
                                $poptavky_lines = summarizePoptavkyVyvoje($row['nabidky_pole'] ?? []);
                                $meta_parts = [];
                                if (!$is_total_cancel) {
                                    if ($id_nakupci > 0 && $nakupci_jmeno !== '') {
                                        $nak_cls = $is_my_nakup_req ? 'meta-nakup meta-nakup-mine' : 'meta-nakup';
                                        $meta_parts[] = '<span class="' . $nak_cls . '" title="Řeší nákup"><i class="glyphicon glyphicon-briefcase"></i> ' . htmlspecialchars($nakupci_jmeno) . '</span>';
                                    } else {
                                        $meta_parts[] = '<span class="meta-nakup meta-nakup-free" title="Nikdo z nákupu nepřevzal"><i class="glyphicon glyphicon-briefcase"></i> volné</span>';
                                    }
                                }
                                if (!empty($row['zakaznici_seznam'])) {
                                    $meta_parts[] = '<span class="meta-zak" title="Zákazníci"><i class="glyphicon glyphicon-user"></i> ' . htmlspecialchars($row['zakaznici_seznam']) . '</span>';
                                }
                                if (!empty($row['produkty_seznam'])) {
                                    $meta_parts[] = '<span class="meta-prod" title="Vývojové produkty"><i class="glyphicon glyphicon-briefcase"></i> ' . htmlspecialchars($row['produkty_seznam']) . '</span>';
                                }
                                if (!empty($row['produkt_urgent']) && (int)$row['produkt_urgent'] === 1) {
                                    $meta_parts[] = '<span class="meta-urg-prod" title="Urgentní kvůli propojenému produktu"><i class="glyphicon glyphicon-flash"></i> z produktu</span>';
                                }
                                if ($zadane_mnozstvi) {
                                    $meta_parts[] = '<span class="meta-qty" title="Zadání množství"><i class="glyphicon glyphicon-scale"></i> ' . htmlspecialchars($zadane_mnozstvi) . '</span>';
                                }
                                if (!empty($poptavky_lines)) {
                                    $meta_parts[] = '<span class="meta-pop" title="Poptávka vývoje">' . implode(' · ', $poptavky_lines) . '</span>';
                                }
                                if (!empty($row['req_nab_led'])) {
                                    $led_n = (int)$row['req_nab_led'];
                                    $meta_parts[] = '<span class="meta-led" title="Nabídky odložené k ledu — zapnout filtr KO/Led">'
                                        . '<i class="glyphicon glyphicon-pause"></i> '
                                        . '<a href="#" class="btn-show-led-offers no-detail-trigger" data-req-id="' . (int)$row['id'] . '">'
                                        . $led_n . ' na ledu</a>'
                                        . ' · <a href="#" class="btn-revive-all-offers no-detail-trigger text-success" data-req-id="' . (int)$row['id'] . '" title="Odledovat všechny">odledovat vše</a>'
                                        . '</span>';
                                }
                                if (!empty($meta_parts)): ?>
                                    <div class="req-meta-compact"><?= implode('<span class="meta-sep">·</span>', $meta_parts) ?></div>
                                <?php endif; ?>

                                <?php if (!empty(trim($row['poznamka']))): ?>
                                    <div class="req-note-box <?= $status_class ?>">
                                        <i class="glyphicon glyphicon-info-sign req-note-icon <?= $status_class ?>"></i>
                                        <strong>Zadání:</strong> <?= nl2br(htmlspecialchars(trim($row['poznamka']))) ?>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($history_req[$row['id']])):
                                    $ur = (int)($hist_unread_req[(int)$row['id']] ?? 0);
                                    ?>
                                    <div class="offer-sys-msg-container hist-thread<?= $ur > 0 ? ' has-unread' : '' ?>"
                                         data-req-id="<?= (int)$row['id'] ?>" data-offer-id="0" data-unread="<?= $ur ?>">
                                        <div class="hist-thread-tools">
                                            <?= historie_unread_badge_html($ur) ?>
                                            <?php if ($ur > 0): ?>
                                                <span class="hist-unread-label">nepřečtené</span>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-xs btn-link btn-mark-hist-read hist-mark-read-btn" title="Označit nepřečtené jako přečtené"
                                                    data-req-id="<?= (int)$row['id'] ?>" data-offer-id="0">
                                                <i class="glyphicon glyphicon-eye-open"></i> označit přečtené
                                            </button>
                                        </div>
                                        <?php
                                        foreach ($history_req[$row['id']] as $h) {
                                            renderHistoryRow($h, $is_adm, $current_uid);
                                        }
                                        ?>
                                    </div>
                                <?php endif; ?>

                                <?php if (!$is_total_cancel): ?>
                                    <div class="chat-flex-container" style="display: flex; gap: 4px; align-items: center; margin-top: 6px; border-top: 1px solid #eee; padding-top: 5px;">
                                        <button class="btn btn-link btn-inline-comment" data-id="<?= $row['id'] ?>" data-type="pozadavek" data-urgent="1" title="Odeslat jako URGENTNÍ" style="padding: 0 8px; color: #d9534f; font-size: 18px; text-decoration: none; opacity: 1;">
                                            <i class="glyphicon glyphicon-flash"></i>
                                        </button>
                                        <input type="text" class="form-control inline-comment-text" data-id="<?= $row['id'] ?>" data-type="pozadavek" placeholder="Napsat k zadání (požadavku)..." style="height: 30px; font-size: 11px; flex: 1; border-color: #e0e0e0;">
                                        <button class="btn btn-default btn-send btn-inline-comment" data-id="<?= $row['id'] ?>" data-type="pozadavek" data-urgent="0" title="Odeslat" style="padding: 2px 10px; height: 30px;">
                                            <i class="glyphicon glyphicon-send text-primary"></i>
                                        </button>
                                    </div>
                                <?php endif; ?>

                            </div>

                            <div class="req-body">
                                <?php if ($is_urgent): ?>
                                    <?php foreach ($all_offers_for_this as $p):
                                        $sib = nabidka_sibling_counts($row['nabidky_pole'], $p['id']);
                                        $p['_sib_active'] = $sib['active'];
                                        $p['_sib_frozen'] = $sib['frozen'];
                                        $p['_req_id'] = (int)$row['id'];
                                        $p['_unread'] = (int)($hist_unread_off[(int)$p['id']] ?? 0);
                                        renderOfferRow($p, $is_adm, $can_nakup, $is_vyvoj, $is_quality, $col['id'], $row['color_bg'], $history_off[$p['id']] ?? []);
                                    endforeach; ?>
                                    <?php if ($can_nakup): ?>
                                    <button class="btn btn-sm btn-block btn-warning btn-add-offer btn-search-offer" data-id="<?= $row['id'] ?>">
                                        <i class="glyphicon glyphicon-search"></i> DOHLEDAT DODAVATELE
                                    </button>
                                    <?php endif; ?>
                                    <?php if ($can_nakup_minus && !$is_total_cancel): ?>
                                    <button class="btn btn-xs btn-link btn-add-sample-offer" data-id="<?= $row['id'] ?>"
                                            data-sur="<?= htmlspecialchars($row['surovina_nazev']) ?>"
                                            data-bio="<?= (int)$row['bio'] ?>" data-vegan="<?= (int)$row['vegan'] ?>"
                                            data-bezlepek="<?= (int)$row['bezlepek'] ?>" data-kosher="<?= (int)$row['kosher'] ?>"
                                            data-halal="<?= (int)$row['halal'] ?>"
                                            style="color:#16a085;">
                                        <i class="glyphicon glyphicon-tag"></i> ZAPSAT VZOREK Z ETIKETY
                                    </button>
                                    <?php endif; ?>
                                <?php elseif (!empty($row['buyer_must_act']) && $col['id'] == 1): ?>
                                    <div class="req-empty-msg is-active" style="background: rgba(255,255,255,0.7);">
                                        <?php if (!empty($row['req_nab_led'])): ?>
                                            Nabídky jsou na ledu — požadavek zůstává aktivní. Doplňte novou nabídku, nebo odledujte.
                                        <?php else: ?>
                                            Všechny nabídky ukončeny — požadavek zůstává aktivní. Čeká se na novou nabídku…
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($can_nakup): ?>
                                        <button class="btn btn-sm btn-block btn-warning btn-add-offer btn-search-offer" data-id="<?= $row['id'] ?>">
                                            <i class="glyphicon glyphicon-search"></i> DOHLEDAT DODAVATELE
                                        </button>
                                    <?php endif; ?>
                                    <?php if ($can_nakup_minus): ?>
                                        <button class="btn btn-xs btn-link btn-add-sample-offer" data-id="<?= $row['id'] ?>"
                                                data-sur="<?= htmlspecialchars($row['surovina_nazev']) ?>"
                                                data-bio="<?= (int)$row['bio'] ?>" data-vegan="<?= (int)$row['vegan'] ?>"
                                                data-bezlepek="<?= (int)$row['bezlepek'] ?>" data-kosher="<?= (int)$row['kosher'] ?>"
                                                data-halal="<?= (int)$row['halal'] ?>"
                                                style="color:#16a085;">
                                            <i class="glyphicon glyphicon-tag"></i> ZAPSAT VZOREK Z ETIKETY
                                        </button>
                                    <?php endif; ?>
                                <?php elseif (empty($all_offers_for_this) && $col['id'] == 1): ?>
                                    <div class="req-empty-msg <?= $status_class ?>" style="background: rgba(255,255,255,0.7);">
                                        <?= $is_postponed ? 'Požadavek je odložen (Čeká se na lepší časy).' : ($is_total_cancel ? 'Požadavek byl zrušen.' : 'Čeká se na vložení nabídky...') ?>
                                    </div>
                                    <?php if ($can_nakup_minus && !$is_total_cancel && !$is_postponed): ?>
                                        <button class="btn btn-xs btn-link btn-add-sample-offer" data-id="<?= $row['id'] ?>"
                                                data-sur="<?= htmlspecialchars($row['surovina_nazev']) ?>"
                                                data-bio="<?= (int)$row['bio'] ?>" data-vegan="<?= (int)$row['vegan'] ?>"
                                                data-bezlepek="<?= (int)$row['bezlepek'] ?>" data-kosher="<?= (int)$row['kosher'] ?>"
                                                data-halal="<?= (int)$row['halal'] ?>"
                                                style="color:#16a085;">
                                            <i class="glyphicon glyphicon-tag"></i> ZAPSAT VZOREK Z ETIKETY
                                        </button>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <?php foreach ($all_offers_for_this as $p):
                                        $sib = nabidka_sibling_counts($row['nabidky_pole'], $p['id']);
                                        $p['_sib_active'] = $sib['active'];
                                        $p['_sib_frozen'] = $sib['frozen'];
                                        $p['_req_id'] = (int)$row['id'];
                                        $p['_unread'] = (int)($hist_unread_off[(int)$p['id']] ?? 0);
                                        renderOfferRow($p, $is_adm, $can_nakup, $is_vyvoj, $is_quality, $col['id'], $row['color_bg'], $history_off[$p['id']] ?? []);
                                    endforeach; ?>
                                    <?php if ($col['id'] == 3 && !$is_total_cancel): ?>
                                        <a href="technologie.php" class="btn btn-sm btn-block btn-primary btn-goto-lab">
                                            <i class="glyphicon glyphicon-flask"></i> PŘEJÍT DO LABORATOŘE
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($can_nakup && in_array($col['id'], [1, 2]) && !$is_total_cancel): ?>
                                        <button class="btn btn-xs btn-link btn-add-offer btn-add-offer-link" data-id="<?= $row['id'] ?>"><i class="glyphicon glyphicon-plus-sign"></i> PŘIDAT DALŠÍ NABÍDKU</button>
                                    <?php endif; ?>
                                    <?php if ($can_nakup_minus && in_array($col['id'], [1, 2]) && !$is_total_cancel): ?>
                                        <button class="btn btn-xs btn-link btn-add-sample-offer" data-id="<?= $row['id'] ?>"
                                                data-sur="<?= htmlspecialchars($row['surovina_nazev']) ?>"
                                                data-bio="<?= (int)$row['bio'] ?>" data-vegan="<?= (int)$row['vegan'] ?>"
                                                data-bezlepek="<?= (int)$row['bezlepek'] ?>" data-kosher="<?= (int)$row['kosher'] ?>"
                                                data-halal="<?= (int)$row['halal'] ?>"
                                                style="color:#16a085;">
                                            <i class="glyphicon glyphicon-tag"></i> ZAPSAT VZOREK Z ETIKETY
                                        </button>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<script>
    var localLastChange = <?= $last_change_time ?? time() ?>;
</script>