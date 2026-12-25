<?php
declare(strict_types=1);
define('PUBLISTATION_WORKER_REQUEST',true);
require __DIR__.'/app/bootstrap.php';
require __DIR__.'/app/worker.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$secure=(!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS'])!=='off') || (int)($_SERVER['SERVER_PORT']??0)===443;
if(!worker_request_authorized((string)($_SERVER['HTTP_X_PUBLISTATION_WORKER']??''),envv('WORKER_TOKEN'),$secure,(string)($_SERVER['REQUEST_METHOD']??''))) {
    http_response_code(404); echo '{"ok":false}'; exit;
}
if(isset($_GET['smoke'])) {
    try {
        require __DIR__.'/app/production_smoke.php';
        $result=production_smoke();
        if(!$result['ok']) http_response_code(503);
        echo json_encode($result);
    } catch(Throwable) { http_response_code(503); echo '{"ok":false}'; }
    exit;
}
if(isset($_GET['diagnostics'])) {
    $extensions=[]; foreach(['pdo_mysql','curl','mbstring','openssl','iconv'] as $extension) $extensions[$extension]=extension_loaded($extension);
    $account=(string)($_SERVER['HTTP_X_PUBLISTATION_ACCOUNT']??'');
    $workerLocation='unknown';
    if(preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$account)) {
        $actual=realpath(__DIR__.'/worker.php');
        foreach(['public_html'=>'/home/'.$account.'/public_html/worker.php','account_root'=>'/home/'.$account.'/worker.php'] as $label=>$candidate) {
            if($actual!==false && realpath($candidate)===$actual) { $workerLocation=$label; break; }
        }
    }
    try { db(); $result=['database'=>'ready']; }
    catch(PDOException $e) {
        $state=(string)($e->errorInfo[0]??$e->getCode()); $driver=(int)($e->errorInfo[1]??0); $message=strtolower($e->getMessage());
        $reason=match(true) { str_contains($message,'getaddrinfo'),str_contains($message,'unknown mysql server host'),str_contains($message,'php_network_getaddresses')=>'dns',str_contains($message,'no such file or directory')=>'socket',str_contains($message,'refused')=>'refused',str_contains($message,'timed out'),str_contains($message,'timeout')=>'timeout',default=>'other' };
        $result=['database'=>'failed','sqlstate'=>preg_match('/^[A-Z0-9]{5}$/',$state)?$state:'unknown','driver_code'=>$driver,'reason'=>$reason,'location'=>basename($e->getFile()).':'.$e->getLine()];
    } catch(Throwable $e) { $result=['database'=>'failed','error_type'=>get_class($e),'location'=>basename($e->getFile()).':'.$e->getLine()]; }
    echo json_encode(['ok'=>true,'diagnostics'=>$result,'extensions'=>$extensions,'worker_location'=>$workerLocation,'delivery_enabled'=>envv('CAMPAIGN_DELIVERY_ENABLED','0')==='1']); exit;
}
require_once __DIR__.'/app/opportunity.php';
require_once __DIR__.'/app/campaigns.php';
ignore_user_abort(true); set_time_limit(0);
try { echo json_encode(['ok'=>true,'result'=>run_worker_batch()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
catch(Throwable) { http_response_code(503); echo '{"ok":false}'; }
