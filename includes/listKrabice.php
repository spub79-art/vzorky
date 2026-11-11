<?php
include_once(__DIR__ . '/krabice_helpers.php');
include_once(__DIR__ . '/permissions.php');

$perms = loadSessionPermissions();
$is_adm = !empty($perms['is_adm']);
$is_vyvoj = !empty($perms['is_vyvoj']);
$can_nakup = !empty($perms['can_nakup']);

if (!$is_adm && !$is_vyvoj && !$can_nakup) {
    echo '<div class="alert alert-danger" style="margin:20px;">Sem nemáte přístup.</div>';
    return;
}

if (!krabice_has_columns($conn)) {
    echo '<div class="alert alert-warning" style="margin:20px;">'
        . 'Spusťte migraci <code>migrate_krabice_od_bot.sql</code>.'
        . '</div>';
    return;
}

$filter = $_GET['krabice_filter'] ?? 'aktivni';
if (!in_array($filter, ['aktivni', 'prirazeno', 'vyrazeno', 'vse'], true)) {
    $filter = 'aktivni';
}

$where = "WHERE p.krabice_stav IS NOT NULL AND p.krabice_stav != ''";
if ($filter !== 'vse') {
    $where .= " AND p.krabice_stav = '" . mysqli_real_escape_string($conn, $filter) . "'";
}

$sql = "SELECT p.id, p.krabice_stav, p.krabice_datum, p.krabice_poznamka, p.krabice_id_nabidka, p.krabice_uzavreno,
               p.priorita, p.datumPozadavek, s.nazev AS surovina_nazev,
               d.nazev AS nabidka_dodavatel
        FROM pozadavky p
        LEFT JOIN suroviny s ON s.id = p.id_surovina
        LEFT JOIN pozadavky_nabidky pn ON pn.id = p.krabice_id_nabidka
        LEFT JOIN dodavatele d ON d.id = pn.id_dodavatel
        $where
        ORDER BY
            CASE p.krabice_stav WHEN 'aktivni' THEN 0 WHEN 'prirazeno' THEN 1 ELSE 2 END,
            p.krabice_datum DESC, p.id DESC
        LIMIT 200";

$res = mysqli_query($conn, $sql);
$rows = [];
if ($res) {
    while ($r = mysqli_fetch_assoc($res)) {
        $rows[] = $r;
    }
}

$count_aktivni = krabice_count_aktivni($conn);

function krabice_filter_btn($key, $label, $current) {
    $cls = $current === $key ? 'btn-warning' : 'btn-default';
    return '<a href="index.php?Krabice=1&amp;krabice_filter=' . urlencode($key) . '" class="btn btn-sm ' . $cls . '">' . $label . '</a>';
}
?>

<div class="krabice-page" style="padding: 15px 20px;">
    <div class="krabice-page-head">
        <h3 style="margin-top:0;">
            <i class="glyphicon glyphicon-inbox"></i> Krabice od bot
            <?php if ($count_aktivni > 0): ?>
                <span class="badge" style="background:#f0ad4e;"><?= $count_aktivni ?> aktivních</span>
            <?php endif; ?>
        </h3>
        <p class="text-muted" style="max-width:640px;">
            Fyzické vzorky u požadavku, u kterých zatím nevíme dodavatele (ani kdo je objednal).
            Buď se později rozklíčují a přiřadí k nabídce — nebo skončí vyřazením.
        </p>
        <div class="btn-group" style="margin-bottom:16px;">
            <?= krabice_filter_btn('aktivni', 'Aktivní', $filter) ?>
            <?= krabice_filter_btn('prirazeno', 'Přiřazené', $filter) ?>
            <?= krabice_filter_btn('vyrazeno', 'Vyřazené', $filter) ?>
            <?= krabice_filter_btn('vse', 'Vše', $filter) ?>
        </div>
    </div>

    <?php if (empty($rows)): ?>
        <div class="alert alert-info">Krabice je prázdná — nic v tomto filtru.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-condensed table-hover krabice-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Surovina</th>
                        <th>Dorazilo</th>
                        <th>Stav</th>
                        <th>Poznámka</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $stav = $r['krabice_stav'];
                    if ($stav === 'aktivni') {
                        $st_html = '<span class="label label-warning">v krabici</span>';
                    } elseif ($stav === 'prirazeno') {
                        $dod = $r['nabidka_dodavatel'] ? htmlspecialchars($r['nabidka_dodavatel']) : 'nabídka';
                        $st_html = '<span class="label label-success">→ ' . $dod . ' #' . (int)$r['krabice_id_nabidka'] . '</span>';
                    } else {
                        $st_html = '<span class="label label-default">vyřazeno</span>';
                    }
                    $dat = !empty($r['krabice_datum']) ? date('j.n.Y', strtotime($r['krabice_datum'])) : '—';
                    ?>
                    <tr class="krabice-row krabice-row-<?= htmlspecialchars($stav) ?>" data-req-id="<?= (int)$r['id'] ?>" style="cursor:pointer;">
                        <td><strong>#<?= (int)$r['id'] ?></strong></td>
                        <td>
                            <?= htmlspecialchars($r['surovina_nazev'] ?? '—') ?>
                            <?php if ((int)$r['priorita'] === 1): ?>
                                <span class="label label-danger" style="font-size:9px;">URGENT</span>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($dat) ?></td>
                        <td><?= $st_html ?></td>
                        <td style="font-size:12px;color:#666;max-width:280px;">
                            <?= $r['krabice_poznamka'] !== null && $r['krabice_poznamka'] !== ''
                                ? htmlspecialchars($r['krabice_poznamka'])
                                : '<span class="text-muted">—</span>' ?>
                        </td>
                        <td class="text-right">
                            <button type="button" class="btn btn-xs btn-default btn-open-req-detail" data-id="<?= (int)$r['id'] ?>">
                                Detail
                            </button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
