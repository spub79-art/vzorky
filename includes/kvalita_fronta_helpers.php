<?php
/**
 * Fronta kvality — checklist + sestavení položek.
 */

function kvalita_req_certs(array $req) {
    return [
        'bio' => !empty($req['bio']),
        'vegan' => !empty($req['vegan']),
        'bezlepek' => !empty($req['bezlepek']),
        'kosher' => !empty($req['kosher']),
        'halal' => !empty($req['halal']),
    ];
}

/**
 * Checklist podle certifikací na požadavku — bez zbytečných BIO otázek, když BIO není.
 */
function kvalita_checklist_steps(array $req = []) {
    $c = kvalita_req_certs($req);
    $steps = [];

    $slozeni_hint = $c['bio']
        ? 'Nic, co nesmí do BIO výroby. Natural ≠ BIO a ≠ bezpečné.'
        : 'Složení sedí? Nic zakázaného / podezřelého pro tuto poptávku?';
    $steps[] = [
        'id' => 'slozeni',
        'label' => 'Složení / zakázané látky',
        'hint' => $slozeni_hint,
        'required' => true,
    ];

    if ($c['bio']) {
        $steps[] = [
            'id' => 'natural_bio',
            'label' => 'Natural vs BIO',
            'hint' => 'Dodavatel píše Natural / konvenční? Požadavek je BIO — nesmí projít jen „natural“.',
            'required' => true,
        ];
        $steps[] = [
            'id' => 'bio_cert',
            'label' => 'BIO certifikace v TDS',
            'hint' => 'Je v TDS / přílohách jasná BIO deklarace / certifikát odpovídající poptávce?',
            'required' => true,
        ];
    }

    if ($c['vegan']) {
        $steps[] = [
            'id' => 'vegan',
            'label' => 'Vegan',
            'hint' => 'Požadavek je vegan — žádné živočišné složky, želatina, mléko, … v TDS?',
            'required' => true,
        ];
    }

    if ($c['bezlepek']) {
        $steps[] = [
            'id' => 'bezlepek',
            'label' => 'Bezlepkové',
            'hint' => 'Požadavek je bezlepkový — ověř deklaraci / kontaminaci lepkem v TDS.',
            'required' => true,
        ];
    }

    if ($c['kosher']) {
        $steps[] = [
            'id' => 'kosher',
            'label' => 'Kosher',
            'hint' => 'Požadavek je kosher — je v dokumentaci odpovídající označení / certifikát?',
            'required' => true,
        ];
    }

    if ($c['halal']) {
        $steps[] = [
            'id' => 'halal',
            'label' => 'Halal',
            'hint' => 'Požadavek je halal — je v dokumentaci odpovídající označení / certifikát?',
            'required' => true,
        ];
    }

    $steps[] = [
        'id' => 'alergeny',
        'label' => 'Alergeny / kontaminace',
        'hint' => 'Alergeny, křížová kontaminace, relevantní varování.',
        'required' => true,
    ];
    $steps[] = [
        'id' => 'dokumenty',
        'label' => 'TDS kompletní a čitelný',
        'hint' => 'Jdou dohledat klíčové údaje? Nic zásadního nechybí?',
        'required' => true,
    ];
    $steps[] = [
        'id' => 'parametry',
        'label' => 'Parametry vs poptávka',
        'hint' => 'Nesoustřeď se jen na jednu věc — sedí celek s tím, co vývoj poptává?',
        'required' => true,
    ];

    return $steps;
}

/** HTML badge certifikací (stejný vizuál jako na kartě požadavku). */
function kvalita_cert_badges_html(array $req) {
    ob_start();
    if (!empty($req['bio'])) {
        echo '<span class="badge-modern badge-bio"><i class="glyphicon glyphicon-leaf"></i> BIO</span>';
    }
    if (!empty($req['vegan'])) {
        echo '<span class="badge-modern badge-vegan"><i class="glyphicon glyphicon-apple"></i> Vegan</span>';
    }
    if (!empty($req['bezlepek'])) {
        echo '<span class="badge-modern badge-bezlepek"><i class="glyphicon glyphicon-grain"></i> Bezlepek</span>';
    }
    if (!empty($req['kosher'])) {
        echo '<span class="badge-modern badge-kosher">Kosher</span>';
    }
    if (!empty($req['halal'])) {
        echo '<span class="badge-modern badge-halal">Halal</span>';
    }
    return trim(ob_get_clean());
}

function kvalita_parse_checklist($raw) {
    if ($raw === null || $raw === '') {
        return [];
    }
    if (is_array($raw)) {
        return $raw;
    }
    $j = json_decode((string)$raw, true);
    return is_array($j) ? $j : [];
}

/** Stav kroku: '' | 'ok' | 'vyhrada' (true/1 = ok). */
function kvalita_step_mode($val) {
    if ($val === null || $val === '' || $val === false || $val === 0 || $val === '0') {
        return '';
    }
    if ($val === 'vyhrada') {
        return 'vyhrada';
    }
    return 'ok';
}

function kvalita_checklist_progress(array $steps, array $state) {
    $total = 0;
    $done = 0;
    $pending = [];

    foreach ($steps as $s) {
        $total++;
        $mode = kvalita_step_mode($state[$s['id']] ?? null);
        // ok = hotovo; pending i stará „vyhrada“ = nezaškrtnuté (výhrada při schválení)
        if ($mode === 'ok') {
            $done++;
        } else {
            $pending[] = $s;
        }
    }

    $all_clean = ($total > 0 && count($pending) === 0);
    $pct = $total > 0 ? (int)round(100 * $done / $total) : 0;
    return [
        'done' => $done,
        'total' => $total,
        'pct' => $pct,
        'all_required' => $all_clean, // zpětná kompatibilita (COA gate)
        'all_clean' => $all_clean,
        'has_vyhrady' => count($pending) > 0,
        'pending' => $pending,
        'vyhrady' => $pending,
    ];
}

/** Sloupec textu výhrad po schválení TDS. */
function kvalita_has_vyhrady_column($conn) {
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    $has = false;
    $r = @mysqli_query($conn, "SHOW COLUMNS FROM pozadavky_nabidky LIKE 'kvalita_vyhrady_text'");
    if ($r && mysqli_num_rows($r) > 0) {
        $has = true;
    }
    return $has;
}

/** Sloupec textu výhrad po schválení COA. */
function coa_has_vyhrady_column($conn) {
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    $has = false;
    $r = @mysqli_query($conn, "SHOW COLUMNS FROM pozadavky_nabidky LIKE 'coa_vyhrady_text'");
    if ($r && mysqli_num_rows($r) > 0) {
        $has = true;
    }
    return $has;
}

/** Lidský souhrn výhrad z checklistu (+ volitelná poznámka). */
function kvalita_format_vyhrady_text(array $steps, array $state, $note = '') {
    $labels = [];
    foreach ($steps as $s) {
        if (kvalita_step_mode($state[$s['id']] ?? null) === 'vyhrada') {
            $labels[] = $s['label'];
        }
    }
    $text = implode('; ', $labels);
    $note = trim((string)$note);
    if ($note !== '') {
        $text = $text !== '' ? ($text . ' — ' . $note) : $note;
    }
    return $text;
}

function kvalita_has_checklist_column($conn) {
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    $has = false;
    $r = @mysqli_query($conn, "SHOW COLUMNS FROM pozadavky_nabidky LIKE 'kvalita_checklist'");
    if ($r && mysqli_num_rows($r) > 0) {
        $has = true;
    }
    return $has;
}

/** Sloupce fronty COA (coa_checklist + coa_schvaleno). */
function coa_has_columns($conn) {
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    $has = false;
    $r = @mysqli_query($conn, "SHOW COLUMNS FROM pozadavky_nabidky LIKE 'coa_schvaleno'");
    if ($r && mysqli_num_rows($r) > 0) {
        $has = true;
    }
    return $has;
}

/**
 * Checklist COA — jiný než TDS (šarže / analyty / limity).
 * Certifikační body jen když je má požadavek.
 */
function coa_checklist_steps(array $req = []) {
    $c = kvalita_req_certs($req);
    $steps = [];

    $steps[] = [
        'id' => 'identita',
        'label' => 'Produkt / identita',
        'hint' => 'COA sedí na tuhle surovinu / nabídku — ne cizí dokument.',
        'required' => true,
    ];
    $steps[] = [
        'id' => 'sarze',
        'label' => 'Šarže (LOT)',
        'hint' => 'Číslo na COA = zadaná šarže u nabídky.',
        'required' => true,
    ];
    $steps[] = [
        'id' => 'datumy',
        'label' => 'Datumy',
        'hint' => 'Datum analýzy / výroby / expirace dává smysl — nic starého ani chybějícího.',
        'required' => true,
    ];
    $steps[] = [
        'id' => 'vs_tds',
        'label' => 'Výsledky vs TDS',
        'hint' => 'Klíčové parametry v limitech specifikace — ne jen „pass / conforms“.',
        'required' => true,
    ];
    $steps[] = [
        'id' => 'rizika',
        'label' => 'Rizikové analyty',
        'hint' => 'Kovy / mikro / mykotoxiny / jiné limity relevantní pro typ suroviny jsou pokryté a OK.',
        'required' => true,
    ];

    if ($c['bio']) {
        $steps[] = [
            'id' => 'cert_bio',
            'label' => 'BIO na šarži',
            'hint' => 'BIO deklarace / certifikát platí pro tuto šarži, ne jen obecně u dodavatele.',
            'required' => true,
        ];
    }
    if ($c['vegan']) {
        $steps[] = [
            'id' => 'cert_vegan',
            'label' => 'Vegan na šarži',
            'hint' => 'Vegan deklarace sedí na tuto šarži.',
            'required' => true,
        ];
    }
    if ($c['bezlepek']) {
        $steps[] = [
            'id' => 'cert_bezlepek',
            'label' => 'Bezlepkové na šarži',
            'hint' => 'Bezlepková deklarace / limity lepku na této šarži.',
            'required' => true,
        ];
    }
    if ($c['kosher']) {
        $steps[] = [
            'id' => 'cert_kosher',
            'label' => 'Kosher na šarži',
            'hint' => 'Kosher označení odpovídá této šarži.',
            'required' => true,
        ];
    }
    if ($c['halal']) {
        $steps[] = [
            'id' => 'cert_halal',
            'label' => 'Halal na šarži',
            'hint' => 'Halal označení odpovídá této šarži.',
            'required' => true,
        ];
    }

    $steps[] = [
        'id' => 'kompletni',
        'label' => 'COA kompletní',
        'hint' => 'Čitelné, vydavatel jasný, nic zásadního nechybí → lze pustit k výrobnímu testu.',
        'required' => true,
    ];

    return $steps;
}

/**
 * Fronta COA: má ~lab, coa_schvaleno=0, nabídka aktivní (ne 5/6/7).
 */
function coa_build_fronta(array $pozadavky) {
    $items = [];
    foreach ($pozadavky as $req) {
        if (empty($req['nabidky_pole']) || !is_array($req['nabidky_pole'])) {
            continue;
        }
        foreach ($req['nabidky_pole'] as $off) {
            $st = (int)($off['id_status'] ?? 0);
            if (in_array($st, [5, 6, 7], true)) {
                continue;
            }
            // Stav 12 = Fronta TDS — COA checklist je na stejné kartě vedle TDS
            if ($st === 12) {
                continue;
            }
            if (function_exists('nabidkaJeSkryta') && nabidkaJeSkryta($st)) {
                continue;
            }
            if (!empty($off['coa_schvaleno'])) {
                continue;
            }
            [$has_spec, $has_lab] = function_exists('nabidka_parse_file_flags')
                ? nabidka_parse_file_flags($off['seznam_souboru'] ?? '')
                : [false, strpos((string)($off['seznam_souboru'] ?? ''), '~lab') !== false];
            if (!$has_lab) {
                continue;
            }

            $steps = coa_checklist_steps($req);
            $state = kvalita_parse_checklist($off['coa_checklist'] ?? '');
            $prog = kvalita_checklist_progress($steps, $state);

            $days = 0;
            $updated = $off['updated_at'] ?? $req['datumPozadavek'] ?? null;
            if ($updated) {
                $ts = strtotime($updated);
                if ($ts) {
                    $days = max(0, (int)floor((time() - $ts) / 86400));
                }
            }

            $prio = (int)($req['priorita'] ?? 0);
            $prod_urg = (int)($req['produkt_urgent'] ?? 0);
            $score = ($prio ? 1000 : 0) + ($prod_urg ? 500 : 0) + min(200, $days * 10) - $prog['done'];

            $items[] = [
                'offer' => $off,
                'req' => $req,
                'steps' => $steps,
                'state' => $state,
                'progress' => $prog,
                'days' => $days,
                'score' => $score,
                'prio' => $prio,
                'req_id' => (int)($req['id'] ?? 0),
                'actionable' => true,
                'kind' => 'coa',
            ];
        }
    }

    usort($items, function ($a, $b) {
        if ($a['score'] !== $b['score']) {
            return $b['score'] <=> $a['score'];
        }
        return ((int)$a['offer']['id']) <=> ((int)$b['offer']['id']);
    });

    return $items;
}

/**
 * Jedna fronta: TDS (stav 12) + COA-only (lab, neschváleno, mimo stav 12).
 * Bez duplicit — coa_build_fronta vynechává stav 12 (dual checklist na TDS kartě).
 */
function kvalita_build_unified_fronta(array $pozadavky, $include_coa = true) {
    $items = kvalita_build_fronta($pozadavky);
    if ($include_coa) {
        $items = array_merge($items, coa_build_fronta($pozadavky));
    }
    usort($items, function ($a, $b) {
        if ($a['score'] !== $b['score']) {
            return $b['score'] <=> $a['score'];
        }
        return ((int)$a['offer']['id']) <=> ((int)$b['offer']['id']);
    });
    return $items;
}

/** Barvy pro sourozenecké nabídky stejné suroviny. */
function kvalita_offer_color($index) {
    $palette = ['#2980b9', '#8e44ad', '#16a085', '#d35400', '#c0392b', '#2c3e50'];
    return $palette[$index % count($palette)];
}

/**
 * Aktivní nabídka na stejném požadavku (ne KO / led / hotovo).
 */
function kvalita_offer_is_sibling_candidate(array $off) {
    $st = (int)($off['id_status'] ?? 0);
    if (function_exists('nabidkaJeSkryta') && nabidkaJeSkryta($st)) {
        return false;
    }
    if (in_array($st, [6, 5, 7], true)) {
        return false;
    }
    return true;
}

/**
 * Sestaví flat položky fronty:
 * - stav 12 + TDS
 * - uvízlé CENA OK (3) + TDS (auto-předání neskoklo — ať je kvalita stejně vidí)
 */
function kvalita_build_fronta(array $pozadavky) {
    $items = [];
    foreach ($pozadavky as $req) {
        if (empty($req['nabidky_pole']) || !is_array($req['nabidky_pole'])) {
            continue;
        }
        foreach ($req['nabidky_pole'] as $off) {
            $st = (int)($off['id_status'] ?? 0);
            if ($st !== 12 && $st !== 3) {
                continue;
            }
            [$has_spec] = function_exists('nabidka_parse_file_flags')
                ? nabidka_parse_file_flags($off['seznam_souboru'] ?? '')
                : [strpos((string)($off['seznam_souboru'] ?? ''), '~spec') !== false];
            if (!$has_spec) {
                continue;
            }
            // Stav 3 bez schválené ceny vývojem nepatří kvalitě
            if ($st === 3 && function_exists('nabidkaMaCenuSchvalenouVyvojem')
                && !nabidkaMaCenuSchvalenouVyvojem($off['pozadovane_mnozstvi'] ?? '')) {
                continue;
            }

            $steps = kvalita_checklist_steps($req);
            $state = kvalita_parse_checklist($off['kvalita_checklist'] ?? '');
            $prog = kvalita_checklist_progress($steps, $state);

            $days = 0;
            $updated = $off['updated_at'] ?? $req['datumPozadavek'] ?? null;
            if ($updated) {
                $ts = strtotime($updated);
                if ($ts) {
                    $days = max(0, (int)floor((time() - $ts) / 86400));
                }
            }

            $prio = (int)($req['priorita'] ?? 0);
            $prod_urg = (int)($req['produkt_urgent'] ?? 0);
            $score = ($prio ? 1000 : 0) + ($prod_urg ? 500 : 0) + min(200, $days * 10) - $prog['done'];

            $items[] = [
                'offer' => $off,
                'req' => $req,
                'steps' => $steps,
                'state' => $state,
                'progress' => $prog,
                'days' => $days,
                'score' => $score,
                'prio' => $prio,
                'req_id' => (int)($req['id'] ?? 0),
                'actionable' => true,
                'kind' => 'tds',
            ];
        }
    }

    usort($items, function ($a, $b) {
        if ($a['score'] !== $b['score']) {
            return $b['score'] <=> $a['score'];
        }
        return ((int)$a['offer']['id']) <=> ((int)$b['offer']['id']);
    });

    return $items;
}

/**
 * Placeholder sourozenec — stejná surovina, ještě ne u kvality (např. čeká TDS).
 */
function kvalita_build_sibling_placeholder(array $req, array $off) {
    $st = (int)($off['id_status'] ?? 0);
    [$has_spec] = function_exists('nabidka_parse_file_flags')
        ? nabidka_parse_file_flags($off['seznam_souboru'] ?? '')
        : [strpos((string)($off['seznam_souboru'] ?? ''), '~spec') !== false];

    if ($st === 12 && $has_spec) {
        $why = 'U kvality';
    } elseif ($st === 3 && $has_spec) {
        $why = 'TDS nahráno — čeká předání / kontrolu kvality';
    } elseif (!$has_spec) {
        $why = 'Čeká na nahrání TDS (pak automaticky kvalitě)';
    } elseif ($st === 3) {
        $why = 'TDS má být — čeká auto-předání / nákup';
    } elseif ($st === 13) {
        $why = 'Už u vývoje (nutri)';
    } elseif ($st === 8) {
        $why = 'Nutri OK — čeká objednávku';
    } else {
        $why = 'Zatím není ve frontě kvality (stav ' . $st . ')';
    }

    return [
        'offer' => $off,
        'req' => $req,
        'steps' => [],
        'state' => [],
        'progress' => ['done' => 0, 'total' => 0, 'pct' => 0, 'all_required' => false],
        'days' => 0,
        'score' => 0,
        'prio' => (int)($req['priorita'] ?? 0),
        'req_id' => (int)($req['id'] ?? 0),
        'actionable' => false,
        'waiting_reason' => $why,
    ];
}

/**
 * Seskupí položky podle požadavku — 2+ nabídek stejné suroviny vedle sebe.
 * Do skupiny doplní i sourozence, kteří ještě nejsou ve stavu 12 (vizuální oddělení).
 * Řazení skupin = jako plachta: novější aktivita (historie) nahoru.
 *
 * @param array<int,int> $activity_map req_id → unix ts (historie_last_activity_map)
 * @return array<int, array{req:array,prio:int,score:int,items:array}>
 */
function kvalita_group_fronta(array $items, array $pozadavky = [], array $activity_map = []) {
    $groups = [];
    foreach ($items as $it) {
        $rid = (int)$it['req_id'];
        if (!isset($groups[$rid])) {
            $groups[$rid] = [
                'req' => $it['req'],
                'prio' => $it['prio'],
                'score' => $it['score'],
                'items' => [],
            ];
        }
        $groups[$rid]['items'][] = $it;
        if ($it['score'] > $groups[$rid]['score']) {
            $groups[$rid]['score'] = $it['score'];
        }
        if ($it['prio']) {
            $groups[$rid]['prio'] = 1;
        }
    }

    // Doplnit sourozence ze stejného požadavku (i když ještě nejsou u kvality)
    foreach ($groups as $rid => &$g) {
        $req = $pozadavky[$rid] ?? $g['req'];
        $have = [];
        foreach ($g['items'] as $it) {
            $have[(int)$it['offer']['id']] = true;
        }
        if (!empty($req['nabidky_pole']) && is_array($req['nabidky_pole'])) {
            foreach ($req['nabidky_pole'] as $off) {
                $oid = (int)($off['id'] ?? 0);
                if ($oid <= 0 || isset($have[$oid])) {
                    continue;
                }
                if (!kvalita_offer_is_sibling_candidate($off)) {
                    continue;
                }
                $g['items'][] = kvalita_build_sibling_placeholder($req, $off);
                $have[$oid] = true;
            }
        }
    }
    unset($g);

    foreach ($groups as &$g) {
        usort($g['items'], function ($a, $b) {
            // Nejdřív actionable (u kvality), pak podle id
            $aa = !empty($a['actionable']) ? 0 : 1;
            $ba = !empty($b['actionable']) ? 0 : 1;
            if ($aa !== $ba) {
                return $aa <=> $ba;
            }
            return ((int)$a['offer']['id']) <=> ((int)$b['offer']['id']);
        });
        foreach ($g['items'] as $i => &$it) {
            $it['color'] = kvalita_offer_color($i);
            $it['sibling_index'] = $i;
            $it['sibling_count'] = count($g['items']);
        }
        unset($it);
    }
    unset($g);

    $list = array_values($groups);
    usort($list, function ($a, $b) use ($activity_map) {
        $ida = (int)($a['req']['id'] ?? 0);
        $idb = (int)($b['req']['id'] ?? 0);
        $ta = $activity_map[$ida] ?? (strtotime($a['req']['datumPozadavek'] ?? '') ?: 0);
        $tb = $activity_map[$idb] ?? (strtotime($b['req']['datumPozadavek'] ?? '') ?: 0);
        if ($ta === $tb) {
            return $idb <=> $ida;
        }
        return $tb <=> $ta;
    });
    return $list;
}
