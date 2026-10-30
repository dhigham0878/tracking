<?php
require __DIR__ . '/config.php';
require_once __DIR__ . '/tracker-actions.php';
tracker_validate_action();
tracker_clean_undo();
$key = is_string($_POST['undo'] ?? null) ? $_POST['undo'] : '';
$entry = $_SESSION['package_undo'][$key] ?? null;
if (!$entry) tracker_reply(410, 'This Undo has expired or was already used. You can still change the status with Edit.');

try {
    $package = $entry['package'];
    // Restore only the unchanged row we marked: never overwrite later tracking or edits.
    $stmt = $conn->prepare("UPDATE packages SET status = ?, last_update = ?
        WHERE id = ? AND BINARY status = 'Delivered' AND last_update = ?
        AND BINARY carrier = ? AND BINARY tracking_number = ? AND BINARY description = ?");
    $stmt->bind_param('ssissss', $package['status'], $package['last_update'], $package['id'],
        $entry['expected_update'], $package['carrier'], $package['tracking_number'], $package['description']);
    $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();
    unset($_SESSION['package_undo'][$key]);
    if ($changed !== 1) tracker_reply(409, 'This package has changed since you marked it delivered. Its newer details were kept.');
    tracker_reply(200, 'Delivery undone. The previous status has been restored.');
} catch (Throwable $error) {
    error_log('Package tracker: undo delivered failed.');
    tracker_reply(500, 'Could not undo delivery. Reload the list to check its current status.');
}
