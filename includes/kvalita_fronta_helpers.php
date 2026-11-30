<?php
/**
 * Fronta kvality — checklist + sestavení položek (MVP).
 */

function kvalita_checklist_steps(array $req = []) {
    $bio = !empty($req['bio']);
    $steps = [
        [
            'id' => 'slozeni',
            'label' => 'Složení / zakázané látky',
            'hint' => 'Nic, co nesmí do výroby (hlavně BIO). Natural ≠ bezpečné.',
            'required' => true,
        ],
        [
            'id' => 'natural_bio',
            'label' => 'Natural vs BIO',
            'hint' => 'Dodavatel píše Natural / konvenční? Odpovídá to poptávce BIO?',
            'required' => true,
        ],
        [
            'id' => 'bio_pozadavek',
            'label' => 'BIO požadavek × deklarace v TDS',
            'hint' => $bio
                ? 'Požadavek je BIO — ověř certifikaci / deklaraci v TDS.'
                : 'Požadavek není BIO — neschvaluj jako BIO, pokud TDS tvrdí něco jiného.',
            'required' => true,
        ],
        [
            'id' => 'alergeny',
            'label' => 'Alergeny / kontaminace',
            'hint' => 'Alergeny, křížová kontaminace, relevantní varování.',
            'required' => true,
        ],
        [
            'id' => 'dokumenty',
            'label' => 'TDS kompletní a čitelný',
            'hint' => 'Jdou dohledat klíčové údaje? Nic zásadního nechybí?',
            'required' => true,
        ],
        [
            'id' => 'parametry',
            'label' => 'Parametry vs poptávka',
            'hint' => 'Nesoustřeď se jen na jednu věc — sedí celek s tím, co vývoj poptává?',
            'required' => true,
        ],
    ];
    return $steps;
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

function kvalita_checklist_progress(array $steps, array $state) {
    $total = 0;
    $done = 0;
    foreach ($steps as $s) {
        $total++;
        if (!empty($state[$s['id']])) {
            $done++;
        }
    }
    $pct = $total > 0 ? (int)round(100 * $done / $total) : 0;
    $all_required = true;
    foreach ($steps as $s) {
        if (!empty($s['required']) && empty($state[$s['id']])) {
            $all_required = false;
            break;
        }
    }
    return [
        'done' => $done,
        'total' => $total,
        'pct' => $pct,
        'all_required' => $all_required,
    ];
}

/**
 * Má nabídka sloupec kvalita_checklist?
 */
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

/**
 * Sestaví frontu nabídek pro kvalitu ze stromu $pozadavky (už načteného na nástěnce).
 * @return array<int, array>
 */
function kvalita_build_fronta(array $pozadavky) {
    $items = [];
    foreach ($pozadavky as $req) {
        if (empty($req['nabidky_pole']) || !is_array($req['nabidky_pole'])) {
            continue;
        }
        foreach ($req['nabidky_pole'] as $off) {
            $st = (int)($off['id_status'] ?? 0);
            if ($st !== 12) {
                continue;
            }
            [$has_spec] = function_exists('nabidka_parse_file_flags')
                ? nabidka_parse_file_flags($off['seznam_souboru'] ?? '')
                : [strpos((string)($off['seznam_souboru'] ?? ''), '~spec') !== false];
            if (!$has_spec) {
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
