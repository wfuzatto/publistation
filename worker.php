<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__.'/app/bootstrap.php';
require_once __DIR__.'/app/opportunity.php';
require_once __DIR__.'/app/campaigns.php';
require __DIR__.'/app/worker.php';
$limit=25;$municipalLimit=1;$automationLimit=1;
foreach($argv as $arg) {
    if(str_starts_with($arg,'--limit=')) $limit=(int)substr($arg,strlen('--limit='));
    if(str_starts_with($arg,'--municipal-limit=')) $municipalLimit=(int)substr($arg,strlen('--municipal-limit='));
    if(str_starts_with($arg,'--automation-limit=')) $automationLimit=(int)substr($arg,strlen('--automation-limit='));
}
try {
    $result=run_worker_batch($limit,$municipalLimit,$automationLimit);
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
}
catch(Throwable $e) { fwrite(STDERR,'Worker error: '.get_class($e).PHP_EOL); exit(1); }
