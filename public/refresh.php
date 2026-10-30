<?php
// Free script-only refresh queue. Carrier reads happen only for visitor requests.
require __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
$private = TRACKER_PRIVATE_DIR . '/';
$secret = (getenv('TRACKER_WORKER_KEY') ?: '');
$worker = strlen($secret) >= 32 && hash_equals($secret, (string)($_SERVER['HTTP_X_TRACKER_WORKER'] ?? ''));
$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST'], true)) { http_response_code(405); exit; }
if (!$worker && $method === 'POST' && !hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
    http_response_code(403); echo json_encode(['error'=>'Reload the page and try again.']); exit;
}
session_write_close();
$lock = fopen($private . 'package-refresh.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX)) { http_response_code(503); exit; }
$path = $private . 'package-refresh.json';
$state = is_file($path) ? json_decode(file_get_contents($path), true) : [];
$state = is_array($state) ? $state : [];
$now = time();
if (in_array($state['phase'] ?? '', ['queued','running'], true) && $now - ($state['started'] ?? $state['requested'] ?? 0) > 1200) {
    $state['phase'] = 'failed';
    $state['error'] = 'The update worker did not finish. Saved details are unchanged; press Update to retry.';
}
$answer = [];
if ($worker && $method === 'GET') {
    if (($state['phase'] ?? '') === 'queued') {
        $state['phase'] = 'running'; $state['started'] = $now;
        $rows = $conn->query('SELECT id, carrier, tracking_number, status FROM packages ORDER BY id')->fetch_all(MYSQLI_ASSOC);
        $saved = is_file($private.'package-movements.json') ? json_decode(file_get_contents($private.'package-movements.json'), true) : [];
        $rows = array_values(array_filter($rows, function($r) use ($saved) {
            $old = $saved['packages'][(string)$r['id']] ?? [];
            $identity = hash('sha256', strtolower(trim($r['carrier'])).':'.trim($r['tracking_number']));
            return !(strtolower(trim($r['status'])) === 'delivered' && ($old['identity'] ?? '') === $identity && !empty($old['message']) && !empty($old['checked_at']));
        }));
        $answer = ['claimed'=>true, 'id'=>$state['id'], 'packages'=>$rows];
    } else $answer = ['claimed'=>false];
} elseif ($worker && $method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (($state['phase'] ?? '') !== 'running' || ($input['id'] ?? '') !== ($state['id'] ?? '')) {
        http_response_code(409); echo json_encode(['error'=>'Refresh request no longer active.']); exit;
    }
    if (!empty($input['error'])) {
        $state['phase']='failed'; $state['error']='The worker could not finish. Saved details are unchanged.';
    } else {
        $cachePath=$private.'package-movements.json';
        $saved=is_file($cachePath) ? json_decode(file_get_contents($cachePath),true) : ['packages'=>[]];
        $rows=$conn->query('SELECT id, carrier, tracking_number FROM packages')->fetch_all(MYSQLI_ASSOC);
        $identities=[];
        foreach ($rows as $r) $identities[(string)$r['id']]=hash('sha256',strtolower(trim($r['carrier'])).':'.trim($r['tracking_number']));
        foreach (($input['packages'] ?? []) as $item) {
            $id=(string)($item['id'] ?? '');
            $identity=hash('sha256',strtolower(trim((string)($item['carrier'] ?? ''))).':'.trim((string)($item['tracking_number'] ?? '')));
            if (($identities[$id] ?? '') !== $identity) continue;
            $old=$saved['packages'][$id] ?? [];
            if (($old['identity'] ?? '') !== $identity) $old=[];
            if (!empty($item['error'])) {
                $saved['packages'][$id]=array_merge($old,['identity'=>$identity,'error'=>substr((string)$item['error'],0,1000),'attempted_at'=>gmdate('c')]);
            } elseif (!empty($item['message'])) {
                $clean=['identity'=>$identity,'checked_at'=>gmdate('c')];
                foreach (['message','location','scan_time','estimated_delivery','error'] as $key) $clean[$key]=substr((string)($item[$key] ?? ''),0,1000);
                $saved['packages'][$id]=$clean;
            }
        }
        $saved['packages']=array_intersect_key($saved['packages'] ?? [],$identities);
        $temp=$cachePath.'.demand-tmp';
        if (file_put_contents($temp,json_encode($saved)) === false || !chmod($temp,0640) || !rename($temp,$cachePath)) throw new RuntimeException('Cache save failed');
        $state['phase']='completed'; $state['completed']=$now;
    }
    $answer=['ok'=>true,'phase'=>$state['phase']];
} elseif ($method === 'POST') {
    // Coalesce concurrent visitors/clicks into one request, never repeat in idle tabs.
    if (!in_array($state['phase'] ?? '', ['queued','running'],true)) $state=['id'=>bin2hex(random_bytes(16)),'phase'=>'queued','requested'=>$now];
    $answer=['id'=>$state['id'],'phase'=>$state['phase']];
} else $answer=['id'=>$state['id'] ?? '', 'phase'=>$state['phase'] ?? 'idle', 'error'=>$state['error'] ?? ''];
if (file_put_contents($path,json_encode($state),LOCK_EX) === false) throw new RuntimeException('Queue save failed');
chmod($path,0640);
flock($lock,LOCK_UN); fclose($lock);
echo json_encode($answer);
