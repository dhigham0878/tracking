<?php
// Server-side environment only. No deployment secrets belong in this file.
declare(strict_types=1);
ini_set('display_errors', '0');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
function tracker_config_error(): never {
    http_response_code(503);
    exit('Package tracker configuration is incomplete. See the README.');
}
$authUser = getenv('TRACKER_AUTH_USER') ?: '';
$authHash = getenv('TRACKER_AUTH_PASSWORD_HASH') ?: '';
$workerKey = getenv('TRACKER_WORKER_KEY') ?: '';
$isWorker = basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'refresh.php' && strlen($workerKey) >= 32 &&
    hash_equals($workerKey, (string)($_SERVER['HTTP_X_TRACKER_WORKER'] ?? ''));
if (!$isWorker) {
    if ($authUser === '' || $authHash === '') tracker_config_error();
    if (!hash_equals($authUser, (string)($_SERVER['PHP_AUTH_USER'] ?? '')) ||
        !password_verify((string)($_SERVER['PHP_AUTH_PW'] ?? ''), $authHash)) {
        header('WWW-Authenticate: Basic realm="Package Tracker", charset="UTF-8"');
        http_response_code(401); exit('Sign in to view packages.');
    }
}
$private = getenv('TRACKER_PRIVATE_DIR') ?: '';
if ($private === '' || !is_dir($private) || !is_writable($private)) tracker_config_error();
$private = realpath($private);
$webroot = realpath($_SERVER['DOCUMENT_ROOT'] ?? __DIR__);
if ($webroot && ($private === $webroot || str_starts_with($private, $webroot . DIRECTORY_SEPARATOR))) tracker_config_error();
define('TRACKER_PRIVATE_DIR', $private);
session_name('package_tracker');
session_set_cookie_params(['httponly'=>true,'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off','samesite'=>'Lax']);
session_start();
if (!isset($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn = new mysqli(getenv('TRACKER_DB_HOST') ?: '127.0.0.1', getenv('TRACKER_DB_USER') ?: '',
        getenv('TRACKER_DB_PASSWORD') ?: '', getenv('TRACKER_DB_NAME') ?: 'tracking', (int)(getenv('TRACKER_DB_PORT') ?: 3306));
    $conn->set_charset('utf8mb4');
} catch (Throwable $error) { tracker_config_error(); }
