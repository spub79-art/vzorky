<?php
/**
 * Centrální oprávnění — role vs. rozšířený přístup k nákupu.
 */

/**
 * Doplní chybějící $_SESSION['uid'] (a role) ze staré session, kde je jen jméno.
 * Typicky po nasazení uid do loginu — jinak AJAX končí na „Nepovolený přístup“.
 */
function session_ensure_identity($conn) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['username'])) {
        return false;
    }
    if (!empty($_SESSION['uid'])) {
        return true;
    }
    if (!$conn) {
        return false;
    }

    $tbl = defined('DB_TBL_USERS') ? DB_TBL_USERS : 'users';
    $login = trim((string)($_SESSION['loginname'] ?? ''));
    $jmeno = is_array($_SESSION['username']) ? ($_SESSION['username'][0] ?? '') : (string)$_SESSION['username'];
    $jmeno = trim($jmeno);

    $row = null;
    if ($login !== '') {
        $stmt = mysqli_prepare($conn, "SELECT id, jmeno, login, admin, vyvoj, orders, kvalita, cumil,
                IFNULL(portfolio, 0) AS portfolio, IFNULL(nakup_pristup, 0) AS nakup_pristup,
                IFNULL(nakup_minus, 0) AS nakup_minus
            FROM $tbl WHERE login = ? LIMIT 1");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 's', $login);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $row = $res ? mysqli_fetch_assoc($res) : null;
            mysqli_stmt_close($stmt);
        }
    }
    if (!$row && $jmeno !== '') {
        $stmt = mysqli_prepare($conn, "SELECT id, jmeno, login, admin, vyvoj, orders, kvalita, cumil,
                IFNULL(portfolio, 0) AS portfolio, IFNULL(nakup_pristup, 0) AS nakup_pristup,
                IFNULL(nakup_minus, 0) AS nakup_minus
            FROM $tbl WHERE jmeno = ? LIMIT 1");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, 's', $jmeno);
            mysqli_stmt_execute($stmt);
            $res = mysqli_stmt_get_result($stmt);
            $row = $res ? mysqli_fetch_assoc($res) : null;
            mysqli_stmt_close($stmt);
        }
    }
    if (!$row) {
        return false;
    }

    $_SESSION['uid'] = (int)$row['id'];
    $_SESSION['username'] = $row['jmeno'];
    $_SESSION['loginname'] = $row['login'];
    $_SESSION['adm'] = (int)$row['admin'];
    $_SESSION['vyvoj'] = (int)$row['vyvoj'];
    $_SESSION['orders'] = (int)$row['orders'];
    $_SESSION['kvalita'] = (int)$row['kvalita'];
    $_SESSION['cumil'] = (int)$row['cumil'];
    $_SESSION['portfolio'] = (int)($row['portfolio'] ?? 0);
    $_SESSION['nakup_pristup'] = (int)($row['nakup_pristup'] ?? 0);
    $_SESSION['nakup_minus'] = (int)($row['nakup_minus'] ?? 0);
    return true;
}

function userCanNakup() {
    return !empty($_SESSION['adm'])
        || !empty($_SESSION['orders'])
        || !empty($_SESSION['nakup_pristup']);
}

/** Nák−: zápis fyzického vzorku (etiketa) k požadavku — ne plný Nákup. */
function userCanNakupMinus() {
    return !empty($_SESSION['adm']) || !empty($_SESSION['nakup_minus']);
}

/** Převzetí/uvolnění fronty požadavků — jen tým Nákup (ne samotné Nák+ / Nák−). */
function userCanClaimNakup() {
    return !empty($_SESSION['adm']) || !empty($_SESSION['orders']);
}

/** Sekce Portfolio a správa zákazníků/produktů — portfolio, vývoj, admin. */
function userCanPortfolio() {
    return !empty($_SESSION['adm'])
        || !empty($_SESSION['portfolio'])
        || !empty($_SESSION['vyvoj']);
}

function loadSessionPermissions() {
    $is_adm = !empty($_SESSION['adm']);
    $is_vyvoj = !empty($_SESSION['vyvoj']);
    $is_portfolio = !empty($_SESSION['portfolio']);
    $is_orders = !empty($_SESSION['orders']);
    $is_kvalita = !empty($_SESSION['kvalita']);
    $is_nakup_pristup = !empty($_SESSION['nakup_pristup']);
    $is_nakup_minus = !empty($_SESSION['nakup_minus']);
    $can_nakup = $is_adm || $is_orders || $is_nakup_pristup;
    $can_nakup_minus = $is_adm || $is_nakup_minus;
    $can_claim_nakup = $is_adm || $is_orders;
    $can_portfolio = userCanPortfolio();

    return [
        'is_adm' => $is_adm,
        'is_vyvoj' => $is_vyvoj,
        'is_portfolio' => $is_portfolio,
        'is_orders' => $is_orders,
        'is_kvalita' => $is_kvalita,
        'is_nakup_pristup' => $is_nakup_pristup,
        'is_nakup_minus' => $is_nakup_minus,
        'can_nakup' => $can_nakup,
        'can_nakup_minus' => $can_nakup_minus,
        'can_claim_nakup' => $can_claim_nakup,
        'can_portfolio' => $can_portfolio,
        'current_uid' => (int)($_SESSION['uid'] ?? 0),
    ];
}

function requirePortfolioAccess() {
    if (!userCanPortfolio()) {
        die('Nepovolený přístup.');
    }
}

function requireNakupAccess() {
    if (!userCanNakup()) {
        die('Nepovolený přístup.');
    }
}

function requireNakupMinusAccess() {
    if (!userCanNakupMinus()) {
        die('Nepovolený přístup.');
    }
}

function requireClaimNakupAccess() {
    if (!userCanClaimNakup()) {
        die('Nepovolený přístup.');
    }
}

/** Překlasifikace typu přílohy (TDS/COA/Ostatní) — kvalita, vývoj, admin. */
function userCanReclassifyOfferFiles() {
    return !empty($_SESSION['adm'])
        || !empty($_SESSION['kvalita'])
        || !empty($_SESSION['vyvoj']);
}

/**
 * Jednorázová výjimka: Kamila Muchová jedná za Terezu Havrlandovou
 * (zakládání požadavků + CENA OK).
 */
function userIsKamilaZaTerezu() {
    $login = strtolower(trim((string)($_SESSION['loginname'] ?? '')));
    $jmeno = is_array($_SESSION['username'] ?? null)
        ? (string)($_SESSION['username'][0] ?? '')
        : (string)($_SESSION['username'] ?? '');
    return ($login === 'kamila') || (stripos($jmeno, 'Kamila Much') !== false);
}

/** CENA OK: vývoj / admin, nebo Kamila za Terezu. */
function userCanCenaOk() {
    return !empty($_SESSION['adm'])
        || !empty($_SESSION['vyvoj'])
        || userIsKamilaZaTerezu();
}
