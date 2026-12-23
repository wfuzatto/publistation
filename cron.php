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
if(isset($_GET['diagnostics'])) {
    $extensions=[]; foreach(['pdo_mysql','curl','mbstring','openssl','iconv'] as $extension) $extensions[$extension]=extension_loaded($extension);
    try { db(); $result=['database'=>'ready']; }
    catch(PDOException $e) {
        $state=(string)$e->getCode(); $driver=(int)($e->errorInfo[1]??0);
        $result=['database'=>'failed','sqlstate'=>preg_match('/^[A-Z0-9]{5}$/',$state)?$state:'unknown','driver_code'=>$driver,'location'=>basename($e->getFile()).':'.$e->getLine()];
    } catch(Throwable $e) { $result=['database'=>'failed','error_type'=>get_class($e),'location'=>basename($e->getFile()).':'.$e->getLine()]; }
    echo json_encode(['ok'=>true,'diagnostics'=>$result,'extensions'=>$extensions]); exit;
}
require __DIR__.'/app/opportunity.php';
require __DIR__.'/app/campaigns.php';
ignore_user_abort(true); set_time_limit(0);
try { echo json_encode(['ok'=>true,'result'=>run_worker_batch()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
catch(Throwable) { http_response_code(503); echo '{"ok":false}'; }
