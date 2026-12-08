<?php
/**
 * Mapa workflow — podle toho, co lidé dělají (ne inventura id_status).
 * Začátek: založení požadavku → konec: TEST OK.
 * (Provozní nápověda; zatím hlavně DEV.)
 */
include_once __DIR__ . '/boardFunctions.php';

/**
 * Hlavní postup nabízení (akce lidí).
 * status = typický id_status po dokončení kroku (orientační).
 * who_key = nakup|vyvoj|kvalita|lab|none
 */
function board_wf_mapa_main_steps() {
    return [
        [
            'id' => 'zalozeni',
            'label' => 'Založení požadavku',
            'who' => 'Vývoj',
            'who_key' => 'vyvoj',
            'phase' => 1,
            'status' => null,
            'after' => 'Karta vznikne, nákup hledá nabídku',
        ],
        [
            'id' => 'nabidka',
            'label' => 'Vložení nabídky s cenou',
            'who' => 'Nákup',
            'who_key' => 'nakup',
            'phase' => 1,
            'status' => 2,
            'after' => 'Čeká na CENA OK od vývoje',
        ],
        [
            'id' => 'cena_ok',
            'label' => 'CENA OK + poptávka',
            'who' => 'Vývoj',
            'who_key' => 'vyvoj',
            'phase' => 1,
            'status' => 3,
            'after' => 'Další krok: nákup nahraje TDS',
        ],
        [
            'id' => 'tds',
            'label' => 'Nahrát TDS',
            'who' => 'Nákup',
            'who_key' => 'nakup',
            'phase' => 2,
            'status' => 12,
            'after' => 'Jde automaticky ke kvalitě',
        ],
        [
            'id' => 'kvalita_ok',
            'label' => 'KVALITA OK (TDS)',
            'who' => 'Kvalita',
            'who_key' => 'kvalita',
            'phase' => 2,
            'status' => 13,
            'after' => 'Vývoj zkontroluje nutri',
        ],
        [
            'id' => 'nutri_ok',
            'label' => 'NUTRIČNÍ OK',
            'who' => 'Vývoj',
            'who_key' => 'vyvoj',
            'phase' => 2,
            'status' => 8,
            'after' => 'Nákup může objednat vzorek',
        ],
        [
            'id' => 'objednano',
            'label' => 'OBJEDNÁNO',
            'who' => 'Nákup',
            'who_key' => 'nakup',
            'phase' => 2,
            'status' => 11,
            'after' => 'Čeká se na doručení vzorku',
        ],
        [
            'id' => 'dorazilo',
            'label' => 'DORAZILO',
            'who' => 'Vývoj',
            'who_key' => 'vyvoj',
            'phase' => 3,
            'status' => 10,
            'after' => 'Vzorek v labu — technologický test',
        ],
        [
            'id' => 'test1_ok',
            'label' => 'TEST 1 OK',
            'who' => 'Vývoj / lab',
            'who_key' => 'lab',
            'phase' => 3,
            'status' => 16,
            'after' => 'Malý test OK — zůstává ve 3. fázi (COA není povinné)',
        ],
        [
            'id' => 'coa',
            'label' => 'COA (nahrát + COA OK)',
            'who' => 'Nákup → kvalita',
            'who_key' => 'kvalita',
            'phase' => 3,
            'status' => null,
            'after' => 'Doporučené před TEST 2 OK — soubor lab + schválení kvality',
        ],
        [
            'id' => 'test2_ok',
            'label' => 'TEST 2 OK',
            'who' => 'Vývoj / lab',
            'who_key' => 'lab',
            'phase' => 3,
            'status' => 6,
            'after' => 'Finální OK — uzavře požadavek (archiv)',
        ],
    ];
}

/** Odbočky, které se zase spojí s hlavní cestou. */
function board_wf_mapa_rejoin_branches() {
    return [
        [
            'id' => 'bez_ceny',
            'label' => 'Nabídka bez ceny',
            'who' => 'Nákup',
            'who_key' => 'nakup',
            'status' => 14,
            'from_after' => 'zalozeni',
            'join_at' => 'nabidka',
            'edge_out' => 'zatím bez ceny',
            'edge_back' => 'doplnit cenu → dál jako nabídka',
            'phase_col' => 1,
        ],
        [
            'id' => 'vzorek_mame',
            'label' => 'VZOREK MÁME',
            'who' => 'Vývoj (Nák−) → Nákup',
            'who_key' => 'nakup',
            'status' => 17,
            'from_after' => 'zalozeni',
            'join_at' => 'nabidka',
            'edge_out' => 'fyzický vzorek / etiketa',
            'edge_back' => 'dohnat cenu → 2, nebo bez ceny → 14',
            'phase_col' => 1,
        ],
        [
            'id' => 'doplnit',
            'label' => 'Doplnit dokumentaci',
            'who' => 'Nákup',
            'who_key' => 'nakup',
            'status' => 9,
            'from_after' => 'tds',
            'join_at' => 'kvalita_ok',
            'edge_out' => 'vrátit k doplnění',
            'edge_back' => 'po doplnění → znovu ke kvalitě / nutri',
            'phase_col' => 2,
        ],
    ];
}

/** Stavy mimo fáze (ne odbočky ve workflow). */
function board_wf_mapa_out_of_phase() {
    return [
        [
            'status' => 15,
            'label' => 'K ledu',
            'who' => '—',
            'who_key' => 'none',
            'action' => 'Mimo nástěnkové fáze · lze odledovat',
        ],
        [
            'status' => 5,
            'label' => 'KO',
            'who' => '—',
            'who_key' => 'none',
            'action' => 'Konec nabídky (#5 / #7)',
        ],
    ];
}

/** Index kroku podle id. */
function board_wf_mapa_step_index($step_id) {
    foreach (board_wf_mapa_main_steps() as $i => $s) {
        if ($s['id'] === $step_id) {
            return $i;
        }
    }
    return null;
}

/**
 * Kde „stojí“ nabídka v mapě akcí podle id_status.
 * @return string|null step id
 */
function board_wf_mapa_step_id_for_status($status_id) {
    $status_id = (int)$status_id;
    if ($status_id === 4) {
        $status_id = 10;
    }
    if (in_array($status_id, [5, 7, 15], true)) {
        return null;
    }
    if ($status_id === 14) {
        return 'bez_ceny';
    }
    if ($status_id === 17) {
        return 'vzorek_mame';
    }
    if ($status_id === 9) {
        return 'doplnit';
    }
    // Mapování: jsme „na“ kroku, který teprve čeká na akci (nebo právě po něm)
    $map = [
        2 => 'nabidka',      // čeká CENA OK → další akce je cena_ok
        3 => 'cena_ok',      // čeká TDS
        12 => 'tds',         // čeká kvalita
        13 => 'kvalita_ok',  // čeká nutri
        8 => 'nutri_ok',     // čeká objednáno
        11 => 'objednano',   // čeká dorazilo
        10 => 'dorazilo',    // čeká test
        16 => 'test1_ok',
        6 => 'test2_ok',
    ];
    return $map[$status_id] ?? null;
}

/**
 * Zbývající kroky od aktuálního stavu.
 * @return array{mode:string,current:?array,remaining:array,hint:string}
 */
function board_wf_mapa_next_for_status($status_id) {
    $status_id = (int)$status_id;
    $steps = board_wf_mapa_main_steps();

    if (nabidkaJeZamitnuta($status_id)) {
        return ['mode' => 'ko', 'current' => null, 'remaining' => [], 'hint' => 'Nabídka je zamítnutá (KO) — mimo fáze.'];
    }
    if (nabidkaJeOdlozena($status_id)) {
        return ['mode' => 'led', 'current' => null, 'remaining' => [], 'hint' => 'Nabídka je na ledu — mimo fáze; po odledování se vrátí do workflow.'];
    }

    if ($status_id === 14) {
        $rest = array_slice($steps, board_wf_mapa_step_index('nabidka'));
        array_unshift($rest, [
            'id' => 'bez_ceny',
            'label' => 'Nabídka bez ceny',
            'who' => 'Nákup',
            'who_key' => 'nakup',
            'status' => 14,
            'after' => 'Doplnit cenu → dál jako nabídka s cenou',
        ]);
        return [
            'mode' => 'side',
            'current' => $rest[0],
            'remaining' => $rest,
            'hint' => 'Odbočka: nákup doplní cenu, pak vývoj dělá CENA OK.',
        ];
    }
    if ($status_id === 17) {
        $rest = array_slice($steps, board_wf_mapa_step_index('nabidka'));
        array_unshift($rest, [
            'id' => 'vzorek_mame',
            'label' => 'VZOREK MÁME',
            'who' => 'Nákup',
            'who_key' => 'nakup',
            'status' => 17,
            'after' => 'Dohnat nabídku (cena → stav 2, nebo bez ceny → 14)',
        ]);
        return [
            'mode' => 'side',
            'current' => $rest[0],
            'remaining' => $rest,
            'hint' => 'Větev: fyzický vzorek u vývoje — nákup dožene cenu/TDS.',
        ];
    }
    if ($status_id === 9) {
        $rest = array_slice($steps, board_wf_mapa_step_index('kvalita_ok'));
        array_unshift($rest, [
            'id' => 'doplnit',
            'label' => 'Doplnit dokumentaci',
            'who' => 'Nákup',
            'who_key' => 'nakup',
            'status' => 9,
            'after' => 'Po doplnění znovu ke kvalitě / nutri',
        ]);
        return [
            'mode' => 'side',
            'current' => $rest[0],
            'remaining' => $rest,
            'hint' => 'Odbočka: nákup doplní dokumenty, pak se pokračuje KVALITA OK / nutri.',
        ];
    }

    $sid = board_wf_mapa_step_id_for_status($status_id);
    if ($sid === null) {
        return ['mode' => 'unknown', 'current' => null, 'remaining' => [], 'hint' => 'Neznámý stav #' . $status_id];
    }
    if ($sid === 'test2_ok') {
        return [
            'mode' => 'done',
            'current' => $steps[count($steps) - 1],
            'remaining' => [],
            'hint' => 'Hotovo — TEST 2 OK.',
        ];
    }

    // „Stojíme po dokončení kroku $sid“ → zbývá od dalšího; u čekání je další akce = ten krok?
    // Pro UX: zbývající = od aktuálního kroku včetně (co se teď má stát) dál.
    // Mapping výše: status 2 = nabidka hotová, čeká cena_ok → remaining od cena_ok
    $wait_for = [
        'nabidka' => 'cena_ok',
        'cena_ok' => 'tds',
        'tds' => 'kvalita_ok',
        'kvalita_ok' => 'nutri_ok',
        'nutri_ok' => 'objednano',
        'objednano' => 'dorazilo',
        'dorazilo' => 'test1_ok',
        'test1_ok' => 'coa',
        'coa' => 'test2_ok',
    ];
    $next_id = $wait_for[$sid] ?? $sid;
    $idx = board_wf_mapa_step_index($next_id);
    if ($idx === null) {
        $idx = board_wf_mapa_step_index($sid);
    }
    $remaining = array_slice($steps, (int)$idx);
    $hint = '';
    if (!empty($remaining[0])) {
        $hint = 'Teď: ' . $remaining[0]['who'] . ' — ' . $remaining[0]['label']
            . (!empty($remaining[0]['after']) ? ' (' . $remaining[0]['after'] . ')' : '');
    }

    return [
        'mode' => 'active',
        'current' => $remaining[0] ?? null,
        'remaining' => $remaining,
        'hint' => $hint,
    ];
}

function board_wf_mapa_node_is_current_status($node_status, $highlight_status) {
    if ($highlight_status === null || $node_status === null) {
        return false;
    }
    $highlight_status = (int)$highlight_status;
    $node_status = (int)$node_status;
    if ($highlight_status === 4 && $node_status === 10) {
        return true;
    }
    if ($highlight_status === 7 && $node_status === 5) {
        return true;
    }
    return $node_status === $highlight_status;
}

function board_wf_mapa_step_is_current(array $step, $highlight_status) {
    if ($highlight_status === null) {
        return false;
    }
    $sid = board_wf_mapa_step_id_for_status((int)$highlight_status);
    if ($sid !== null && isset($step['id']) && $step['id'] === $sid) {
        // zvýraznit krok, na kterém „stojíme“ (dokončený milestone) — raději další akci
        return false;
    }
    // zvýrazni krok, který se právě má stát
    $info = board_wf_mapa_next_for_status((int)$highlight_status);
    $cur = $info['current']['id'] ?? null;
    return $cur !== null && isset($step['id']) && $step['id'] === $cur;
}

/** Kartička kroku (akce člověka). */
function board_wf_mapa_render_step_card(array $step, $is_current = false) {
    $who_key = preg_replace('/[^a-z]/', '', strtolower((string)($step['who_key'] ?? 'none')));
    if ($who_key === '') {
        $who_key = 'none';
    }
    $st = $step['status'] ?? null;
    $html = '<div class="wf-mapa-step' . ($is_current ? ' is-current' : '') . ' wf-mapa-who-' . htmlspecialchars($who_key) . '"'
        . ($st !== null ? ' data-status="' . (int)$st . '"' : '')
        . (isset($step['id']) ? ' data-step="' . htmlspecialchars($step['id']) . '"' : '')
        . '>';
    $html .= '<div class="wf-mapa-step-top">';
    if ($st !== null) {
        $html .= '<span class="wf-mapa-st">#' . (int)$st . '</span>';
    } else {
        $html .= '<span class="wf-mapa-st wf-mapa-st-soft">start</span>';
    }
    $html .= '<span class="wf-mapa-dept">' . htmlspecialchars($step['who']) . '</span>';
    $html .= '</div>';
    $html .= '<div class="wf-mapa-label">' . htmlspecialchars($step['label']) . '</div>';
    if (!empty($step['after'])) {
        $html .= '<div class="wf-mapa-action">' . htmlspecialchars($step['after']) . '</div>';
    } elseif (!empty($step['action'])) {
        $html .= '<div class="wf-mapa-action">' . htmlspecialchars($step['action']) . '</div>';
    }
    $html .= '</div>';
    return $html;
}

function board_wf_mapa_render_stack(array $steps, $highlight_status = null) {
    $html = '';
    $n = count($steps);
    foreach ($steps as $i => $step) {
        $html .= board_wf_mapa_render_step_card($step, board_wf_mapa_step_is_current($step, $highlight_status));
        if ($i < $n - 1) {
            $html .= '<div class="wf-mapa-v-arrow" aria-hidden="true">↓</div>';
        }
    }
    return $html;
}

/**
 * Dvě cesty vedle sebe + šipka z pravé (mezikrok) zpět na začátek levé.
 */
function board_wf_mapa_render_parallel_paths(
    array $main_step,
    array $alt_step,
    $highlight_status,
    $main_title,
    $alt_title,
    $rejoin_label
) {
    $main_hi = board_wf_mapa_step_is_current($main_step, $highlight_status);
    $alt_hi = isset($alt_step['status']) && $highlight_status !== null
        && (int)$alt_step['status'] === (int)$highlight_status;

    $html = '<div class="wf-mapa-parallel">';
    $html .= '<div class="wf-mapa-lane wf-lane-main">';
    $html .= '<div class="wf-mapa-lane-head">' . htmlspecialchars($main_title) . '</div>';
    $html .= board_wf_mapa_render_step_card($main_step, $main_hi);
    $html .= '</div>';

    $html .= '<div class="wf-mapa-lane wf-lane-alt">';
    $html .= '<div class="wf-mapa-lane-head">' . htmlspecialchars($alt_title) . '</div>';
    $html .= board_wf_mapa_render_step_card($alt_step, $alt_hi);
    $html .= '<div class="wf-mapa-rejoin">';
    $html .= '<span class="wf-mapa-rejoin-arrow" aria-hidden="true">↖</span>';
    $html .= '<span class="wf-mapa-rejoin-txt">' . htmlspecialchars($rejoin_label) . '</span>';
    $html .= '</div>';
    $html .= '</div>';
    $html .= '</div>';
    return $html;
}

/** Pojmenovaná šipka mezi fázemi: od výstupního kroku ke vstupnímu. */
function board_wf_mapa_render_phase_bridge($from, $to, $action, $who, $bridge_cls = '') {
    $cls = 'wf-mapa-col-bridge' . ($bridge_cls !== '' ? ' ' . $bridge_cls : '');
    return '<div class="' . htmlspecialchars($cls) . '" title="' . htmlspecialchars($from . ' → ' . $to) . '">'
        . '<div class="wf-mapa-bridge-from">' . htmlspecialchars($from) . '</div>'
        . '<div class="wf-mapa-bridge-arrow" aria-hidden="true">→</div>'
        . '<div class="wf-mapa-bridge-act">' . htmlspecialchars($action) . '</div>'
        . '<div class="wf-mapa-bridge-who">' . htmlspecialchars($who) . '</div>'
        . '<div class="wf-mapa-bridge-to">' . htmlspecialchars($to) . '</div>'
        . '</div>';
}

/**
 * Fáze 1: založení → dvě cesty (s cenou | bez ceny) → CENA OK
 */
function board_wf_mapa_render_phase1_body($highlight_status = null) {
    $by = [];
    foreach (board_wf_mapa_main_steps() as $s) {
        $by[$s['id']] = $s;
    }

    $bez = [
        'id' => 'bez_ceny',
        'label' => 'Bez ceny / doplnit cenu',
        'who' => 'Nákup',
        'who_key' => 'nakup',
        'status' => 14,
        'after' => 'Mezikrok — po doplnění ceny dál jako nabídka s cenou',
    ];

    $html = '';
    $html .= board_wf_mapa_render_step_card($by['zalozeni'], board_wf_mapa_step_is_current($by['zalozeni'], $highlight_status));
    $html .= '<div class="wf-mapa-v-arrow" aria-hidden="true">↓ dvě možné cesty</div>';
    $html .= board_wf_mapa_render_parallel_paths(
        $by['nabidka'],
        $bez,
        $highlight_status,
        'Cesta s cenou',
        'Cesta bez ceny',
        'doplnit cenu → zpět na cestu s cenou'
    );
    $html .= '<div class="wf-mapa-v-arrow" aria-hidden="true">↓ spojení</div>';
    $html .= '<div class="wf-mapa-step-exit-wrap">';
    $html .= board_wf_mapa_render_step_card($by['cena_ok'], board_wf_mapa_step_is_current($by['cena_ok'], $highlight_status));
    $html .= '<div class="wf-mapa-step-exit-hint">odtud → 2. fáze</div>';
    $html .= '</div>';
    return $html;
}

/**
 * Fáze 2 — stejný vzor jako fáze 1:
 * TDS → dvě cesty (OK | doplnit) → spojení → NUTRI → OBJEDNÁNO
 */
function board_wf_mapa_render_phase2_body($highlight_status = null) {
    $by = [];
    foreach (board_wf_mapa_main_steps() as $s) {
        $by[$s['id']] = $s;
    }

    $dop = [
        'id' => 'doplnit',
        'label' => 'Doplnit dokumentaci',
        'who' => 'Nákup',
        'who_key' => 'nakup',
        'status' => 9,
        'after' => 'Mezikrok — po doplnění dál jako po KVALITA OK',
    ];

    $html = '';
    $html .= '<div class="wf-mapa-step-entry-wrap">';
    $html .= '<div class="wf-mapa-step-entry-hint">vstup z 1. fáze</div>';
    $html .= board_wf_mapa_render_step_card($by['tds'], board_wf_mapa_step_is_current($by['tds'], $highlight_status));
    $html .= '</div>';
    $html .= '<div class="wf-mapa-v-arrow" aria-hidden="true">↓ dvě možné cesty</div>';
    $html .= board_wf_mapa_render_parallel_paths(
        $by['kvalita_ok'],
        $dop,
        $highlight_status,
        'Cesta s kompletní dokumentací',
        'Cesta s doplněním',
        'doplnit dokumenty → zpět na cestu s KVALITA OK'
    );
    $html .= '<div class="wf-mapa-v-arrow" aria-hidden="true">↓ spojení</div>';
    $html .= board_wf_mapa_render_step_card($by['nutri_ok'], board_wf_mapa_step_is_current($by['nutri_ok'], $highlight_status));
    $html .= '<div class="wf-mapa-v-arrow" aria-hidden="true">↓</div>';
    $html .= '<div class="wf-mapa-step-exit-wrap">';
    $html .= board_wf_mapa_render_step_card($by['objednano'], board_wf_mapa_step_is_current($by['objednano'], $highlight_status));
    $html .= '<div class="wf-mapa-step-exit-hint">odtud → 3. fáze</div>';
    $html .= '</div>';
    return $html;
}

/**
 * Fáze 3: DORAZILO → TEST 1 OK → COA (doporučené) → TEST 2 OK
 */
function board_wf_mapa_render_phase3_body($highlight_status = null) {
    $by = [];
    foreach (board_wf_mapa_main_steps() as $s) {
        $by[$s['id']] = $s;
    }

    $html = '';
    $html .= '<div class="wf-mapa-step-entry-wrap">';
    $html .= '<div class="wf-mapa-step-entry-hint">vstup z 2. fáze</div>';
    $html .= board_wf_mapa_render_step_card($by['dorazilo'], board_wf_mapa_step_is_current($by['dorazilo'], $highlight_status));
    $html .= '</div>';
    $html .= '<div class="wf-mapa-v-arrow" aria-hidden="true">↓</div>';
    $html .= board_wf_mapa_render_step_card($by['test1_ok'], board_wf_mapa_step_is_current($by['test1_ok'], $highlight_status));
    $html .= '<div class="wf-mapa-v-arrow" aria-hidden="true">↓</div>';
    $html .= board_wf_mapa_render_step_card($by['coa'], board_wf_mapa_step_is_current($by['coa'], $highlight_status));
    $html .= '<div class="wf-mapa-coa-note">'
        . '<strong>TEST 1 OK (#16)</strong> = malý test, zůstává na nástěnce. '
        . '<strong>COA</strong> před 2. testem doporučené (ne tvrdý gate). '
        . '<strong>TEST 2 OK (#6)</strong> = finále, uzavře požadavek.'
        . '</div>';
    $html .= '<div class="wf-mapa-v-arrow" aria-hidden="true">↓</div>';
    $html .= board_wf_mapa_render_step_card($by['test2_ok'], board_wf_mapa_step_is_current($by['test2_ok'], $highlight_status));
    return $html;
}

/** Celá legenda — 3 široké sloupce + pojmenované přechody mezi fázemi. */
function board_wf_mapa_render_legend($highlight_status = null) {
    $highlight_status = $highlight_status !== null ? (int)$highlight_status : null;

    $phases_meta = [
        1 => ['title' => '1 · Výběr', 'sub' => 'založení → CENA OK', 'cls' => 'wf-col-1'],
        2 => ['title' => '2 · Dokumenty', 'sub' => 'TDS → objednávka', 'cls' => 'wf-col-2'],
        3 => ['title' => '3 · Testování', 'sub' => 'dorazilo → TEST 1 → COA → TEST 2', 'cls' => 'wf-col-3'],
    ];

    $bridges = [
        1 => [
            'from' => 'CENA OK',
            'to' => 'Nahrát TDS',
            'action' => 'nahrát TDS',
            'who' => 'Nákup',
            'cls' => 'wf-bridge-1',
        ],
        2 => [
            'from' => 'OBJEDNÁNO',
            'to' => 'DORAZILO',
            'action' => 'dorazí vzorek',
            'who' => 'Vývoj',
            'cls' => 'wf-bridge-2',
        ],
    ];

    $html = '<div class="wf-mapa">';
    $html .= '<p class="wf-mapa-intro text-muted">'
        . 'Postup shora dolů. Kde jsou dvě cesty, jdou <strong>vedle sebe</strong> '
        . '(↖ šipka = mezikrok se vrátí na hlavní cestu). '
        . 'Šipky mezi fázemi = přechod (odkud → kam + akce). '
        . 'Ve 3. fázi: DORAZILO → TEST 1 OK → COA → TEST 2 OK.'
        . '</p>';

    $html .= '<div class="wf-mapa-legend-depts">';
    $html .= '<span class="wf-mapa-dept-pill wf-mapa-who-nakup">Nákup</span>';
    $html .= '<span class="wf-mapa-dept-pill wf-mapa-who-vyvoj">Vývoj</span>';
    $html .= '<span class="wf-mapa-dept-pill wf-mapa-who-kvalita">Kvalita</span>';
    $html .= '<span class="wf-mapa-dept-pill wf-mapa-who-lab">Lab / vývoj</span>';
    $html .= '<span class="text-muted wf-mapa-legend-hint">barevný levý okraj karty = oddělení (kdo to dělá)</span>';
    $html .= '</div>';
    $html .= '<div class="wf-mapa-legend-phases">';
    $html .= '<span class="wf-mapa-phase-swatch wf-phase-swatch-1">1 · Výběr</span>';
    $html .= '<span class="wf-mapa-phase-swatch wf-phase-swatch-2">2 · Dokumenty</span>';
    $html .= '<span class="wf-mapa-phase-swatch wf-phase-swatch-3">3 · Testování</span>';
    $html .= '<span class="text-muted wf-mapa-legend-hint">šedé / béžové podbarvení = fáze nástěnky (ne oddělení)</span>';
    $html .= '</div>';

    $html .= '<div class="wf-mapa-cols" role="img" aria-label="Mapa workflow ve třech fázích">';
    foreach ([1, 2, 3] as $phase) {
        $meta = $phases_meta[$phase];
        $html .= '<div class="wf-mapa-col ' . $meta['cls'] . '">';
        $html .= '<div class="wf-mapa-col-head">';
        $html .= '<div class="wf-mapa-col-title">' . htmlspecialchars($meta['title']) . '</div>';
        $html .= '<div class="wf-mapa-col-sub">' . htmlspecialchars($meta['sub']) . '</div>';
        $html .= '</div><div class="wf-mapa-col-body">';

        if ($phase === 1) {
            $html .= board_wf_mapa_render_phase1_body($highlight_status);
        } elseif ($phase === 2) {
            $html .= board_wf_mapa_render_phase2_body($highlight_status);
        } else {
            $html .= board_wf_mapa_render_phase3_body($highlight_status);
        }

        $html .= '</div></div>';
        if (isset($bridges[$phase])) {
            $b = $bridges[$phase];
            $html .= board_wf_mapa_render_phase_bridge(
                $b['from'],
                $b['to'],
                $b['action'],
                $b['who'],
                $b['cls']
            );
        }
    }
    $html .= '</div>';

    $html .= '<div class="wf-mapa-out">';
    $html .= '<div class="wf-mapa-out-head">Mimo fáze</div>';
    $html .= '<div class="wf-mapa-out-hint text-muted">Mimo aktivní postup na nástěnce (filtr KO / Led) — nepatří do tří fází výše.</div>';
    $html .= '<div class="wf-mapa-out-row">';
    foreach (board_wf_mapa_out_of_phase() as $out) {
        $cls = ((int)$out['status'] === 15) ? 'wf-mapa-out-led' : 'wf-mapa-out-ko';
        $hi = board_wf_mapa_node_is_current_status($out['status'], $highlight_status);
        $html .= '<div class="wf-mapa-out-card ' . $cls . '">';
        $html .= board_wf_mapa_render_step_card($out, $hi);
        $html .= '</div>';
    }
    $html .= '</div></div>';

    $html .= '<div class="wf-mapa-note-box">'
        . '<strong>Přechod do 3. sloupce nástěnky</strong> až po akci <strong>OBJEDNÁNO</strong> (nákup). '
        . 'KVALITA OK ani NUTRI OK samy o sobě kartu do testování nepřesunou.'
        . '</div>';

    $html .= '</div>';
    return $html;
}

/** Kompaktní „kam dál“ v detailu. */
function board_wf_mapa_render_next_strip(array $off) {
    $st = (int)($off['id_status'] ?? 0);
    $info = board_wf_mapa_next_for_status($st);
    $html = '<div class="wf-mapa-next">';
    $html .= '<div class="wf-mapa-next-head">'
        . '<i class="glyphicon glyphicon-road"></i> Kam dál'
        . ' <span class="text-muted">· stav #' . $st . '</span>'
        . '</div>';
    $html .= '<p class="wf-mapa-next-hint">' . htmlspecialchars($info['hint']) . '</p>';

    if (!empty($info['remaining'])) {
        $html .= '<ol class="wf-mapa-next-list">';
        foreach ($info['remaining'] as $j => $node) {
            $cls = $j === 0 ? ' is-now' : '';
            $html .= '<li class="' . $cls . '">';
            if (isset($node['status']) && $node['status'] !== null) {
                $html .= '<code>#' . (int)$node['status'] . '</code> ';
            }
            $html .= htmlspecialchars($node['label'])
                . ' <span class="text-muted">(' . htmlspecialchars($node['who']) . ')</span>';
            $act = $node['after'] ?? ($node['action'] ?? '');
            if ($j === 0 && $act !== '') {
                $html .= '<div class="wf-mapa-next-act">' . htmlspecialchars($act) . '</div>';
            }
            $html .= '</li>';
        }
        $html .= '</ol>';
    }

    $html .= '<button type="button" class="btn btn-xs btn-default btn-wf-mapa-open" data-status="' . $st . '">'
        . '<i class="glyphicon glyphicon-map-marker"></i> Celá mapa</button>';
    $html .= '</div>';
    return $html;
}
