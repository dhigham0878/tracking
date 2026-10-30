<?php
// Free public-page observations only. No carrier API calls or tracker registrations.
function movement_read($conn) {
    $rows = $conn->query('SELECT id, carrier, tracking_number FROM packages ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $path = TRACKER_PRIVATE_DIR . '/package-movements.json';
    $saved = is_file($path) ? json_decode(file_get_contents($path), true) : [];
    $result = ['packages' => [], 'error' => null];
    foreach ($rows as $row) {
        $scan = $saved['packages'][(string)$row['id']] ?? null;
        $identity = hash('sha256', strtolower(trim($row['carrier'])) . ':' . trim($row['tracking_number']));
        if (!$scan || !hash_equals($identity, $scan['identity'] ?? '')) {
            $result['packages'][(string)$row['id']] = ['error' => 'Awaiting a free public tracking-page check.'];
            continue;
        }
        unset($scan['identity']);
        $scan['stale'] = !empty($scan['checked_at']) && time() - (strtotime($scan['checked_at']) ?: 0) > 5400;
        $result['packages'][(string)$row['id']] = $scan;
    }
    return $result;
}
