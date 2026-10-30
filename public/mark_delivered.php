<?php
require __DIR__ . '/config.php';
require_once __DIR__ . '/tracker-actions.php';
tracker_validate_action();

$id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) tracker_reply(400, 'Invalid package ID.');
tracker_clean_undo();

try {
    $conn->begin_transaction();
    $stmt = $conn->prepare('SELECT * FROM packages WHERE id = ? FOR UPDATE');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $package = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$package) {
        $conn->rollback();
        tracker_reply(404, 'This package no longer exists.');
    }
    if (tracker_is_delivered($package['status'])) {
        $conn->rollback();
        tracker_reply(409, 'This package is already delivered. Refresh the list to see its current status.');
    }
    $stmt = $conn->prepare("UPDATE packages SET status = 'Delivered' WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    $stmt = $conn->prepare('SELECT last_update FROM packages WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $updated = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $key = bin2hex(random_bytes(24));
    $conn->commit();
    $_SESSION['package_undo'][$key] = [
        'package' => $package,
        'expected_update' => $updated['last_update'],
        'expires' => time() + 900
    ];
    tracker_reply(200, 'Package marked delivered.', ['undo' => $key, 'undo_minutes' => 15]);
} catch (Throwable $error) {
    $conn->rollback();
    error_log('Package tracker: mark delivered failed.');
    tracker_reply(500, 'Could not mark this package delivered. Please reload and try again.');
}
