<?php
include("db_connect.php");
include_once(__DIR__ . '/aktuality_helpers.php');
session_start();
$uid = $_SESSION['uid'] ?? 0;

if ($uid > 0) {
    echo aktuality_mark_all_read((int)$uid) ? "OK" : "ERR";
}
