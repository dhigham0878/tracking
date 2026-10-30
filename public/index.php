<?php
require __DIR__ . '/config.php';
require_once __DIR__ . '/tracker-actions.php';
function h($value) { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function getTrackingUrl($carrier, $tracking) {
    $carrier  = strtolower(trim((string)$carrier));
    $tracking = urlencode(trim((string)$tracking));

    switch ($carrier) {
        case 'ups':
            return "https://www.ups.com/track?tracknum={$tracking}";
        case 'usps':
            return "https://tools.usps.com/go/TrackConfirmAction?tLabels={$tracking}";
        case 'fedex':
            return "https://www.fedex.com/fedextrack/?trknbr={$tracking}";
        case 'dhl':
            return "https://www.dhl.com/us-en/home/tracking.html?tracking-id={$tracking}";
        case 'amazon':
            return "https://www.amazon.com/gp/your-account/order-history";
        case '17track':
        case 'track17':
            return "https://t.17track.net/en#nums={$tracking}";
        case 'auto':
        default:
            return "https://t.17track.net/en#nums={$tracking}";
    }
}


$tab = ($_GET['tab'] ?? '') === 'delivered' ? 'delivered' : 'active';
$q = is_string($_GET['q'] ?? null) ? substr(trim($_GET['q']), 0, 200) : '';
$counts = ['active' => 0, 'delivered' => 0];
$packages = [];
$loadError = false;
try {
    $result = $conn->query('SELECT * FROM packages ORDER BY last_update DESC, id DESC');
    if (!$result) throw new RuntimeException('Package query failed');
    while ($package = $result->fetch_assoc()) {
        $group = tracker_is_delivered($package['status']) ? 'delivered' : 'active';
        $counts[$group]++;
        $haystack = implode(' ', [$package['description'], $package['tracking_number'], $package['carrier'], $package['status']]);
        if ($group === $tab && ($q === '' || stripos($haystack, $q) !== false)) $packages[] = $package;
    }
} catch (Throwable $error) {
    $loadError = true;
    http_response_code(503);
    error_log('Package tracker: package list failed.');
}
tracker_clean_undo();
$recentUndo = null;
foreach ($_SESSION['package_undo'] as $key => $entry) $recentUndo = ['key' => $key, 'entry' => $entry];
$flash = is_string($_SESSION['flash'] ?? null) ? $_SESSION['flash'] : '';
unset($_SESSION['flash']);
function context_fields($tab, $q) {
    echo '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
    echo '<input type="hidden" name="tab" value="' . h($tab) . '">';
    echo '<input type="hidden" name="q" value="' . h($q) . '">';
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="light">
  <title>My Packages | Package Tracker</title>
  <link rel="stylesheet" href="tracker.css?v=20261016-2">
  <script src="refresh-csrf.js?v=20261016-2" defer></script>
  <script src="movements.js?v=20261020-2" defer></script>
  <style>.movement-detail{white-space:pre-line;font-size:.875rem;line-height:1.6;color:#46536a;margin-top:12px;overflow-wrap:anywhere}</style>
</head>
<body>
<a class="skip-link" href="#package-list">Skip to packages</a>
<main class="app">
  <header class="page-header">
    <div class="identity">
      <span class="app-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><path d="m12 3 9 5v8l-9 5-9-5V8l9-5Z M3 8l9 5 9-5 M12 13v8 M7.5 5.5l9 5"/></svg></span>
      <div><p class="eyebrow">PACKAGE TRACKER</p><h1>My packages</h1></div>
    </div>
    <nav class="header-actions" aria-label="Package tools">
      <button class="button secondary" type="button" id="update-tracking">Update</button>
      <a class="button primary" href="add.php"><span aria-hidden="true">+</span> Add package</a>
    </nav>
  </header>
  <p class="intro">Tracking is checked when you open this page or press Update. No scheduled carrier refreshes.<br>Saved updates show when they were checked.</p>
  <p id="refresh-status" role="status" aria-live="polite"></p>

  <div id="notice-zone" role="status" aria-live="polite" aria-atomic="true">
  <?php if ($flash !== '' || $recentUndo): ?>
    <div class="notice">
      <div><strong><?= h($flash !== '' ? $flash : 'Recently marked delivered.') ?></strong>
      <?php if ($recentUndo): ?><span class="notice-detail"><?= h($recentUndo['entry']['package']['description']) ?> &middot; Undo available for 15 minutes after marking.</span><?php endif; ?></div>
      <?php if ($recentUndo): ?>
      <form method="post" action="undo_delivered.php" class="protected-action">
        <?php context_fields($tab, $q); ?>
        <input type="hidden" name="undo" value="<?= h($recentUndo['key']) ?>">
        <button type="submit" class="button secondary">Undo delivery</button>
      </form>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  </div>

  <form method="get" action="index.php" class="search" role="search">
    <input type="hidden" name="tab" value="<?= h($tab) ?>">
    <div class="search-field"><label for="package-search">Find a package</label>
    <input id="package-search" type="search" name="q" value="<?= h($q) ?>" maxlength="200" placeholder="Description, tracking number, carrier, or status" autocomplete="off"></div>
    <button class="button secondary" type="submit">Search</button>
    <?php if ($q !== ''): ?><a class="clear-search" href="index.php?tab=<?= h($tab) ?>">Clear</a><?php endif; ?>
  </form>

  <section id="results-shell" aria-label="Package results">
    <nav class="package-tabs" aria-label="Package views">
      <?php foreach (['active' => 'Active', 'delivered' => 'Delivered'] as $key => $label): ?>
      <a class="package-tab <?= $tab === $key ? 'selected' : '' ?>" href="index.php?<?= h(http_build_query(['tab' => $key, 'q' => $q])) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= h($label) ?><span class="count"><?= $counts[$key] ?></span></a>
      <?php endforeach; ?>
    </nav>
    <div class="list-heading"><h2><?= $tab === 'active' ? 'On your radar' : 'Delivered history' ?></h2>
      <p><?= count($packages) ?> <?= count($packages) === 1 ? 'package' : 'packages' ?><?= $q !== '' ? ' matching your search' : '' ?> &middot; Latest updates first</p>
    </div>
    <div id="package-list" class="package-list" tabindex="-1">
    <?php if ($loadError): ?>
      <div class="empty-state"><h3>We could not load your packages</h3><p>Please reload the page to try again. Your packages have not been changed.</p><a class="button secondary" href="index.php">Try again</a></div>
    <?php elseif (!$packages): ?>
      <div class="empty-state"><span class="empty-icon" aria-hidden="true"><?= $q !== '' ? '?' : ($tab === 'active' ? '&#10003;' : '&#9633;') ?></span>
        <h3><?= $q !== '' ? 'No matching packages' : ($tab === 'active' ? 'Nothing on the way right now' : 'Your deliveries will live here') ?></h3>
        <p><?= $q !== '' ? 'Try a shorter description, part of a tracking number, or the other tab.' : ($tab === 'active' ? 'Add a package to keep an eye on its journey.' : 'Mark an active package delivered and find it here whenever you need it.') ?></p>
        <a class="button secondary" href="<?= $q !== '' ? 'index.php?tab=' . h($tab) : ($tab === 'active' ? 'add.php' : 'index.php') ?>"><?= $q !== '' ? 'Clear search' : ($tab === 'active' ? 'Add a package' : 'View active packages') ?></a>
      </div>
    <?php else: foreach ($packages as $package):
      $id = (int)$package['id'];
      $carrierNames = ['ups' => 'UPS', 'usps' => 'USPS', 'fedex' => 'FedEx', 'dhl' => 'DHL', 'dhl' => 'DHL', 'amazon' => 'Amazon', 'auto' => 'Auto', '17track' => '17Track'];
      $carrier = $carrierNames[strtolower($package['carrier'])] ?? $package['carrier'];
      $status = trim((string)$package['status']);
      $statusLabel = ucwords(str_replace('_', ' ', $status !== '' ? $status : 'Pending'));
      $badge = $tab === 'delivered' ? 'delivered' : (stripos(str_replace('_', ' ', $status), 'out for delivery') !== false ? 'today' : '');
    ?>
      <article class="package-card" data-package-id="<?= $id ?>">
        <div class="package-main">
          <div class="package-meta"><span class="carrier"><?= h($carrier) ?></span><span class="badge <?= h($badge) ?>"><?= h($statusLabel) ?></span></div>
          <h3><?= h(trim((string)$package['description']) !== '' ? $package['description'] : 'Untitled package') ?></h3>
          <a class="track-link" href="<?= h(getTrackingUrl($package['carrier'], $package['tracking_number'])) ?>" target="_blank" rel="noopener noreferrer"><span class="tracking-number"><?= h($package['tracking_number']) ?></span><span class="track-label">Track package <span aria-hidden="true">&#8599;</span></span><span class="sr-only"> (opens in a new tab)</span></a>
          <p class="movement-detail" data-movement-id="<?= $id ?>" role="status">Checking latest carrier movement…</p>
          <noscript><p>Enable JavaScript to show carrier movement here, or use the tracking link.</p></noscript>
        </div>
        <div class="package-side">
          <p class="updated">Package record updated <time><?= h($package['last_update']) ?></time></p>
          <div class="package-actions">
            <a class="button subtle" href="edit.php?id=<?= $id ?>" aria-label="Edit <?= h($package['description']) ?>">Edit</a>
            <?php if ($tab === 'active'): ?>
            <form method="post" action="mark_delivered.php" class="protected-action">
              <?php context_fields($tab, $q); ?><input type="hidden" name="id" value="<?= $id ?>">
              <button class="button secondary" type="submit">Mark delivered</button>
            </form>
            <?php else: ?>
            <form method="post" action="delete.php" class="protected-action" data-confirm-delete="true">
              <?php context_fields($tab, $q); ?><input type="hidden" name="id" value="<?= $id ?>">
              <button class="button subtle danger" type="submit" aria-label="Delete <?= h($package['description']) ?>">Delete</button>
            </form>
            <?php endif; ?>
          </div>
        </div>
      </article>
    <?php endforeach; endif; ?>
    </div>
    <p class="list-footnote"><?= $tab === 'active' ? 'Marked delivered by mistake? Use Undo to restore the previous status.' : 'Delivered packages stay here until you choose to delete them.' ?></p>
  </section>
</main>
</body>
</html>
