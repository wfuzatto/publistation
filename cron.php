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
require __DIR__.'/app/opportunity.php';
require __DIR__.'/app/campaigns.php';
ignore_user_abort(true); set_time_limit(0);
try { echo json_encode(['ok'=>true,'result'=>run_worker_batch()],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); }
catch(Throwable) { http_response_code(503); echo '{"ok":false}'; }
