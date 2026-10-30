<?php
header('Cache-Control: no-store, private');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit;
}
require __DIR__ . '/config.php';
session_write_close();
require __DIR__ . '/movement-data.php';
try {
    echo json_encode(movement_read($conn));
} catch (Throwable $error) {
    http_response_code(503);
    echo json_encode(['error' => 'Carrier updates are temporarily unavailable.', 'packages' => []]);
}
