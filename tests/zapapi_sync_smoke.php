<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/zapapi_sync.php';
$pdo=db(); $suffix=bin2hex(random_bytes(6)); $tenants=[];
function sync_check(bool $condition,string $message): void { if(!$condition) throw new RuntimeException($message); }
try {
    foreach(['a','b'] as $suffixPart) {
        $pdo->prepare('INSERT INTO tenants(name,slug) VALUES(?,?)')->execute(['Sync QA','sync-'.$suffixPart.'-'.$suffix]);
        $tenants[]=(int)$pdo->lastInsertId();
    }
    [$a,$b]=$tenants;
    $leads=[];
    foreach([$a,$b] as $tenant) {
        $pdo->prepare('INSERT INTO hotels(tenant_id,name,city,state) VALUES(?,?,?,?)')->execute([$tenant,'QA','São Paulo','SP']);
        $hotel=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO leads(tenant_id,hotel_id,name,phone,source,marketing_consent_at,unsubscribe_token) VALUES(?,?,?,'(11) 99999-1234','qa',NOW(),?)")->execute([$tenant,$hotel,'QA',bin2hex(random_bytes(32))]);
        $leads[]=(int)$pdo->lastInsertId();
    }
    $pdo->prepare("INSERT INTO campaigns(tenant_id,name,channel,body,status) VALUES(?,'QA','whatsapp','QA','sent')")->execute([$a]);
    $campaign=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO deliveries(tenant_id,campaign_id,lead_id,status,provider_id) VALUES(?,?,?,'submitted','123')")->execute([$a,$campaign,$leads[0]]);
    $delivery=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO leads(tenant_id,hotel_id,name,phone,source,unsubscribe_token) SELECT tenant_id,hotel_id,'Other','5511888888888','qa',? FROM leads WHERE id=?")->execute([bin2hex(random_bytes(32)),$leads[0]]);
    $other=(int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO deliveries(tenant_id,campaign_id,lead_id,status,provider_id) VALUES(?,?,?,'submitted','456')")->execute([$a,$campaign,$other]);
    $get=static function(string $path): array {
        if($path==='/v1/jobs/123') return ['status'=>'done','response'=>json_encode(['messages'=>[['id'=>'wamid.test-123']]])];
        if($path==='/v1/jobs/456') return ['status'=>'uncertain','response'=>null];
        if(str_contains($path,'after_id=0&')) return ['data'=>[['payload'=>['change'=>['value'=>[
            'statuses'=>[['id'=>'wamid.test-123','status'=>'delivered']],
            'messages'=>[['from'=>'5511999991234','text'=>['body'=>'SAIR']]]
        ]]]]],'next_after_id'=>'7','has_more'=>true];
        if(str_contains($path,'after_id=7&')) return ['data'=>[['payload'=>['change'=>['value'=>[
            'statuses'=>[['id'=>'wamid.test-123','status'=>'read'],['id'=>'wamid.test-123','status'=>'sent']]
        ]]]]],'next_after_id'=>'8','has_more'=>false];
        if(str_contains($path,'after_id=8&')) return ['data'=>[],'next_after_id'=>'8','has_more'=>false];
        throw new RuntimeException('Unexpected mock request');
    };
    sync_check(sync_gateway_tenant($a,'mock',$get),'Sync did not finish');
    $q=$pdo->prepare('SELECT status,provider_status,provider_message_id FROM deliveries WHERE id=?'); $q->execute([$delivery]); $row=$q->fetch();
    sync_check($row['status']==='submitted'&&$row['provider_status']==='read'&&$row['provider_message_id']==='wamid.test-123','Delivery status was not reconciled');
    $q=$pdo->prepare("SELECT COUNT(*) FROM deliveries WHERE tenant_id=? AND status='needs_review'"); $q->execute([$a]); sync_check((int)$q->fetchColumn()===1,'Uncertain job was not held for review');
    $q=$pdo->prepare('SELECT unsubscribed_at FROM leads WHERE id=?'); $q->execute([$leads[0]]); sync_check($q->fetchColumn()!==null,'Opt-out missing');
    $q->execute([$leads[1]]); sync_check($q->fetchColumn()===null,'Opt-out crossed tenant boundary');
    sync_check(sync_gateway_tenant($a,'mock',$get),'Repeated sync failed');
    $q=$pdo->prepare('SELECT after_id FROM gateway_sync_state WHERE tenant_id=?'); $q->execute([$a]); sync_check((int)$q->fetchColumn()===8,'Cursor did not persist');
    $q=$pdo->prepare("SELECT COUNT(*) FROM activity_log WHERE tenant_id=? AND entity_id=? AND action='unsubscribed'"); $q->execute([$a,$leads[0]]); sync_check((int)$q->fetchColumn()===1,'Opt-out was not idempotent');
    $failed=false; try { sync_gateway_tenant($a,'mock',static function(): array { throw new RuntimeException('Mock unavailable'); }); } catch(RuntimeException) { $failed=true; }
    sync_check($failed,'Gateway failure was swallowed');
    echo "PASS ZapAPI jobs, delivery/read events, opt-out, cursor, retry and tenant isolation".PHP_EOL;
} finally {
    foreach($tenants as $tenant) $pdo->prepare('DELETE FROM tenants WHERE id=?')->execute([$tenant]);
}
