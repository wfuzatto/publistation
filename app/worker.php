<?php
declare(strict_types=1);
require_once __DIR__.'/zapapi_sync.php';
require_once __DIR__.'/ai_campaigns.php';

function worker_request_authorized(string $provided,string $expected,bool $secure,string $method): bool {
    return $secure && $method==='POST' && strlen($expected)>=32 && $provided!=='' && hash_equals($expected,$provided);
}
function scheduler_request_authorized(string $provided,string $expectedHash,bool $secure,string $method): bool {
    return $secure && $method==='POST'
        && preg_match('/\A[a-f0-9]{64}\z/D',$provided)===1
        && preg_match('/\A[a-f0-9]{64}\z/D',$expectedHash)===1
        && hash_equals($expectedHash,hash('sha256',$provided));
}
function run_worker_batch(int $deliveryLimit=25,int $municipalLimit=1,int $automationLimit=1): array {
    $pdo=db(); $lock=hash('sha256',envv('DB_DATABASE').'|publistation-worker');
    $q=$pdo->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lock]);
    if((int)$q->fetchColumn()!==1) return ['busy'=>true];
    try {
        $pdo->exec('INSERT INTO worker_heartbeat(id,last_started_at,last_error) VALUES(1,NOW(),0) ON DUPLICATE KEY UPDATE last_started_at=NOW(),last_error=0');
        $gateway=run_gateway_sync();
        $blocked=$gateway['blocked']; unset($gateway['blocked']);
        $flows=run_ai_flows();
        $result=run_campaign_worker($deliveryLimit,$blocked);
        $result['ai_flows']=$flows;
        $result['gateway_sync']=$gateway;
        $result['opportunity_automation']=run_opportunity_automation_worker($automationLimit);
        $result['municipal_search']=run_municipal_search_worker($municipalLimit);
        $result['radar_discovery']=run_radar_discovery_worker();
        $result['ai_proactive']=run_ai_proactive();
        $result['ai_insights']=run_ai_automatic_insights();
        $result['ai_jobs']=run_ai_jobs();
        $failed=(int)($result['failed']??0)+(int)$gateway['failed']+(int)$result['opportunity_automation']['failed']+(int)$result['municipal_search']['failed']+(int)$result['radar_discovery']['failed'];
        $q=$pdo->prepare('UPDATE worker_heartbeat SET last_completed_at=NOW(),last_error=? WHERE id=1'); $q->execute([$failed>0?1:0]);
        return $result;
    } catch(Throwable $e) {
        $pdo->exec('UPDATE worker_heartbeat SET last_error=1 WHERE id=1');
        throw $e;
    } finally {
        $q=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$lock]);
    }
}
