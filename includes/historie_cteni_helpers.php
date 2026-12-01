<?php
/**
 * Přečtení historie chatů + aktivita pro řazení plachty.
 */

function historie_cteni_table_exists($conn) {
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    $r = @mysqli_query($conn, "SHOW TABLES LIKE 'historie_cteni'");
    $has = ($r && mysqli_num_rows($r) > 0);
    return $has;
}

/**
 * req_id → unix timestamp poslední aktivity (libovolný typ historie).
 *
 * @param array<int, array> $history_req
 * @param array<int, array> $history_off
 * @return array<int, int>
 */
function historie_last_activity_map(array $history_req, array $history_off) {
    $map = [];
    foreach ($history_req as $rid => $rows) {
        $rid = (int)$rid;
        foreach ($rows as $h) {
            $ts = strtotime($h['vytvoreno'] ?? '') ?: 0;
            if ($ts > ($map[$rid] ?? 0)) {
                $map[$rid] = $ts;
            }
        }
    }
    foreach ($history_off as $rows) {
        foreach ($rows as $h) {
            $rid = (int)($h['id_pozadavek'] ?? 0);
            if ($rid <= 0) {
                continue;
            }
            $ts = strtotime($h['vytvoreno'] ?? '') ?: 0;
            if ($ts > ($map[$rid] ?? 0)) {
                $map[$rid] = $ts;
            }
        }
    }
    return $map;
}

/** Řazení sloupce plachty: novější aktivita nahoru. */
function historie_sort_column_by_activity(array &$col, array $activity_map) {
    usort($col, function ($a, $b) use ($activity_map) {
        $ida = (int)($a['id'] ?? 0);
        $idb = (int)($b['id'] ?? 0);
        $ta = $activity_map[$ida] ?? (strtotime($a['datumPozadavek'] ?? '') ?: 0);
        $tb = $activity_map[$idb] ?? (strtotime($b['datumPozadavek'] ?? '') ?: 0);
        if ($ta === $tb) {
            return $idb <=> $ida;
        }
        return $tb <=> $ta;
    });
}

/**
 * Mapa "rid:nid" → last_seen_at (string datetime).
 *
 * @param int[] $req_ids
 * @return array<string, string>
 */
function historie_load_cteni($conn, $uid, array $req_ids) {
    $out = [];
    $uid = (int)$uid;
    if ($uid <= 0 || empty($req_ids) || !historie_cteni_table_exists($conn)) {
        return $out;
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $req_ids))));
    if (empty($ids)) {
        return $out;
    }
    $in = implode(',', $ids);
    $q = mysqli_query($conn, "SELECT id_pozadavek, id_nabidka, last_seen_at
        FROM historie_cteni
        WHERE id_user = $uid AND id_pozadavek IN ($in)");
    if (!$q) {
        return $out;
    }
    while ($row = mysqli_fetch_assoc($q)) {
        $key = (int)$row['id_pozadavek'] . ':' . (int)$row['id_nabidka'];
        $out[$key] = $row['last_seen_at'];
    }
    return $out;
}

/**
 * Počet nepřečtených ve vlákně (ne vlastní, ne skryté).
 * Bez watermarku: jen záznamy za posledních 14 dní (ať se board nezasype starým).
 */
function historie_thread_unread_count(array $rows, $last_seen, $uid) {
    $uid = (int)$uid;
    $cutoff = $last_seen
        ? (strtotime($last_seen) ?: 0)
        : (time() - 14 * 86400);
    $n = 0;
    foreach ($rows as $h) {
        if (!empty($h['skryto'])) {
            continue;
        }
        if ($uid > 0 && (int)($h['id_user'] ?? 0) === $uid) {
            continue;
        }
        $ts = strtotime($h['vytvoreno'] ?? '') ?: 0;
        if ($ts > $cutoff) {
            $n++;
        }
    }
    return $n;
}

function historie_mark_read($conn, $uid, $rid, $nid = 0) {
    $uid = (int)$uid;
    $rid = (int)$rid;
    $nid = (int)$nid;
    if ($uid <= 0 || $rid <= 0 || !historie_cteni_table_exists($conn)) {
        return false;
    }
    $sql = "INSERT INTO historie_cteni (id_user, id_pozadavek, id_nabidka, last_seen_at)
            VALUES ($uid, $rid, $nid, NOW())
            ON DUPLICATE KEY UPDATE last_seen_at = NOW()";
    return (bool)mysqli_query($conn, $sql);
}

function historie_unread_badge_html($count) {
    $count = (int)$count;
    if ($count <= 0) {
        return '';
    }
    $label = $count > 99 ? '99+' : (string)$count;
    return '<span class="hist-unread-badge" title="Nepřečtené záznamy">' . htmlspecialchars($label) . '</span>';
}
