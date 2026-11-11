<?php
/**
 * Aktuality žijí centrálně v ostré DB `vzorky` (i když běžíš na DEV / vzorky_dev).
 */

function aktuality_conn() {
    static $conn_akt = null;
    static $failed = false;
    if ($failed) {
        return null;
    }
    if ($conn_akt instanceof mysqli) {
        return $conn_akt;
    }

    $host = defined('DB_HOST') ? DB_HOST : 'localhost';
    $user = defined('DB_USER') ? DB_USER : 'vzorky';
    $pass = defined('DB_PASS') ? DB_PASS : 'vzorky';
    // Vždy ostrá DB — novinky jsou sdílené
    $conn_akt = @mysqli_connect($host, $user, $pass, 'vzorky');
    if (!$conn_akt) {
        $failed = true;
        return null;
    }
    mysqli_set_charset($conn_akt, 'utf8mb4');
    return $conn_akt;
}

/**
 * Počet nepřečtených novinek pro uživatele (0 při chybě / chybějící tabulce).
 */
function aktuality_unread_count($uid) {
    $uid = (int)$uid;
    $c = aktuality_conn();
    if (!$c || $uid <= 0) {
        return 0;
    }
    try {
        $res = mysqli_query($c, "SELECT COUNT(*) FROM aktuality
            WHERE IFNULL(skryto, 0) = 0
              AND id NOT IN (
                  SELECT id_aktualita FROM aktuality_cteni WHERE id_uzivatel = {$uid}
              )");
        if (!$res) {
            return 0;
        }
        $row = mysqli_fetch_row($res);
        return $row ? (int)$row[0] : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Označí všechny aktuální novinky jako přečtené.
 */
function aktuality_mark_all_read($uid) {
    $uid = (int)$uid;
    $c = aktuality_conn();
    if (!$c || $uid <= 0) {
        return false;
    }
    try {
        return (bool)mysqli_query($c, "INSERT IGNORE INTO aktuality_cteni (id_uzivatel, id_aktualita)
            SELECT {$uid}, id FROM aktuality WHERE IFNULL(skryto, 0) = 0");
    } catch (Throwable $e) {
        return false;
    }
}
