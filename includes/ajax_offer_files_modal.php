<?php
include_once __DIR__ . '/db_connect.php';
include_once __DIR__ . '/permissions.php';
include_once __DIR__ . '/offer_files_ui.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
session_ensure_identity($conn);

if (empty($_POST['id'])) exit;
$id_nabidka = (int)$_POST['id'];

$q = mysqli_query($conn, "SELECT pn.*, p.id as id_pozadavek, s.nazev as surovina_nazev, d.nazev as dodavatel_nazev
                          FROM pozadavky_nabidky pn
                          JOIN pozadavky p ON pn.id_pozadavek = p.id
                          JOIN suroviny s ON p.id_surovina = s.id
                          LEFT JOIN dodavatele d ON pn.id_dodavatel = d.id
                          WHERE pn.id = $id_nabidka");
$off = mysqli_fetch_assoc($q);

if (!$off) {
    echo "<div class='alert alert-danger'>Nabídka nenalezena.</div>";
    exit;
}

$files = nabidka_parse_files_list($off['seznam_souboru'] ?? '');
if (empty($files)) {
    echo "<div class='text-muted' style='text-align:center; padding: 20px;'>K této nabídce nejsou připojeny žádné soubory.</div>";
    exit;
}

nabidka_render_files_tiles($off, [
    'context' => 'detail',
    'can_reclassify' => userCanReclassifyOfferFiles(),
    'surovina_nazev' => $off['surovina_nazev'] ?? '',
    'show_missing' => true,
]);
