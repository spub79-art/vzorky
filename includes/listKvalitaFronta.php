<?php
/**
 * Fronta kvality — seznam + inline wizard.
 * Očekává: $pozadavky, $is_quality, $is_adm, $conn
 */
include_once(__DIR__ . '/kvalita_fronta_helpers.php');
include_once(__DIR__ . '/offer_files_ui.php');
include_once(__DIR__ . '/permissions.php');

$kf_has_col = isset($conn) && kvalita_has_checklist_column($conn);
$kf_coa_has = isset($conn) && coa_has_columns($conn);
$kf_items = kvalita_build_unified_fronta($pozadavky, $kf_coa_has);
// Stejné řazení jako plachta — čerstvá aktivita nahoru
if (!isset($activity_map) || !is_array($activity_map)) {
    if (!function_exists('historie_last_activity_map')) {
        include_once(__DIR__ . '/historie_cteni_helpers.php');
    }
    $activity_map = historie_last_activity_map($history_req ?? [], $history_off ?? []);
}
$kf_groups = kvalita_group_fronta($kf_items, $pozadavky, $activity_map);
$kf_coa_n = 0;
foreach ($kf_items as $__it) {
    if (($__it['kind'] ?? '') === 'coa') {
        $kf_coa_n++;
    }
}
$kf_default = 'board';
if (!empty($is_quality)) {
    $kf_default = 'fronta';
}
$kf_can_reclass = function_exists('userCanReclassifyOfferFiles')
    ? userCanReclassifyOfferFiles()
    : (!empty($is_adm) || !empty($is_quality) || !empty($is_vyvoj));
if (!function_exists('historie_unread_badge_html')) {
    include_once(__DIR__ . '/historie_cteni_helpers.php');
}
$kf_ctx = [
    'history_req' => $history_req ?? [],
    'history_off' => $history_off ?? [],
    'is_adm' => !empty($is_adm),
    'uid' => (int)($current_uid ?? ($_SESSION['uid'] ?? 0)),
    'can_reclassify' => $kf_can_reclass,
    'unread_req' => $hist_unread_req ?? [],
    'unread_off' => $hist_unread_off ?? [],
];

/**
 * Chat blok ve frontě (požadavek / nabídka) — velké touch pole + historie.
 * $extra: req_id, unread
 */
function kvalita_render_chat_block($entity_id, $typ, $title, array $history, $is_adm, $uid, $placeholder, array $extra = []) {
    $entity_id = (int)$entity_id;
    $uid = (int)$uid;
    $cnt = count($history);
    $unread = (int)($extra['unread'] ?? 0);
    $req_id = (int)($extra['req_id'] ?? ($typ === 'pozadavek' ? $entity_id : 0));
    $offer_id = $typ === 'nabidka' ? $entity_id : 0;
    ?>
    <div class="kf-chat hist-thread<?= $unread > 0 ? ' has-unread' : '' ?>"
         data-type="<?= htmlspecialchars($typ) ?>" data-id="<?= $entity_id ?>"
         data-req-id="<?= $req_id ?>" data-offer-id="<?= $offer_id ?>" data-unread="<?= $unread ?>">
        <button type="button" class="kf-chat-head kf-chat-toggle">
            <i class="glyphicon glyphicon-comment"></i> <?= htmlspecialchars($title) ?>
            <span class="badge"><?= $cnt ?></span>
            <i class="glyphicon glyphicon-chevron-down kf-chat-chevron pull-right"></i>
        </button>
        <div class="kf-chat-panel">
            <?php if ($unread > 0): ?>
            <div class="hist-thread-tools kf-chat-tools">
                <?= historie_unread_badge_html($unread) ?>
                <span class="hist-unread-label">nepřečtené</span>
                <button type="button" class="btn btn-xs btn-link btn-mark-hist-read hist-mark-read-btn" title="Označit nepřečtené jako přečtené"
                        data-req-id="<?= $req_id ?>" data-offer-id="<?= $offer_id ?>">
                    <i class="glyphicon glyphicon-eye-open"></i> označit přečtené
                </button>
            </div>
            <?php endif; ?>
            <div class="kf-chat-log">
                <?php if ($cnt === 0): ?>
                    <div class="kf-chat-empty text-muted">Zatím žádné zprávy.</div>
                <?php else:
                    foreach ($history as $h) {
                        if (function_exists('renderHistoryRow')) {
                            renderHistoryRow($h, $is_adm, $uid);
                        }
                    }
                endif; ?>
            </div>
            <div class="kf-chat-compose chat-flex-container">
                <button type="button" class="btn btn-link btn-inline-comment kf-chat-urg"
                        data-id="<?= $entity_id ?>" data-type="<?= htmlspecialchars($typ) ?>" data-urgent="1"
                        title="Odeslat jako URGENTNÍ">
                    <i class="glyphicon glyphicon-flash"></i>
                </button>
                <input type="text" class="form-control inline-comment-text kf-chat-input"
                       data-id="<?= $entity_id ?>" data-type="<?= htmlspecialchars($typ) ?>"
                       placeholder="<?= htmlspecialchars($placeholder) ?>">
                <button type="button" class="btn btn-primary btn-inline-comment kf-chat-send"
                        data-id="<?= $entity_id ?>" data-type="<?= htmlspecialchars($typ) ?>" data-urgent="0"
                        title="Odeslat">
                    <i class="glyphicon glyphicon-send"></i>
                </button>
            </div>
        </div>
    </div>
    <?php
}

/** Vykreslí sadu kroků checklistu — jen zaškrtnuto / ne (výhrada = nezaškrtnuté při schválení). */
function kvalita_render_steps(array $steps, array $state, $oid, $kind) {
    foreach ($steps as $step):
        $sid = $step['id'];
        $checked = kvalita_step_mode($state[$sid] ?? null) === 'ok';
        ?>
        <button type="button"
                class="kf-step<?= $checked ? ' is-done' : ' is-pending' ?>"
                data-step="<?= htmlspecialchars($sid) ?>"
                data-offer-id="<?= (int)$oid ?>"
                data-kind="<?= htmlspecialchars($kind) ?>"
                data-mode="<?= $checked ? 'ok' : 'pending' ?>"
                data-label="<?= htmlspecialchars($step['label']) ?>"
                aria-pressed="<?= $checked ? 'true' : 'false' ?>">
            <span class="kf-step-check" aria-hidden="true">
                <i class="glyphicon <?= $checked ? 'glyphicon-ok' : 'glyphicon-unchecked' ?>"></i>
            </span>
            <span class="kf-step-text">
                <span class="kf-step-label"><?= htmlspecialchars($step['label']) ?></span>
                <span class="kf-step-hint"><?= htmlspecialchars($step['hint']) ?></span>
            </span>
        </button>
    <?php
    endforeach;
}

/**
 * Jedna nabídka ve frontě (accordion + wizard).
 * $ctx: history_req, history_off, is_adm, uid, kind
 */
function kvalita_render_offer_card(array $it, array $ctx = []) {
    $off = $it['offer'];
    $req = $it['req'];
    $oid = (int)$off['id'];
    $rid = (int)$req['id'];
    $prog = $it['progress'];
    $dod = htmlspecialchars($off['dodavatel_nazev'] ?? 'Neznámý');
    $sur = htmlspecialchars($req['surovina_nazev'] ?? '—');
    $pct = (int)$prog['pct'];
    $color = $it['color'] ?? '#2980b9';
    $sib_n = (int)($it['sibling_count'] ?? 1);
    $sib_i = (int)($it['sibling_index'] ?? 0);
    $multi = $sib_n > 1;
    $actionable = !empty($it['actionable']);
    // Preferovat kind z položky (unified fronta = TDS i COA v jednom seznamu)
    $kind = ($it['kind'] ?? $ctx['kind'] ?? 'tds') === 'coa' ? 'coa' : 'tds';
    $badges = kvalita_cert_badges_html($req);
    $hist_req = $ctx['history_req'][$rid] ?? [];
    $hist_off = $ctx['history_off'][$oid] ?? [];
    $is_adm_ctx = !empty($ctx['is_adm']);
    $uid_ctx = (int)($ctx['uid'] ?? 0);
    $sarze = trim((string)($off['sarze'] ?? ''));

    // Na TDS kartě: pokud je COA nahrané a neschválené → druhý sloupec otázek
    $dual_coa = false;
    $coa_steps = [];
    $coa_state = [];
    $coa_prog = ['done' => 0, 'total' => 0, 'pct' => 0, 'all_required' => false];
    if ($kind === 'tds') {
        [$__hs, $__hl] = function_exists('nabidka_parse_file_flags')
            ? nabidka_parse_file_flags($off['seznam_souboru'] ?? '')
            : [false, false];
        $dual_coa = $__hl && array_key_exists('coa_schvaleno', $off) && empty($off['coa_schvaleno']);
        if ($dual_coa) {
            $coa_steps = coa_checklist_steps($req);
            $coa_state = kvalita_parse_checklist($off['coa_checklist'] ?? '');
            $coa_prog = kvalita_checklist_progress($coa_steps, $coa_state);
        }
    }

    $req_name_lc = function_exists('mb_strtolower')
        ? mb_strtolower((string)($req['surovina_nazev'] ?? ''), 'UTF-8')
        : strtolower((string)($req['surovina_nazev'] ?? ''));
    $dod_lc = function_exists('mb_strtolower')
        ? mb_strtolower((string)($off['dodavatel_nazev'] ?? ''), 'UTF-8')
        : strtolower((string)($off['dodavatel_nazev'] ?? ''));
    $prio_flag = !empty($it['prio']) ? 1 : 0;
    // Barva požadavku jako na plachtě (pastel + kontrast)
    $req_color = function_exists('getUniqueColor') ? getUniqueColor($rid) : '#e2e6ea';
    $req_badge_fg = function_exists('getContrastColor') ? getContrastColor($req_color) : '#333';

    // Sourozenec ještě ne u kvality — jen vizuální placeholder
    if (!$actionable): ?>
        <div class="kf-row kf-row-waiting<?= $multi ? ' kf-row-sibling' : '' ?>"
             data-offer-id="<?= $oid ?>"
             data-req-id="<?= $rid ?>"
             data-req-name="<?= htmlspecialchars($req_name_lc) ?>"
             data-dod="<?= htmlspecialchars($dod_lc) ?>"
             data-urgent="<?= $prio_flag ?>"
             style="border-left: 4px solid <?= htmlspecialchars($req_color) ?>;">
            <div class="kf-row-head kf-row-head-static">
                <div class="kf-row-main">
                    <div class="kf-row-title">
                        <?php if ($multi): ?>
                            <span class="kf-offer-chip" style="background:<?= htmlspecialchars($color) ?>;">
                                Nabídka <?= $sib_i + 1 ?>/<?= $sib_n ?>
                            </span>
                        <?php endif; ?>
                        <strong><?= $dod ?></strong>
                        <span class="text-muted">#<?= $oid ?></span>
                    </div>
                    <div class="kf-row-meta">
                        <span class="label label-default">ještě ne u kvality</span>
                        <span class="text-muted"><?= htmlspecialchars($it['waiting_reason'] ?? '') ?></span>
                    </div>
                </div>
            </div>
        </div>
        <?php
        return;
    endif;
    ?>
    <div class="kf-row<?= !$multi ? ' is-open' : '' ?><?= $prio_flag ? ' is-urgent' : '' ?><?= $multi ? ' kf-row-sibling' : '' ?>"
         data-offer-id="<?= $oid ?>"
         data-req-id="<?= $rid ?>"
         data-req-name="<?= htmlspecialchars($req_name_lc) ?>"
         data-dod="<?= htmlspecialchars($dod_lc) ?>"
         data-urgent="<?= $prio_flag ?>"
         data-kind="<?= $kind ?>"
         data-files="<?= htmlspecialchars($off['seznam_souboru'] ?? '') ?>"
         style="border-left: 4px solid <?= htmlspecialchars($req_color) ?>; --kf-color:<?= htmlspecialchars($color) ?>;">
        <button type="button" class="kf-row-head kf-toggle-row">
            <div class="kf-row-main">
                <div class="kf-row-title">
                    <?php if (!empty($it['prio']) && !$multi): ?><span class="label label-danger">URG</span><?php endif; ?>
                    <?php if ($kind === 'coa'): ?>
                        <span class="label label-success">COA</span>
                    <?php endif; ?>
                    <?php if ($multi): ?>
                        <span class="kf-offer-chip" style="background:<?= htmlspecialchars($color) ?>;">
                            Nabídka <?= $sib_i + 1 ?>/<?= $sib_n ?>
                        </span>
                        <strong><?= $dod ?></strong>
                    <?php else: ?>
                        <span class="req-id-badge kf-req-id" title="ID požadavku"
                              style="background-color:<?= htmlspecialchars($req_color) ?>; color:<?= htmlspecialchars($req_badge_fg) ?>;"><?= $rid ?></span>
                        <strong><?= $sur ?></strong>
                        <span class="text-muted">· <?= $dod ?></span>
                    <?php endif; ?>
                </div>
                <div class="kf-row-meta">
                    <?php if ($kind === 'coa'): ?>
                        <span class="label label-info" title="Šarže">LOT: <?= $sarze !== '' ? htmlspecialchars($sarze) : '—' ?></span>
                    <?php endif; ?>
                    <?php if (!$multi && $badges !== ''): ?>
                        <span class="kf-badges"><?= $badges ?></span>
                    <?php endif; ?>
                    <?php if (!empty($it['days'])): ?>
                        <span class="text-muted">čeká <?= (int)$it['days'] ?> d</span>
                    <?php else: ?>
                        <span class="text-muted">dnes</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="kf-progress-wrap">
                <?php if ($dual_coa): ?>
                    <span class="kf-progress-label" title="TDS">TDS <?= (int)$prog['done'] ?>/<?= (int)$prog['total'] ?></span>
                    <span class="kf-progress-label" title="COA">COA <?= (int)$coa_prog['done'] ?>/<?= (int)$coa_prog['total'] ?></span>
                <?php else: ?>
                    <div class="kf-progress">
                        <div class="kf-progress-bar" style="width:<?= $pct ?>%;"></div>
                    </div>
                    <span class="kf-progress-label"><?= (int)$prog['done'] ?>/<?= (int)$prog['total'] ?></span>
                <?php endif; ?>
                <span class="kf-offer-id-badge" title="ID nabídky">#<?= $oid ?></span>
            </div>
        </button>

        <div class="kf-row-body" style="<?= $multi ? 'display:none;' : 'display:flex;flex-direction:column;' ?>">
            <div class="kf-wizard">
                <div class="kf-wizard-layout<?= $dual_coa ? ' has-dual-check' : '' ?>">
                    <?php if ($kind === 'coa'): ?>
                        <div class="kf-wizard-primary kf-check-col" data-kind="coa">
                            <p class="kf-wizard-intro">Zaškrtni co sedí<?= $sarze !== '' ? ' · LOT <b>' . htmlspecialchars($sarze) . '</b>' : '' ?>. Co ne — nech prázdné a dej <b>S výhradami</b>.</p>
                            <div class="kf-steps"><?php kvalita_render_steps($it['steps'], $it['state'], $oid, 'coa'); ?></div>
                        </div>
                    <?php elseif ($dual_coa): ?>
                        <div class="kf-check-col kf-check-tds" data-kind="tds">
                            <div class="kf-check-col-head">TDS</div>
                            <p class="kf-wizard-intro">Zaškrtni co sedí. Co ne — nech prázdné a dej <b>S výhradami</b>.</p>
                            <div class="kf-steps"><?php kvalita_render_steps($it['steps'], $it['state'], $oid, 'tds'); ?></div>
                        </div>
                        <div class="kf-check-col kf-check-coa" data-kind="coa">
                            <div class="kf-check-col-head">COA<?= $sarze !== '' ? ' · LOT ' . htmlspecialchars($sarze) : '' ?></div>
                            <p class="kf-wizard-intro">Zaškrtni co sedí. Co ne — <b>S výhradami</b>.</p>
                            <div class="kf-steps"><?php kvalita_render_steps($coa_steps, $coa_state, $oid, 'coa'); ?></div>
                        </div>
                    <?php else: ?>
                        <div class="kf-wizard-primary kf-check-col" data-kind="tds">
                            <p class="kf-wizard-intro">Zaškrtni co sedí. Co ne — nech prázdné a dej <b>S výhradami</b>.</p>
                            <div class="kf-steps"><?php kvalita_render_steps($it['steps'], $it['state'], $oid, 'tds'); ?></div>
                        </div>
                    <?php endif; ?>

                    <div class="kf-wizard-side">
                        <div class="kf-chats">
                            <?php
                            kvalita_render_chat_block(
                                $rid,
                                'pozadavek',
                                'Diskuze k požadavku',
                                $hist_req,
                                $is_adm_ctx,
                                $uid_ctx,
                                'Napsat k zadání…',
                                [
                                    'req_id' => $rid,
                                    'unread' => (int)(($ctx['unread_req'][$rid] ?? 0)),
                                ]
                            );
                            kvalita_render_chat_block(
                                $oid,
                                'nabidka',
                                'Diskuze k nabídce',
                                $hist_off,
                                $is_adm_ctx,
                                $uid_ctx,
                                'Napsat k nabídce…',
                                [
                                    'req_id' => $rid,
                                    'unread' => (int)(($ctx['unread_off'][$oid] ?? 0)),
                                ]
                            );
                            ?>
                        </div>
                    </div>
                </div>

                <div class="kf-files-wrap">
                    <?php
                    nabidka_render_files_tiles($off, [
                        'context' => 'fronta',
                        'can_reclassify' => !empty($ctx['can_reclassify']),
                        'surovina_nazev' => $req['surovina_nazev'] ?? '',
                        'show_missing' => true,
                    ]);
                    ?>
                </div>
                <div class="kf-actions<?= $dual_coa ? ' kf-actions-dual' : '' ?>">
                    <?php if ($kind === 'coa'): ?>
                        <button type="button" class="btn btn-warning btn-lg btn-coa-doplnit" data-id="<?= $oid ?>">DOPLNIT COA</button>
                        <button type="button" class="btn btn-danger btn-lg btn-prompt-reason" data-id="<?= $oid ?>" data-status="7">KO</button>
                        <button type="button" class="btn btn-warning btn-lg btn-coa-vyhrady kf-btn-vyhrady" data-id="<?= $oid ?>" data-kind="coa"
                                style="<?= !empty($prog['all_clean']) ? 'display:none;' : '' ?>">S výhradami</button>
                        <button type="button" class="btn btn-success btn-lg btn-coa-approve kf-btn-ok" data-id="<?= $oid ?>" data-kind="coa"
                                style="<?= empty($prog['all_clean']) ? 'display:none;' : '' ?>">COA OK</button>
                    <?php elseif ($dual_coa): ?>
                        <button type="button" class="btn btn-warning btn-lg btn-prompt-reason" data-id="<?= $oid ?>" data-status="9">DOPLNIT TDS</button>
                        <button type="button" class="btn btn-warning btn-lg btn-coa-doplnit" data-id="<?= $oid ?>">DOPLNIT COA</button>
                        <button type="button" class="btn btn-danger btn-lg btn-prompt-reason" data-id="<?= $oid ?>" data-status="7">KO</button>
                        <button type="button" class="btn btn-warning btn-lg btn-quality-vyhrady kf-btn-vyhrady" data-id="<?= $oid ?>" data-status="13" data-kind="tds"
                                style="<?= !empty($prog['all_clean']) ? 'display:none;' : '' ?>">S výhradami</button>
                        <button type="button" class="btn btn-success btn-lg btn-quality-approve kf-btn-ok" data-id="<?= $oid ?>" data-status="13" data-kind="tds"
                                style="<?= empty($prog['all_clean']) ? 'display:none;' : '' ?>">KVALITA OK</button>
                        <button type="button" class="btn btn-warning btn-lg btn-coa-vyhrady kf-btn-vyhrady" data-id="<?= $oid ?>" data-kind="coa"
                                style="<?= !empty($coa_prog['all_clean']) ? 'display:none;' : '' ?>">COA s výhradami</button>
                        <button type="button" class="btn btn-success btn-lg btn-coa-approve kf-btn-ok" data-id="<?= $oid ?>" data-kind="coa"
                                style="<?= empty($coa_prog['all_clean']) ? 'display:none;' : '' ?>">COA OK</button>
                    <?php else: ?>
                        <button type="button" class="btn btn-warning btn-lg btn-prompt-reason" data-id="<?= $oid ?>" data-status="9">DOPLNIT</button>
                        <button type="button" class="btn btn-danger btn-lg btn-prompt-reason" data-id="<?= $oid ?>" data-status="7">KO</button>
                        <button type="button" class="btn btn-warning btn-lg btn-quality-vyhrady kf-btn-vyhrady" data-id="<?= $oid ?>" data-status="13" data-kind="tds"
                                style="<?= !empty($prog['all_clean']) ? 'display:none;' : '' ?>">S výhradami</button>
                        <button type="button" class="btn btn-success btn-lg btn-quality-approve kf-btn-ok" data-id="<?= $oid ?>" data-status="13" data-kind="tds"
                                style="<?= empty($prog['all_clean']) ? 'display:none;' : '' ?>">KVALITA OK</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}
?>

<?php
/**
 * Vykreslí seznam skupin unified fronty.
 */
function kvalita_render_fronta_list(array $groups, array $ctx, $empty_msg) {
    if (empty($groups)): ?>
        <div class="alert alert-success" style="margin:10px 15px;">
            <i class="glyphicon glyphicon-ok"></i> <?= htmlspecialchars($empty_msg) ?>
        </div>
    <?php else: ?>
        <div class="kf-list">
            <?php foreach ($groups as $grp):
                $req = $grp['req'];
                $n = count($grp['items']);
                $sur = htmlspecialchars($req['surovina_nazev'] ?? '—');
                $badges = kvalita_cert_badges_html($req);
                if ($n > 1):
                    $grp_name_lc = function_exists('mb_strtolower')
                        ? mb_strtolower((string)($req['surovina_nazev'] ?? ''), 'UTF-8')
                        : strtolower((string)($req['surovina_nazev'] ?? ''));
                    $grp_rid = (int)($req['id'] ?? 0);
                    $grp_color = function_exists('getUniqueColor') ? getUniqueColor($grp_rid) : '#e2e6ea';
                    $grp_badge_fg = function_exists('getContrastColor') ? getContrastColor($grp_color) : '#333';
                    ?>
                    <div class="kf-group<?= !empty($grp['prio']) ? ' is-urgent' : '' ?>"
                         data-req-id="<?= $grp_rid ?>"
                         data-req-name="<?= htmlspecialchars($grp_name_lc) ?>"
                         data-urgent="<?= !empty($grp['prio']) ? 1 : 0 ?>">
                        <div class="kf-group-head">
                            <?php if (!empty($grp['prio'])): ?><span class="label label-danger">URG</span><?php endif; ?>
                            <span class="req-id-badge kf-req-id" title="ID požadavku"
                                  style="background-color:<?= htmlspecialchars($grp_color) ?>; color:<?= htmlspecialchars($grp_badge_fg) ?>;"><?= $grp_rid ?></span>
                            <strong class="kf-group-title"><?= $sur ?></strong>
                            <span class="label label-default"><?= $n ?> nabídky</span>
                            <?php if ($badges !== ''): ?>
                                <span class="kf-badges"><?= $badges ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="kf-offer-cols kf-bubbles" data-cols="<?= $n ?>">
                            <?php foreach ($grp['items'] as $idx => $it) {
                                $dod_raw = $it['offer']['dodavatel_nazev'] ?? 'Nabídka';
                                $oid_spine = (int)($it['offer']['id'] ?? 0);
                                $color = $it['color'] ?? '#2980b9';
                                $focus = ($idx === 0) ? ' is-focus' : '';
                                $spine_title = $dod_raw . ($oid_spine > 0 ? ' #' . $oid_spine : '');
                                echo '<div class="kf-offer-col' . $focus . '" style="--kf-color:' . htmlspecialchars($color) . ';"'
                                    . ' data-dod="' . htmlspecialchars($dod_raw) . '"'
                                    . ' data-offer-id="' . $oid_spine . '">';
                                echo '<button type="button" class="kf-spine" title="' . htmlspecialchars($spine_title) . '">'
                                    . ($oid_spine > 0 ? '<span class="kf-spine-id">#' . $oid_spine . '</span>' : '')
                                    . '<span class="kf-spine-text">' . htmlspecialchars($dod_raw) . '</span>'
                                    . '</button>';
                                kvalita_render_offer_card($it, $ctx);
                                echo '</div>';
                            } ?>
                        </div>
                    </div>
                <?php else:
                    kvalita_render_offer_card($grp['items'][0], $ctx);
                endif;
            endforeach; ?>
        </div>
    <?php endif;
}
?>

<?php
/**
 * Přepínač Fronta/Plachta — volá se z ukotveného #board-action-bar.
 */
if (!function_exists('kvalita_render_view_toggle')) {
function kvalita_render_view_toggle() {
    global $kf_items, $kf_groups, $kf_coa_n, $kf_default;
    $kf_items = $kf_items ?? [];
    $kf_groups = $kf_groups ?? [];
    $kf_coa_n = (int)($kf_coa_n ?? 0);
    $kf_default = $kf_default ?? 'fronta';
    ?>
    <div id="kvalita-view-bar" class="kf-view-bar" data-default="<?= htmlspecialchars($kf_default) ?>">
        <div class="kf-view-toggle btn-group" role="group">
            <button type="button" class="btn btn-sm btn-success kf-view-btn active" data-view="fronta">
                <i class="glyphicon glyphicon-th-list"></i> Fronta
                <?php if (count($kf_items) > 0): ?><span class="badge"><?= count($kf_items) ?></span><?php endif; ?>
            </button>
            <button type="button" class="btn btn-sm btn-default kf-view-btn" data-view="board">
                <i class="glyphicon glyphicon-th"></i> Plachta
            </button>
        </div>
        <span class="kf-view-hint text-muted kf-hint-fronta">
            <?= count($kf_items) ?> čeká · <?= count($kf_groups) ?> surovin<?php
            if ($kf_coa_n > 0): ?> · z toho <?= (int)$kf_coa_n ?> COA<?php endif; ?>
        </span>
    </div>
    <?php
}
}

/**
 * Shell fronty (migrace + seznam) — volat až po #board-action-bar.
 */
if (!function_exists('kvalita_render_shell')) {
function kvalita_render_shell() {
    global $kf_has_col, $kf_coa_has, $kf_groups, $kf_ctx;
    ?>
<div id="kvalita-shell">
<?php if (empty($kf_has_col)): ?>
    <div class="alert alert-warning" id="kvalita-fronta-migration" style="margin:0 15px 10px;">
        Spusťte migraci <code>migrate_kvalita_checklist.sql</code> — checklist TDS se zatím neuloží do DB.
    </div>
<?php endif; ?>
<?php if (empty($kf_coa_has)): ?>
    <div class="alert alert-warning" id="kvalita-coa-migration" style="margin:0 15px 10px;">
        Spusťte migraci <code>migrate_coa_checklist.sql</code> — COA checklist zatím neběží.
    </div>
<?php endif; ?>

<div id="kvalita-fronta" class="kf-fronta" style="display:none;">
    <?php kvalita_render_fronta_list($kf_groups ?? [], $kf_ctx ?? [], 'Fronta je prázdná — nic nečeká na KVALITA OK ani COA OK.'); ?>
</div>
</div><!-- /#kvalita-shell -->
    <?php
}
}
