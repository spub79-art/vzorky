<?php
/**
 * Provozní přehled nástěnky (modal Stav).
 * GET → JSON
 */
session_start();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['username'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Nepovolený přístup.']);
    exit;
}

include_once __DIR__ . '/db_connect.php';
include_once __DIR__ . '/permissions.php';
include_once __DIR__ . '/board_stav_helpers.php';

session_ensure_identity($conn);

$data = board_stav_build($conn);
echo json_encode($data, JSON_UNESCAPED_UNICODE);
