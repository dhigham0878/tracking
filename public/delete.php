<?php
require __DIR__ . '/config.php';
require_once __DIR__ . '/tracker-actions.php';
tracker_validate_action();
$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) tracker_reply(400, 'Invalid package ID.');
try {
    $stmt = $conn->prepare('SELECT status FROM packages WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $package = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$package) tracker_reply(404, 'This package no longer exists.');
    if (!tracker_is_delivered($package['status'])) tracker_reply(409, 'Only delivered packages can be deleted.');
    $stmt = $conn->prepare('DELETE FROM packages WHERE id = ? AND BINARY status = ?');
    $stmt->bind_param('is', $id, $package['status']);
    $stmt->execute();
    $changed = $stmt->affected_rows;
    $stmt->close();
    if ($changed !== 1) tracker_reply(409, 'The package changed before it could be deleted. Please refresh the list.');
    tracker_reply(200, 'Package deleted.');
} catch (Throwable $error) {
    error_log('Package tracker: delete failed.');
    tracker_reply(500, 'Could not delete this package. Reload the list to check its current status.');
}
