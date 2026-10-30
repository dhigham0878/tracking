<?php
require __DIR__ . '/config.php';
require_once __DIR__ . '/tracker-actions.php';
function h($v) { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$editing = basename($_SERVER['SCRIPT_NAME']) === 'edit.php';
$id = $editing ? filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : null;
if ($editing && !$id) tracker_reply(400, 'Invalid package ID.');
$pkg = ['carrier'=>'ups','tracking_number'=>'','description'=>'','status'=>'Pending'];
if ($editing) {
    $stmt=$conn->prepare('SELECT * FROM packages WHERE id = ?');
    $stmt->bind_param('i',$id);$stmt->execute();$pkg=$stmt->get_result()->fetch_assoc();$stmt->close();
    if (!$pkg) tracker_reply(404, 'Package not found.');
}
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    tracker_validate_action();
    foreach (['carrier','tracking_number','description','status'] as $key) {
        if (!is_string($_POST[$key] ?? '')) tracker_reply(400,'Invalid form field.');
    }
    $carrier=strtolower(trim($_POST['carrier'] ?? ''));
    $number=trim($_POST['tracking_number'] ?? '');$description=trim($_POST['description'] ?? '');
    $status=trim($_POST['status'] ?? 'Pending');
    if (!in_array($carrier,['ups','usps','fedex','dhl','amazon','17track','auto'],true) ||
        $number==='' || strlen($number)>190 || $description==='' || strlen($description)>500 || $status==='' || strlen($status)>100) {
        $error='Choose a carrier and enter a tracking number (up to 190 characters), description (up to 500), and status (up to 100).';
        http_response_code(422);
    } else {
        try {
            if ($editing) {
                $stmt=$conn->prepare('UPDATE packages SET carrier=?, tracking_number=?, description=?, status=? WHERE id=?');
                $stmt->bind_param('ssssi',$carrier,$number,$description,$status,$id);
            } else {
                $stmt=$conn->prepare('INSERT INTO packages (carrier,tracking_number,description,status) VALUES (?,?,?,?)');
                $stmt->bind_param('ssss',$carrier,$number,$description,$status);
            }
            $stmt->execute();$stmt->close();tracker_reply(200,$editing?'Package updated.':'Package added.');
        } catch (Throwable $e) { http_response_code(503); $error='Could not save the package. Reload the list before retrying.'; }
    }
    $pkg=['carrier'=>$carrier,'tracking_number'=>$number,'description'=>$description,'status'=>$status];
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $editing?'Edit':'Add' ?> package</title><link rel="stylesheet" href="tracker.css">
<main class="app"><a href="index.php">Back to packages</a><h1><?= $editing?'Edit':'Add' ?> package</h1>
<?php if ($error): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
<form method="post" style="max-width:36rem;display:grid;gap:1rem">
<input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
<label>Carrier <select name="carrier"><?php foreach(['ups','usps','fedex','dhl','amazon','17track','auto'] as $carrier): ?>
<option value="<?= h($carrier) ?>" <?= $pkg['carrier']===$carrier?'selected':'' ?>><?= h(strtoupper($carrier)) ?></option><?php endforeach; ?></select></label>
<label>Tracking number <input name="tracking_number" required maxlength="190" value="<?= h($pkg['tracking_number']) ?>"></label>
<label>Description <input name="description" required maxlength="500" value="<?= h($pkg['description']) ?>"></label>
<label>Status <input name="status" required maxlength="100" value="<?= h($pkg['status']) ?>"></label>
<button class="button primary" type="submit">Save package</button></form></main></html>
