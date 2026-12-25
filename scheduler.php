<?php
declare(strict_types=1);

define('PUBLISTATION_WORKER_REQUEST',true);
require __DIR__.'/app/bootstrap.php';
require __DIR__.'/app/worker.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$secure=(!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS'])!=='off') || (int)($_SERVER['SERVER_PORT']??0)===443;
$token=$_POST['scheduler_token']??'';
if(!is_string($token) || !scheduler_request_authorized($token,envv('SCHEDULER_TOKEN_SHA256'),$secure,(string)($_SERVER['REQUEST_METHOD']??''))) {
    http_response_code(404); echo '{"ok":false}'; exit;
}
if(($_POST['smoke']??'')==='1') {
    try {
        require __DIR__.'/app/production_smoke.php';
        $result=production_smoke();
        if(!$result['ok']) http_response_code(503);
        echo json_encode($result);
    } catch(Throwable) { http_response_code(503); echo '{"ok":false}'; }
    exit;
}
if(($_POST['probe']??'')==='1') {
    try {
        $rows=db()->query('SELECT id,last_completed_at,last_error FROM worker_heartbeat WHERE id IN (1,2)')->fetchAll(PDO::FETCH_UNIQUE);
        $status=$rows[2]??[]; $worker=$rows[1]??[];
        echo json_encode(['ok'=>true,'mode'=>'probe','last_completed_at'=>$status['last_completed_at']??null,'last_error'=>isset($status['last_error'])?(int)$status['last_error']:null,'worker_last_completed_at'=>$worker['last_completed_at']??null,'worker_last_error'=>isset($worker['last_error'])?(int)$worker['last_error']:null]);
    } catch(Throwable) { http_response_code(503); echo '{"ok":false}'; }
    exit;
}
require_once __DIR__.'/app/opportunity.php';
require_once __DIR__.'/app/campaigns.php';
ignore_user_abort(true); set_time_limit(0);
try {
    $pdo=db();
    $pdo->exec('INSERT INTO worker_heartbeat(id,last_started_at,last_error) VALUES(2,NOW(),0) ON DUPLICATE KEY UPDATE last_started_at=NOW(),last_error=0');
    $result=run_worker_batch();
    if(!empty($result['busy'])) { http_response_code(503); echo '{"ok":false}'; exit; }
    $failed=(int)($result['failed']??0)+(int)($result['gateway_sync']['failed']??0)+(int)($result['opportunity_automation']['failed']??0)+(int)($result['municipal_search']['failed']??0)+(int)($result['radar_discovery']['failed']??0);
    $q=$pdo->prepare('UPDATE worker_heartbeat SET last_completed_at=NOW(),last_error=? WHERE id=2'); $q->execute([$failed>0?1:0]);
    if($failed>0) { http_response_code(503); echo '{"ok":false}'; }
    else echo '{"ok":true}';
} catch(Throwable) {
    if(isset($pdo)) { try { $pdo->exec('UPDATE worker_heartbeat SET last_error=1 WHERE id=2'); } catch(Throwable) {} }
    http_response_code(503); echo '{"ok":false}';
}
