<?php
/**
 * Fronta kvality — seznam + inline wizard (MVP).
 * Očekává: $pozadavky, $is_quality, $is_adm, $conn
 */
include_once(__DIR__ . '/kvalita_fronta_helpers.php');

$kf_items = kvalita_build_fronta($pozadavky);
$kf_has_col = isset($conn) && kvalita_has_checklist_column($conn);
$kf_default = ($is_quality && !$is_adm) ? 'fronta' : 'board';
// Admin s rolí kvalita: default fronta taky (testovatelnost)
if ($is_quality) {
    $kf_default = 'fronta';
}
?>

<div id="kvalita-view-bar" class="kf-view-bar" data-default="<?= htmlspecialchars($kf_default) ?>">
    <div class="kf-view-toggle btn-group" role="group">
        <button type="button" class="btn btn-sm btn-success kf-view-btn active" data-view="fronta">
            <i class="glyphicon glyphicon-th-list"></i> Fronta kvality
        </button>
        <button type="button" class="btn btn-sm btn-default kf-view-btn" data-view="board">
            <i class="glyphicon glyphicon-th"></i> Plachta
        </button>
    </div>
    <span class="kf-view-hint text-muted">
        <?= count($kf_items) ?> k řešení · řazeno podle důležitosti · touch-friendly
    </span>
</div>

<?php if (!$kf_has_col): ?>
    <div class="alert alert-warning" id="kvalita-fronta-migration" style="margin:0 15px 10px;">
        Spusťte migraci <code>migrate_kvalita_checklist.sql</code> — checklist se zatím neuloží do DB.
    </div>
<?php endif; ?>

<div id="kvalita-fronta" class="kf-fronta" style="display:none;">
    <?php if (empty($kf_items)): ?>
        <div class="alert alert-success" style="margin:10px 15px;">
            <i class="glyphicon glyphicon-ok"></i> Fronta je prázdná — nic nečeká na KVALITA OK.
        </div>
    <?php else: ?>
        <div class="kf-list">
            <?php foreach ($kf_items as $it):
                $off = $it['offer'];
                $req = $it['req'];
                $oid = (int)$off['id'];
                $rid = (int)$req['id'];
                $prog = $it['progress'];
                $dod = htmlspecialchars($off['dodavatel_nazev'] ?? 'Neznámý');
                $sur = htmlspecialchars($req['surovina_nazev'] ?? '—');
                $pct = (int)$prog['pct'];
                ?>
                <div class="kf-row<?= $it['prio'] ? ' is-urgent' : '' ?>"
                     data-offer-id="<?= $oid ?>"
                     data-req-id="<?= $rid ?>"
                     data-files="<?= htmlspecialchars($off['seznam_souboru'] ?? '') ?>">
                    <button type="button" class="kf-row-head kf-toggle-row">
                        <div class="kf-row-main">
                            <div class="kf-row-title">
                                <?php if ($it['prio']): ?><span class="label label-danger">URG</span><?php endif; ?>
                                <strong><?= $sur ?></strong>
                                <span class="text-muted">· <?= $dod ?></span>
                                <span class="text-muted">#<?= $oid ?></span>
                            </div>
                            <div class="kf-row-meta">
                                <?php if (!empty($req['bio'])): ?><span class="label label-success">BIO</span><?php endif; ?>
                                <?php if (!empty($req['vegan'])): ?><span class="label label-info">Vegan</span><?php endif; ?>
                                <?php if ($it['days'] > 0): ?>
                                    <span class="text-muted">čeká <?= (int)$it['days'] ?> d</span>
                                <?php else: ?>
                                    <span class="text-muted">dnes</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="kf-progress-wrap">
                            <div class="kf-progress">
                                <div class="kf-progress-bar" style="width:<?= $pct ?>%;"></div>
                            </div>
                            <span class="kf-progress-label"><?= (int)$prog['done'] ?>/<?= (int)$prog['total'] ?></span>
                            <i class="glyphicon glyphicon-chevron-down kf-chevron"></i>
                        </div>
                    </button>

                    <div class="kf-row-body" style="display:none;">
                        <div class="kf-wizard">
                            <p class="kf-wizard-intro">
                                Projdi body — odboukej, až ověříš. <b>KVALITA OK</b> až po všech povinných.
                            </p>
                            <div class="kf-steps">
                                <?php foreach ($it['steps'] as $step):
                                    $sid = $step['id'];
                                    $checked = !empty($it['state'][$sid]);
                                    ?>
                                    <button type="button"
                                            class="kf-step<?= $checked ? ' is-done' : ' is-pending' ?>"
                                            data-step="<?= htmlspecialchars($sid) ?>"
                                            data-offer-id="<?= $oid ?>"
                                            aria-pressed="<?= $checked ? 'true' : 'false' ?>">
                                        <span class="kf-step-check" aria-hidden="true">
                                            <i class="glyphicon <?= $checked ? 'glyphicon-ok' : 'glyphicon-unchecked' ?>"></i>
                                        </span>
                                        <span class="kf-step-text">
                                            <span class="kf-step-label"><?= htmlspecialchars($step['label']) ?></span>
                                            <span class="kf-step-hint"><?= htmlspecialchars($step['hint']) ?></span>
                                        </span>
                                    </button>
                                <?php endforeach; ?>
                            </div>

                            <div class="kf-actions">
                                <button type="button" class="btn btn-default btn-lg kf-btn-files" data-id="<?= $oid ?>">
                                    <i class="glyphicon glyphicon-file"></i> TDS
                                </button>
                                <button type="button" class="btn btn-warning btn-lg btn-prompt-reason"
                                        data-id="<?= $oid ?>" data-status="9">DOPLNIT</button>
                                <button type="button" class="btn btn-danger btn-lg btn-prompt-reason"
                                        data-id="<?= $oid ?>" data-status="7">KO</button>
                                <button type="button"
                                        class="btn btn-success btn-lg btn-quality-approve kf-btn-ok"
                                        data-id="<?= $oid ?>" data-status="13"
                                        <?= $prog['all_required'] ? '' : 'disabled' ?>>
                                    KVALITA OK
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
