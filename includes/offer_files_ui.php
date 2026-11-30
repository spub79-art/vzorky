<?php
/**
 * Společné UI příloh nabídky — 3 řádky (TDS / COA / Ostatní) + překlasifikace.
 */
include_once(__DIR__ . '/boardFunctions.php');

function nabidka_file_type_meta($type) {
    $type = strtolower(trim((string)$type));
    if ($type === 'spec') {
        return ['key' => 'spec', 'label' => 'TDS', 'full' => 'TDS (Specifikace)', 'css' => 'tds'];
    }
    if ($type === 'lab') {
        return ['key' => 'lab', 'label' => 'COA', 'full' => 'COA (Laboratoř)', 'css' => 'coa'];
    }
    return ['key' => 'other', 'label' => 'Ostatní', 'full' => 'Ostatní', 'css' => 'other'];
}

/**
 * @return array<int, array{name:string,type:string,token:string}>
 */
function nabidka_parse_files_list($seznam_souboru) {
    $out = [];
    $seen = [];
    foreach (explode('^', (string)$seznam_souboru) as $pt) {
        $pt = trim($pt);
        if ($pt === '') continue;
        $parts = (strpos($pt, '~') !== false) ? explode('~', $pt, 2) : explode('|', $pt, 2);
        $name = trim($parts[0] ?? '');
        if ($name === '') continue;
        $type = strtolower(trim($parts[1] ?? 'other'));
        if ($type !== 'spec' && $type !== 'lab') $type = 'other';
        $token = $name . '~' . $type;
        if (isset($seen[$token])) continue;
        $seen[$token] = true;
        $out[] = ['name' => $name, 'type' => $type, 'token' => $token];
    }
    return $out;
}

function nabidka_files_dir_path(array $off, $surovina_nazev = '') {
    $link_doc = trim((string)($off['link_dokumentace'] ?? ''));
    if ($link_doc !== '' && strpos($link_doc, 'dir=') !== false) {
        $parsed = parse_url($link_doc);
        parse_str($parsed['query'] ?? '', $query_params);
        $dir = $query_params['dir'] ?? '';
        if ($dir !== '') return $dir;
    }
    $base_dir = (defined('IS_DEV') && IS_DEV) ? 'DEVEL_DOKUMENTACE_VZORKU' : 'DOKUMENTACE_VZORKU';
    $rid = (int)($off['id_pozadavek'] ?? 0);
    $oid = (int)($off['id'] ?? 0);
    $sur = $surovina_nazev !== '' ? $surovina_nazev : ($off['surovina_nazev'] ?? 'surovina');
    $dod = $off['dodavatel_nazev'] ?? 'Neznamy_dodavatel';
    $folder_req = $rid . '_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $sur);
    $folder_off = $oid . '_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $dod);
    return '/' . $base_dir . '/' . rawurlencode($folder_req) . '/' . rawurlencode($folder_off);
}

function nabidka_file_ext_icon($name) {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'], true)) {
        return 'glyphicon-picture';
    }
    if ($ext === 'pdf') return 'glyphicon-book';
    if (in_array($ext, ['xls', 'xlsx', 'csv'], true)) return 'glyphicon-list-alt';
    if (in_array($ext, ['doc', 'docx', 'odt'], true)) return 'glyphicon-font';
    return 'glyphicon-file';
}

/**
 * @param array $off nabídka
 * @param array $opts context, can_reclassify, surovina_nazev, show_missing
 */
function nabidka_render_files_tiles(array $off, array $opts = []) {
    $oid = (int)($off['id'] ?? 0);
    $files = nabidka_parse_files_list($off['seznam_souboru'] ?? '');
    $can_re = !empty($opts['can_reclassify']);
    $ctx = ($opts['context'] ?? 'detail') === 'fronta' ? 'fronta' : 'detail';
    $show_missing = array_key_exists('show_missing', $opts) ? !empty($opts['show_missing']) : true;
    $surovina = $opts['surovina_nazev'] ?? ($off['surovina_nazev'] ?? '');
    $dir = nabidka_files_dir_path($off, $surovina);
    $dl_base = 'https://nextcloud.lifefood.eu/index.php/apps/files/?dir=' . $dir . '&scrollto=';

    $by = ['spec' => [], 'lab' => [], 'other' => []];
    foreach ($files as $f) {
        $by[$f['type']][] = $f;
    }
    $has_any = count($files) > 0;

    $type_options = [
        'spec' => 'TDS',
        'lab' => 'COA',
        'other' => 'Ostatní',
    ];

    $render_file = function ($f) use ($dl_base, $oid, $can_re, $type_options) {
        $href = $dl_base . rawurlencode($f['name']);
        $icon = nabidka_file_ext_icon($f['name']);
        $cur = $f['type'];
        ?>
        <div class="of-file" data-token="<?= htmlspecialchars($f['token']) ?>">
            <a class="of-file-link" href="<?= htmlspecialchars($href) ?>" target="_blank" rel="noopener" title="Otevřít v Nextcloudu">
                <i class="glyphicon <?= $icon ?>"></i>
                <span class="of-file-name"><?= htmlspecialchars($f['name']) ?></span>
            </a>
            <?php if ($can_re): ?>
                <label class="of-type-wrap" title="Změnit typ dokumentu">
                    <span class="sr-only">Typ</span>
                    <select class="of-type-select form-control input-sm"
                            data-id="<?= $oid ?>"
                            data-token="<?= htmlspecialchars($f['token'], ENT_QUOTES) ?>"
                            data-current="<?= htmlspecialchars($cur) ?>">
                        <?php foreach ($type_options as $t => $lab): ?>
                            <option value="<?= $t ?>"<?= $t === $cur ? ' selected' : '' ?>><?= htmlspecialchars($lab) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
        </div>
        <?php
    };

    $rows = [
        'spec' => 'TDS',
        'lab' => 'COA',
        'other' => 'Ostatní',
    ];

    $wrap_class = $ctx === 'fronta' ? 'of-panel of-panel-fronta' : 'of-panel of-panel-detail rd-offer-files-box';
    ?>
    <div class="<?= $wrap_class ?>" data-offer-id="<?= $oid ?>">
        <div class="<?= $ctx === 'fronta' ? 'of-panel-head' : 'rd-offer-files-head' ?>">
            <i class="glyphicon glyphicon-paperclip"></i> Dokumenty
            <?php if ($can_re): ?>
                <span class="of-panel-hint">typ → potvrzení</span>
            <?php endif; ?>
        </div>
        <div class="of-rows">
            <?php if (!$has_any && !$show_missing): ?>
                <div class="of-empty text-muted">Žádné soubory.</div>
            <?php else:
                foreach ($rows as $type_key => $label):
                    $meta = nabidka_file_type_meta($type_key);
                    $list = $by[$type_key];
                    $is_missing = empty($list);
                    // Ostatní bez souborů nezobrazovat (jen TDS/COA sloty)
                    if ($is_missing && $type_key === 'other') continue;
                    if ($is_missing && !$show_missing) continue;
                    ?>
                    <div class="of-row of-row-<?= htmlspecialchars($meta['css']) ?><?= $is_missing ? ' is-missing' : '' ?>">
                        <span class="of-row-label"><?= htmlspecialchars($label) ?></span>
                        <div class="of-row-body">
                            <?php if ($is_missing): ?>
                                <span class="of-missing-text">
                                    <i class="glyphicon glyphicon-warning-sign"></i>
                                    chybí — nákup má dodat
                                </span>
                            <?php else:
                                foreach ($list as $f) {
                                    $render_file($f);
                                }
                            endif; ?>
                        </div>
                    </div>
                <?php endforeach;
            endif; ?>
        </div>
    </div>
    <?php
}
