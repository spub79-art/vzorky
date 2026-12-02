<?php
/**
 * Provozní přehled nástěnky (modal Stav) — jen čtení.
 */
include_once __DIR__ . '/boardFunctions.php';

/** Lidský název stavu nabídky (číselník + fallbacky chybějících 12/13/15). */
function board_stav_status_label($conn, $status_id) {
    $status_id = (int)$status_id;
    static $map = null;
    if ($map === null) {
        $map = [];
        $res = @mysqli_query($conn, "SELECT id, nazev FROM ciselnik_statusu");
        if ($res) {
            while ($r = mysqli_fetch_assoc($res)) {
                $map[(int)$r['id']] = trim((string)$r['nazev']);
            }
        }
        // Fallbacky — v číselníku často chybí workflow stavy
        $fallbacks = [
            12 => 'Kvalita: kontrola TDS',
            13 => 'Vývoj: nutriční kontrola',
            14 => 'Dokumentace bez ceny',
            15 => 'Odloženo k ledu',
            3 => 'Cena OK / nahrát TDS',
            8 => 'Nutriční OK (Senzorika OK)',
            9 => 'Doplnit dokumentaci',
            11 => 'Vzorek objednán',
            10 => 'Technologický test',
            4 => 'Vzorek dorazil',
            6 => 'TEST 2 OK / dokončeno',
            16 => 'TEST 1 OK (malý test)',
            2 => 'Čeká na schválení ceny',
        ];
        foreach ($fallbacks as $id => $lab) {
            if (empty($map[$id])) {
                $map[$id] = $lab;
            }
        }
    }
    return $map[$status_id] ?? ('Stav #' . $status_id);
}

/**
 * Fáze nabídky 1/2/3 podle stejné logiky jako nástěnka.
 * @return int 1|2|3
 */
function board_stav_offer_phase(array $off) {
    $st = (int)($off['id_status'] ?? 0);
    if (nabidkaJeVeFazi3($off)) {
        return 3;
    }
    if (in_array($st, nabidkaFaze2Statusy(), true)
        || (in_array($st, nabidkaFaze3Statusy(), true) && !nabidkaJeVeFazi3($off))) {
        return 2;
    }
    return 1;
}

/**
 * @return array{ok:bool, generated_at:string, phases:array, statuses:array, kvalita_ok:array, notes:array}
 */
function board_stav_build($conn) {
    $phases = ['1' => 0, '2' => 0, '3' => 0];
    $status_counts = []; // id_status => count
    $wait_kvalita = [];  // status 12
    $wait_objednano = []; // status 8
    $dorazil_ve_fazi2 = [];

    $sql = "
        SELECT pn.id, pn.id_pozadavek, pn.id_status, pn.vzorek_dorazil, pn.poznamka_cena,
               pn.seznam_souboru, pn.pozadovane_mnozstvi,
               s.nazev AS surovina_nazev, d.nazev AS dodavatel_nazev
        FROM pozadavky_nabidky pn
        INNER JOIN pozadavky p ON p.id = pn.id_pozadavek
        LEFT JOIN suroviny s ON s.id = p.id_surovina
        LEFT JOIN dodavatele d ON d.id = pn.id_dodavatel
        WHERE p.id_status NOT IN (5, 6, 7, 8)
          AND pn.id_status NOT IN (5, 7, " . STATUS_NABIDKA_ODLOZENO . ")
    ";
    $res = mysqli_query($conn, $sql);
    if ($res) {
        while ($off = mysqli_fetch_assoc($res)) {
            $st = (int)$off['id_status'];
            $phase = board_stav_offer_phase($off);
            $phases[(string)$phase]++;

            if (!isset($status_counts[$st])) {
                $status_counts[$st] = 0;
            }
            $status_counts[$st]++;

            $row_short = [
                'offer_id' => (int)$off['id'],
                'req_id' => (int)$off['id_pozadavek'],
                'surovina' => (string)($off['surovina_nazev'] ?? ''),
                'dodavatel' => (string)($off['dodavatel_nazev'] ?? ''),
                'status' => $st,
                'status_label' => board_stav_status_label($conn, $st),
            ];

            if ($st === 12) {
                $wait_kvalita[] = $row_short;
            }
            if ($st === 8) {
                $wait_objednano[] = $row_short;
            }

            $dor = $off['vzorek_dorazil'] ?? null;
            $has_dor = ($dor !== null && $dor !== '' && $dor !== '0000-00-00');
            if ($has_dor && !in_array($st, [11, 10, 4], true)) {
                $row_short['vzorek_dorazil'] = $dor;
                $dorazil_ve_fazi2[] = $row_short;
            }
        }
    }

    arsort($status_counts);
    $statuses = [];
    foreach ($status_counts as $sid => $cnt) {
        $statuses[] = [
            'id' => (int)$sid,
            'label' => board_stav_status_label($conn, (int)$sid),
            'count' => (int)$cnt,
        ];
    }

    // KVALITA OK historie (→13)
    $kvalita_total = 0;
    $q_tot = mysqli_query($conn, "
        SELECT COUNT(*) AS c FROM historie_pozadavku
        WHERE typ_zaznamu = 'status' AND nova_hodnota = '13'
    ");
    if ($q_tot && ($tr = mysqli_fetch_assoc($q_tot))) {
        $kvalita_total = (int)$tr['c'];
    }

    $kvalita_rows = [];
    $q_hist = mysqli_query($conn, "
        SELECT h.id_nabidka, h.id_pozadavek, h.jmeno_user, h.text_hodnota, h.vytvoreno,
               pn.id_status AS cur_status, s.nazev AS surovina_nazev, d.nazev AS dodavatel_nazev
        FROM historie_pozadavku h
        LEFT JOIN pozadavky_nabidky pn ON pn.id = h.id_nabidka
        LEFT JOIN pozadavky p ON p.id = h.id_pozadavek
        LEFT JOIN suroviny s ON s.id = p.id_surovina
        LEFT JOIN dodavatele d ON d.id = pn.id_dodavatel
        WHERE h.typ_zaznamu = 'status' AND h.nova_hodnota = '13'
        ORDER BY h.vytvoreno DESC
        LIMIT 15
    ");
    if ($q_hist) {
        while ($h = mysqli_fetch_assoc($q_hist)) {
            $cur = (int)($h['cur_status'] ?? 0);
            $kvalita_rows[] = [
                'offer_id' => (int)$h['id_nabidka'],
                'req_id' => (int)$h['id_pozadavek'],
                'who' => (string)($h['jmeno_user'] ?? ''),
                'when' => (string)($h['vytvoreno'] ?? ''),
                'note' => (string)($h['text_hodnota'] ?? ''),
                'surovina' => (string)($h['surovina_nazev'] ?? ''),
                'dodavatel' => (string)($h['dodavatel_nazev'] ?? ''),
                'cur_status' => $cur,
                'cur_status_label' => $cur > 0 ? board_stav_status_label($conn, $cur) : '—',
            ];
        }
    }

    return [
        'ok' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'phases' => [
            '1' => (int)$phases['1'],
            '2' => (int)$phases['2'],
            '3' => (int)$phases['3'],
            'total' => (int)$phases['1'] + (int)$phases['2'] + (int)$phases['3'],
        ],
        'statuses' => $statuses,
        'kvalita_ok' => [
            'total' => $kvalita_total,
            'recent' => $kvalita_rows,
        ],
        'notes' => [
            'wait_kvalita_count' => count($wait_kvalita),
            'wait_objednano_count' => count($wait_objednano),
            'wait_objednano' => array_slice($wait_objednano, 0, 20),
            'dorazil_not_faze3_count' => count($dorazil_ve_fazi2),
            'dorazil_not_faze3' => array_slice($dorazil_ve_fazi2, 0, 15),
        ],
    ];
}
