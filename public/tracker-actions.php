<?php
// Shared validation and response helpers. Configuration is loaded by the caller.
function tracker_json_request() {
    return strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;
}

function tracker_return_url() {
    $tab = ($_POST['tab'] ?? '') === 'delivered' ? 'delivered' : 'active';
    $q = is_string($_POST['q'] ?? null) ? substr(trim($_POST['q']), 0, 200) : '';
    return 'index.php?' . http_build_query(['tab' => $tab, 'q' => $q]);
}

function tracker_reply($code, $message, $extra = []) {
    if (tracker_json_request()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(array_merge(['ok' => $code < 400, 'message' => $message], $extra));
    } elseif ($code >= 400) {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<title>Package Tracker</title><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
        echo '<p><a href="' . htmlspecialchars(tracker_return_url(), ENT_QUOTES, 'UTF-8') . '">Back to packages</a></p></html>';
    } else {
        $_SESSION['flash'] = $message;
        header('Location: ' . tracker_return_url(), true, 303);
    }
    exit;
}

function tracker_validate_action() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        tracker_reply(405, 'Method Not Allowed');
    }
    if (!is_string($_POST['csrf'] ?? null) || !is_string($_SESSION['csrf'] ?? null) ||
        !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        tracker_reply(403, 'Your session changed. Reload the package list and try again.');
    }
}

function tracker_clean_undo() {
    if (!is_array($_SESSION['package_undo'] ?? null)) $_SESSION['package_undo'] = [];
    foreach ($_SESSION['package_undo'] as $key => $entry) {
        if (($entry['expires'] ?? 0) < time()) unset($_SESSION['package_undo'][$key]);
    }
    while (count($_SESSION['package_undo']) > 30) array_shift($_SESSION['package_undo']);
}

function tracker_is_delivered($status) {
    // Do not mistake "Not delivered" or "Undelivered" for Delivered.
    return preg_match('/^delivered(?:$|[\s_(.-])/i', trim((string)$status)) === 1;
}
