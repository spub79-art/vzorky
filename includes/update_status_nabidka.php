<?php
ob_start();
session_start();
include("db_connect.php");
include_once("boardFunctions.php");
include_once(__DIR__ . '/permissions.php');
include_once(__DIR__ . '/nabidka_gates.php');
if (function_exists('session_ensure_identity')) {
    session_ensure_identity($conn);
}

$id = intval($_POST['id'] ?? 0);
$status = $_POST['status'] ?? '';
$poznamka_vstup = trim($_POST['poznamka'] ?? '');
$qty = isset($_POST['qty']) ? mysqli_real_escape_string($conn, $_POST['qty']) : '';
$sarze = isset($_POST['sarze']) ? mysqli_real_escape_string($conn, $_POST['sarze']) : '';

// NOVÉ: Kódy pro IS
$skupzbo = isset($_POST['skupzbo']) ? mysqli_real_escape_string($conn, $_POST['skupzbo']) : '';
$regcis = isset($_POST['regcis']) ? mysqli_real_escape_string($conn, $_POST['regcis']) : '';

// Identifikace uživatele a času
$kdo = is_array($_SESSION['username']) ? $_SESSION['username'][0] : ($_SESSION['username'] ?? 'Někdo');
$datum_dnes = date("j.n. H:i");

// --- FORMÁTOVÁNÍ POZNÁMKY A AUDITNÍ STOPY ---
$poznamka_final = "";
if (!empty($poznamka_vstup)) {
    if (strpos($poznamka_vstup, 'Systémová akce:') === false) {
        // Ručně psaný text (např. důvod KO, zamítnutí)
        $nova_poznamka = "\n[{$kdo} - {$datum_dnes}]: {$poznamka_vstup}";
    } else {
        // Kliknutí na předpřipravená tlačítka
        $nova_poznamka = "\n⚙️ Systém: [{$kdo} - {$datum_dnes}]: {$poznamka_vstup}";
    }
    $poznamka_final = mysqli_real_escape_string($conn, $nova_poznamka);
}

if ($id > 0) {
    // Vazby na požadavek a surovinu
    $res_info = mysqli_query($conn, "SELECT id_pozadavek FROM pozadavky_nabidky WHERE id = $id");
    $row_info = mysqli_fetch_assoc($res_info);
    $id_pozadavek = $row_info['id_pozadavek'] ?? 0;

    $id_surovina = 0;
    if ($id_pozadavek) {
        $res_sur = mysqli_query($conn, "SELECT id_surovina FROM pozadavky WHERE id = $id_pozadavek");
        $row_sur = mysqli_fetch_assoc($res_sur);
        $id_surovina = $row_sur['id_surovina'] ?? 0;
    }

    $gate_q = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $id LIMIT 1");
    $gate_row = mysqli_fetch_assoc($gate_q) ?: [];
    if ($gate_row && function_exists('nabidka_brana_attach')) {
        $gate_row = nabidka_brana_attach($conn, $gate_row);
    }
    $cur_st = (int)($gate_row['id_status'] ?? 0);

    // CENA OK (2→3): stačí cena > 0; množství vzorku je nepovinné (hodí se až k objednání)
    if ((int)$status === 3) {
        if (!function_exists('userCanCenaOk') || !userCanCenaOk()) {
            ob_end_clean();
            die('Schválení ceny jen vývoj / admin (nebo Kamila za Terezu).');
        }
        if ((float)($gate_row['cena_nabidka'] ?? 0) <= 0) {
            ob_end_clean();
            die('Nelze schválit cenu: chybí cena. Nákup musí cenu doplnit.');
        }
        if (!in_array($cur_st, [2, 9], true)) {
            ob_end_clean();
            die('Schválení ceny jen ze stavu „čeká na schválení ceny“.');
        }
        if ($cur_st === 9 && !nabidkaMaCenuSchvalenouVyvojem($gate_row)) {
            ob_end_clean();
            die('Nejdřív musí vývoj schválit cenu (CENA OK).');
        }
        // Audit: Kamila schvaluje jménem Terezy
        if (function_exists('userIsKamilaZaTerezu') && userIsKamilaZaTerezu()
            && empty($_SESSION['vyvoj']) && empty($_SESSION['adm'])) {
            $poznamka_vstup = ($poznamka_vstup !== '' ? $poznamka_vstup . ' · ' : '')
                . 'Systémová akce: CENA OK za Terezu Havrlandovou (schválila Kamila Muchová)';
            $nova_poznamka = "\n⚙️ Systém: [{$kdo} - {$datum_dnes}]: {$poznamka_vstup}";
            $poznamka_final = mysqli_real_escape_string($conn, $nova_poznamka);
        }
    }

    // Předat kvalitě jen po CENA OK (stav 3)
    if ((int)$status === 12) {
        if ($cur_st === STATUS_NABIDKA_BEZ_CENY) {
            ob_end_clean();
            die('Nejdřív doplnit cenu a nechat schválit vývojem (CENA OK).');
        }
        if (!nabidkaMaCenuSchvalenouVyvojem($gate_row)) {
            ob_end_clean();
            die('Nejdřív musí vývoj schválit cenu (CENA OK).');
        }
        if (!in_array($cur_st, [3, 9], true)) {
            ob_end_clean();
            die('Předání kvalitě jen po schválení ceny vývojem.');
        }
    }

    // Kvalita OK jen pokud vývoj cenu už schválil
    if ((int)$status === 13) {
        if (!in_array($cur_st, [12, 9], true)) {
            ob_end_clean();
            die('Schválení kvality jen ze stavu kontroly TDS.');
        }
        if (!nabidkaMaCenuSchvalenouVyvojem($gate_row)) {
            ob_end_clean();
            die('Nejdřív musí vývoj schválit cenu (CENA OK).');
        }
    }

    // Senzorika OK (8) jen z kontroly nutri ve stavu 13, po CENA OK
    if ((int)$status === 8) {
        if ($cur_st !== 13) {
            ob_end_clean();
            die('Schválení nutričních hodnot jen ze stavu kontroly TDS vývojem.');
        }
        if ((float)($gate_row['cena_nabidka'] ?? 0) <= 0) {
            ob_end_clean();
            die('Nelze pokračovat: chybí cena. Nákup musí doplnit cenu a vývoj ji schválit (CENA OK).');
        }
        if (!nabidkaMaCenuSchvalenouVyvojem($gate_row)) {
            ob_end_clean();
            die('Nelze pokračovat: chybí CENA OK od vývoje.');
        }
    }

    // OBJEDNÁNO: pokud vzorek už fyzicky dorazil dřív, rovnou DORAZILO (10)
    if ((int)$status === 11 && nabidkaMaVzorekDorazeny($gate_row)) {
        $status = '10';
        if ($poznamka_vstup === '' || strpos($poznamka_vstup, 'Systémová akce:') !== false) {
            $poznamka_vstup = 'Systémová akce: OBJEDNÁNO — vzorek už dorazil → DORAZILO';
            $nova_poznamka = "\n⚙️ Systém: [{$kdo} - {$datum_dnes}]: {$poznamka_vstup}";
            $poznamka_final = mysqli_real_escape_string($conn, $nova_poznamka);
        }
    }

    // Návrat z DOPLNIT: zapamatovat, odkud jsme přišli (12 nebo 13)
    if ((int)$status === 9 && in_array($cur_st, [12, 13], true)) {
        $poznamka_final .= mysqli_real_escape_string($conn, "\n[WF_RETURN:$cur_st]");
    }

    // TEST 2 OK jen po TEST 1 OK (nelze přeskočit)
    if ((int)$status === 6) {
        $g_chk = nabidka_brana_load($conn, $id, $gate_row);
        if (empty($g_chk['test1_ok'])) {
            ob_end_clean();
            die('Nejdřív TEST 1 OK — finální TEST 2 OK až potom.');
        }
    }

    // 1. AKTUALIZACE NABÍDKY
    if ($status === 'no_change') {
        $sql = "UPDATE pozadavky_nabidky SET 
                poznamka_cena = CONCAT(IFNULL(poznamka_cena,''), '$poznamka_final'), 
                sarze = IF('$sarze' != '', '$sarze', sarze),
                updated_at = NOW() 
                WHERE id = $id";
    } else {
        $new_st = intval($status);
        $sql = "UPDATE pozadavky_nabidky SET 
                id_status = $new_st, 
                poznamka_cena = CONCAT(IFNULL(poznamka_cena,''), '$poznamka_final'), 
                pozadovane_mnozstvi = IF('$qty' != '', '$qty', pozadovane_mnozstvi),
                sarze = IF('$sarze' != '', '$sarze', sarze),
                updated_at = NOW() 
                WHERE id = $id";
    }
    if (!mysqli_query($conn, $sql)) {
        ob_end_clean();
        die('Chyba DB při ukládání nabídky: ' . mysqli_error($conn));
    }

    // Dual-write bran + po CENA OK skok vpřed (zachované tds/nutri ve vazbě)
    if ($status !== 'no_change') {
        $new_st_gate = (int)$status;
        $uid_gate = !empty($_SESSION['uid']) ? (int)$_SESSION['uid'] : null;
        $duvod_map = [
            3 => 'CENA OK',
            13 => 'TDS / KVALITA OK',
            8 => 'Nutri / senzorika OK',
            11 => 'Objednáno',
            STATUS_TEST1_OK => 'TEST 1 OK',
            6 => 'TEST 2 OK',
        ];
        if ($new_st_gate === 3 && function_exists('userIsKamilaZaTerezu') && userIsKamilaZaTerezu()
            && empty($_SESSION['vyvoj']) && empty($_SESSION['adm'])) {
            $duvod_map[3] = 'CENA OK za Terezu (Kamila Muchová)';
        }

        if (nabidka_brana_tables_ready($conn)) {
            $kod_set = nabidka_brana_kod_for_status($new_st_gate);
            $duvod_br = $duvod_map[$new_st_gate] ?? ('status ' . $new_st_gate);
            if ($kod_set) {
                $set_r = nabidka_brana_set($conn, $id, $kod_set, [
                    'id_user' => $uid_gate,
                    'duvod' => $duvod_br,
                ]);
                if ($new_st_gate === 3 && empty($set_r['ok'])) {
                    ob_end_clean();
                    $why = $set_r['reason'] ?? 'fail';
                    if ($why === 'rule_fail') {
                        die('Nelze CENA OK — cena nesplňuje pravidlo brány (' . ($set_r['rule'] ?? '') . ').');
                    }
                    die('Nelze CENA OK — brána se nepodařila nastavit (' . $why . ').');
                }
            }
            // Dorazilo / test ve 3. fázi — vzorek_dorazil
            if (in_array($new_st_gate, [10, 4, STATUS_TEST1_OK, 6], true)) {
                nabidka_brana_set($conn, $id, 'vzorek_dorazil', [
                    'id_user' => $uid_gate,
                    'duvod' => $duvod_br,
                ]);
            }
        }

        nabidka_gates_sync_from_status($conn, $id, $new_st_gate);

        if ($new_st_gate === 3) {
            $q_full = mysqli_query($conn, "SELECT * FROM pozadavky_nabidky WHERE id = $id LIMIT 1");
            $full = $q_full ? mysqli_fetch_assoc($q_full) : null;
            if ($full) {
                $full = nabidka_brana_attach($conn, $full);
                $g_now = nabidka_gates_from_row($full);
                $g_now['cena_ok'] = true;
                $g_now['has_price'] = ((float)($full['cena_nabidka'] ?? 0) > 0);
                $jump = (int)nabidka_status_from_gates($g_now);
                if ($jump > 3 && !nabidkaJeZamitnuta($jump) && !nabidkaJeOdlozena($jump)) {
                    mysqli_query($conn, "UPDATE pozadavky_nabidky SET id_status = $jump, updated_at = NOW() WHERE id = $id");
                    $status = (string)$jump;
                    zapis_do_historie(
                        $conn,
                        $id_pozadavek,
                        $id,
                        'status',
                        'CENA OK — obnoven postup podle bran (TDS/nutri už byly hotové).',
                        '3',
                        (string)$jump
                    );
                }
            }
        }
    }

    // KVALITA OK / s výhradami — text + checklist body označená jako výhrada
    if ((int)$status === 13 && array_key_exists('kvalita_vyhrady_text', $_POST)) {
        include_once(__DIR__ . '/kvalita_fronta_helpers.php');
        $vyhrady_raw = trim((string)$_POST['kvalita_vyhrady_text']);
        if (function_exists('kvalita_has_vyhrady_column') && kvalita_has_vyhrady_column($conn)) {
            if ($vyhrady_raw === '') {
                mysqli_query($conn, "UPDATE pozadavky_nabidky SET kvalita_vyhrady_text = NULL WHERE id = $id");
            } else {
                $vyhrady_esc = mysqli_real_escape_string($conn, mb_substr($vyhrady_raw, 0, 2000));
                mysqli_query($conn, "UPDATE pozadavky_nabidky SET kvalita_vyhrady_text = '$vyhrady_esc' WHERE id = $id");
            }
        }
        if ($vyhrady_raw !== '' && function_exists('kvalita_has_checklist_column') && kvalita_has_checklist_column($conn)) {
            $items = json_decode((string)($_POST['kvalita_vyhrady_json'] ?? ''), true);
            if (is_array($items) && !empty($items)) {
                $r_cl = mysqli_query($conn, "SELECT kvalita_checklist FROM pozadavky_nabidky WHERE id = $id LIMIT 1");
                $row_cl = $r_cl ? mysqli_fetch_assoc($r_cl) : null;
                $state = function_exists('kvalita_parse_checklist')
                    ? kvalita_parse_checklist($row_cl['kvalita_checklist'] ?? '')
                    : [];
                foreach ($items as $it) {
                    $sid = preg_replace('/[^a-z0-9_]/', '', (string)($it['id'] ?? ''));
                    if ($sid === '' || $sid === 'obecne') {
                        continue;
                    }
                    $state[$sid] = 'vyhrada';
                }
                $json = mysqli_real_escape_string($conn, json_encode($state, JSON_UNESCAPED_UNICODE));
                mysqli_query($conn, "UPDATE pozadavky_nabidky SET kvalita_checklist = '$json' WHERE id = $id");
            }
        }
    }

    // Dodací lhůta (šnek) — může nastavit Nákup i při správě dokumentů
    include_once(__DIR__ . '/permissions.php');
    if (array_key_exists('dodaci_lhuta_dny', $_POST)
        && function_exists('userCanNakup') && userCanNakup()
        && function_exists('nabidka_has_lhuta_column') && nabidka_has_lhuta_column($conn)
    ) {
        $lhuta_dny = nabidka_parse_lhuta_post($_POST['dodaci_lhuta_dny'] ?? '');
        $lhuta_sql = ($lhuta_dny === null) ? 'NULL' : (int)$lhuta_dny;
        mysqli_query($conn, "UPDATE pozadavky_nabidky SET dodaci_lhuta_dny = $lhuta_sql WHERE id = $id");
    }

    if ($status !== 'no_change' && function_exists('wf_delegace_has_columns') && wf_delegace_has_columns($conn)) {
        mysqli_query($conn, "UPDATE pozadavky_nabidky SET
            wf_delegace_komu = NULL, wf_delegace_od = NULL,
            wf_delegace_duvod = NULL, wf_delegace_vytvoreno = NULL
            WHERE id = $id");
    }

    // Zápis množství do historie (viditelné v timeline)
    if ($qty !== '' && $id_pozadavek) {
        zapis_do_historie($conn, $id_pozadavek, $id, 'poptavka', "Požadované množství vzorku: $qty");
    }

    // Pokud se jedná o testy, rovnou zakládáme záznam do technologických testů
    if (intval($status) == 10 || intval($status) == 4) {
        $check = mysqli_query($conn, "SELECT id FROM technologicke_testy WHERE id_nabidka = $id");
        if ($check && mysqli_num_rows($check) == 0) {
            mysqli_query($conn, "INSERT INTO technologicke_testy (id_nabidka) VALUES ($id)");
        }
        // Fyzické dorazení — doplnit datum, pokud chybí
        if (!nabidkaMaVzorekDorazeny($gate_row)) {
            mysqli_query($conn, "UPDATE pozadavky_nabidky SET vzorek_dorazil = CURDATE() WHERE id = $id AND (vzorek_dorazil IS NULL OR vzorek_dorazil = '0000-00-00')");
        }
    }

    // Fáze v technologicke_testy: 2 = kuchyň / TEST 1, 3 = výroba / TEST 2
    if ((int)$status === STATUS_TEST1_OK) {
        $check = mysqli_query($conn, "SELECT id FROM technologicke_testy WHERE id_nabidka = $id");
        if ($check && mysqli_num_rows($check) == 0) {
            mysqli_query($conn, "INSERT INTO technologicke_testy (id_nabidka, faze) VALUES ($id, 2)");
        } else {
            mysqli_query($conn, "UPDATE technologicke_testy SET faze = 2 WHERE id_nabidka = $id");
        }
    }
    if ((int)$status === 6) {
        mysqli_query($conn, "UPDATE technologicke_testy SET faze = 3 WHERE id_nabidka = $id");
    }

    // Zápis kódů IS při finálním schválení (TEST 2 OK)
    if (intval($status) == 6 && $id_surovina > 0) {
        mysqli_query($conn, "UPDATE suroviny SET skupzbo = '$skupzbo', regcis = '$regcis' WHERE id = $id_surovina");
    }

    // Synchronizace hlavního statusu požadavku
    $new_main_status = null;
    if (in_array((int)$status, nabidkaFaze2Statusy())) $new_main_status = 3;
    elseif (in_array((int)$status, nabidkaFaze3Statusy())) $new_main_status = 10; // vč. TEST 1 OK — nearchivovat
    elseif ((int)$status == 6) $new_main_status = 6; // TEST 2 OK → požadavek do archivu

    if ($new_main_status !== null && $id_pozadavek) {
        $ok_main = mysqli_query($conn, "UPDATE pozadavky SET id_status = $new_main_status WHERE id = $id_pozadavek");
        if (!$ok_main) {
            ob_end_clean();
            die('Chyba DB při uzavření požadavku: ' . mysqli_error($conn));
        }
        if ((int)$status === 6) {
            zapis_do_historie($conn, $id_pozadavek, $id, 'status', 'Požadavek uzavřen (TEST 2 OK) — přesun do archivu', '', '6');
        }
    }

    // --- START: CHYTRÉ TELEGRAM NOTIFIKACE ---
    include_once("telegram.php");

    $info_q = mysqli_query($conn, "SELECT s.nazev as sur_nazev, d.nazev as dod_nazev 
                               FROM pozadavky_nabidky pn 
                               JOIN pozadavky p ON pn.id_pozadavek = p.id 
                               JOIN suroviny s ON p.id_surovina = s.id 
                               LEFT JOIN dodavatele d ON pn.id_dodavatel = d.id 
                               WHERE pn.id = " . $id);

    if ($info_q && $info_r = mysqli_fetch_assoc($info_q)) {
        $sur = htmlspecialchars($info_r['sur_nazev']);
        $dod = htmlspecialchars($info_r['dod_nazev'] ? $info_r['dod_nazev'] : 'Neznámý dodavatel');
        $stav = (int)$status;
        $pozn = htmlspecialchars($poznamka_vstup);
        $qty_html = htmlspecialchars($qty);

        // GENERACE ODKAZU
        $is_dev = (strpos($_SERVER['REQUEST_URI'], 'dev-vzorky') !== false);
        $base_url = $is_dev ? "https://docs.lifefood.eu/dev-vzorky" : "https://docs.lifefood.eu/vzorky";
        $link = "\n\n👉 <a href='" . $base_url . "/index.php?Pozadavek=1&req_id=" . $id_pozadavek . "'>Otevřít detail v systému</a>";

        if ($stav == 3) {
            $msg = "✅ <b>VÝVOJ: Cena byla schválena!</b>\n\n";
            $msg .= "<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<b>Schválil/a:</b> $kdo\n";
            if (!empty($pozn)) $msg .= "<b>Poznámka:</b> $pozn\n";
            $msg .= "\n<i>Nyní je potřeba vyžádat a nahrát TDS (specifikaci).</i>";
            sendTelegram($msg . $link, 'nakup');

        } elseif ($stav == 12) {
            $msg = "🔍 <b>KVALITA: Čeká se na kontrolu dokumentů</b>\n<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<b>Posunul/a:</b> $kdo\n<b>Poznámka:</b> $pozn";
            sendTelegram($msg . $link, 'kvalita');

            $msg2 = "ℹ️ <b>VÝVOJ (FYI): Nákup nahrál novou specifikaci (TDS)</b>\n<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<i>Zatím to schvaluje Kvalita, ale už můžete mrknout, jestli dodali nutriční hodnoty.</i>";
            sendTelegram($msg2 . $link, 'vyvoj');

        } elseif ($stav == 13) {
            $msg = "📊 <b>VÝVOJ: Kvalita schválila bezpečnost TDS!</b>\n<i>Teď je řada na vás. Prosím zkontrolujte, zda TDS obsahuje nutriční hodnoty.</i>\n<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<b>Schválil/a:</b> $kdo";
            sendTelegram($msg . $link, 'vyvoj');

        } elseif ($stav == 8) {
            $msg = "📦 <b>NÁKUP: Vývoj i Kvalita schválili TDS! Prosba o objednání fyzického vzorku</b>\n<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<b>Požadované množství:</b> $qty_html\n<b>Poznámka:</b> $pozn";
            sendTelegram($msg . $link, 'nakup');

        } elseif ($stav == 11) {
            $msg = "📬 <b>VÝVOJ: Vzorek byl objednán</b>\n<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<b>Objednal/a:</b> $kdo\n";
            $msg .= "<i>Až fyzický vzorek dorazí, označte v systému <b>DORAZILO</b>.</i>";
            sendTelegram($msg . $link, 'vyvoj');

        } elseif ($stav == 10 || $stav == 4) {
            $msg = "🧪 <b>VÝVOJ/LAB: Vzorek dorazil, čeká se na testy!</b>\n<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<b>Posunul/a:</b> $kdo\n<b>Poznámka:</b> $pozn";
            sendTelegram($msg . $link, 'vyvoj');

        } elseif ($stav == 6) {
            $msg = "✅ <b>NÁKUP: Surovina byla schválena laboratoří!</b>\n<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<b>Test provedl/a:</b> $kdo\n<i>Můžete začít objednávat naostro.</i>";
            sendTelegram($msg . $link, 'nakup');

        } elseif ($stav == 5 || $stav == 7) {
            $msg = "❌ <b>ZAMÍTNUTO (KO)</b>\n<b>Surovina:</b> $sur\n<b>Dodavatel:</b> $dod\n<b>Zamítl/a:</b> $kdo\n<b>Důvod:</b> $pozn";
            sendTelegram($msg . $link, 'nakup');
            // Můžeme poslat info i vývoji, ať ví, že to padlo
            sendTelegram($msg . $link, 'vyvoj');
        }
    }
    // --- KONEC: CHYTRÉ TELEGRAM NOTIFIKACE ---
// ========================================================
    // NOVÉ: ZÁPIS DO UNIFIED TIMELINE (HISTORIE)
    // ========================================================
    // a) Pokud uživatel napsal manuální poznámku (důvod zamítnutí, nebo jen text), uložíme jako komentář
    if (!empty($poznamka_vstup) && strpos($poznamka_vstup, 'Systémová akce:') === false) {
        zapis_do_historie($conn, $id_pozadavek, $id, 'komentar', $poznamka_vstup);
    }

    // b) Pokud se jedná o posun statusu
    if ($status !== 'no_change') {
        $nazev_akce = "Změna stavu";
        // Pokusíme se vyčíst hezčí název z té automatické systémové poznámky
        if (strpos($poznamka_vstup, 'Systémová akce:') !== false) {
            $nazev_akce = str_replace('Systémová akce: ', '', $poznamka_vstup);
        }

        // Zde ideálně chceme i název stavu, ale prozatím logujeme IDs nebo název akce
        zapis_do_historie($conn, $id_pozadavek, $id, 'status', $nazev_akce, '', $status);
    }
    // ========================================================
    @file_put_contents('last_change.txt', time());
    echo "OK";
}
ob_end_flush();
?>