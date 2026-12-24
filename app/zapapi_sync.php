<?php
declare(strict_types=1);

function zapapi_read(string $token,string $path): array {
    if($token==='' || preg_match('/[\r\n]/',$token) || !function_exists('curl_init')) throw new RuntimeException('Credencial de consulta indisponível.');
    $base=rtrim(envv('ZAPAPI_BASE_URL','https://zapapi.inf.br'),'/');
    $ch=curl_init($base.$path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json']]);
    $raw=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
    $data=is_string($raw)?json_decode($raw,true):null;
    if($status!==200 || !is_array($data)) throw new RuntimeException('Falha na consulta à ZapAPI (HTTP '.$status.').');
    return $data;
}

function gateway_phone(string $phone,bool $international=false): ?string {
    $digits=(string)preg_replace('/\D/','',$phone);
    if(str_starts_with(trim($phone),'+')) $international=true;
    if(!$international && (strlen($digits)===10 || strlen($digits)===11)) $digits='55'.$digits;
    return strlen($digits)>=8 && strlen($digits)<=15 ? $digits : null;
}

function gateway_optout_text(string $text): bool {
    $text=mb_strtoupper(trim($text),'UTF-8');
    return preg_match('/\A(?:SAIR|STOP|PARE|CANCELAR|DESCADASTRAR)[.!\s]*\z/u',$text)===1;
}

function gateway_record_status(PDO $pdo,int $tenant,string $id,string $status): void {
    $ranks=['sent'=>1,'failed'=>2,'delivered'=>3,'read'=>4];
    if(!isset($ranks[$status]) || !preg_match('~\A[A-Za-z0-9._:+/=\-]{1,255}\z~D',$id)) return;
    $rank=$ranks[$status];
    $q=$pdo->prepare('INSERT INTO gateway_receipts(tenant_id,message_id,status,status_rank) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE status=IF(VALUES(status_rank)>status_rank,VALUES(status),status),status_rank=GREATEST(status_rank,VALUES(status_rank))');
    $q->execute([$tenant,$id,$status,$rank]);
    $q=$pdo->prepare("UPDATE deliveries d JOIN gateway_receipts r ON r.tenant_id=d.tenant_id AND r.message_id=d.provider_message_id SET d.provider_status=r.status,d.status=IF(r.status='failed','failed','submitted') WHERE d.tenant_id=? AND d.provider_message_id=? AND d.status IN ('submitted','failed')");
    $q->execute([$tenant,$id]);
}

function gateway_apply_event(PDO $pdo,int $tenant,array $event): void {
    $value=$event['payload']['change']['value']??null;
    if(!is_array($value)) return;
    foreach(($value['statuses']??[]) as $status) if(is_array($status))
        gateway_record_status($pdo,$tenant,(string)($status['id']??''),(string)($status['status']??''));
    foreach(($value['messages']??[]) as $message) {
        if(!is_array($message)) continue;
        $text=$message['text']['body']??$message['button']['text']??$message['interactive']['button_reply']['title']??null;
        $phone=gateway_phone((string)($message['from']??''),true);
        if(!$phone || !is_string($text) || !gateway_optout_text($text)) continue;
        $q=$pdo->prepare('SELECT id,phone FROM leads WHERE tenant_id=? AND phone IS NOT NULL AND unsubscribed_at IS NULL');
        $q->execute([$tenant]);
        foreach($q->fetchAll() as $lead) {
            if(gateway_phone((string)$lead['phone'])!==$phone) continue;
            $u=$pdo->prepare('UPDATE leads SET unsubscribed_at=NOW() WHERE tenant_id=? AND id=? AND unsubscribed_at IS NULL');
            $u->execute([$tenant,$lead['id']]);
            if($u->rowCount()) {
                $log=$pdo->prepare("INSERT INTO activity_log(tenant_id,entity_type,entity_id,action,details) VALUES(?,'lead',?,'unsubscribed',?)");
                $log->execute([$tenant,$lead['id'],json_encode(['channel'=>'whatsapp','source'=>'gateway'])]);
            }
        }
    }
}

function gateway_refresh_campaigns(PDO $pdo,int $tenant): void {
    $q=$pdo->prepare("UPDATE campaigns c SET c.status=IF(EXISTS(SELECT 1 FROM deliveries d WHERE d.tenant_id=c.tenant_id AND d.campaign_id=c.id AND d.status IN ('failed','needs_review')),'completed_with_errors',IF(EXISTS(SELECT 1 FROM deliveries d WHERE d.tenant_id=c.tenant_id AND d.campaign_id=c.id AND d.status='skipped'),'completed_with_skips','sent')) WHERE c.tenant_id=? AND c.channel='whatsapp' AND c.status IN ('sent','completed_with_errors','completed_with_skips') AND NOT EXISTS(SELECT 1 FROM deliveries d WHERE d.tenant_id=c.tenant_id AND d.campaign_id=c.id AND d.status IN ('queued','processing'))");
    $q->execute([$tenant]);
}

function sync_gateway_tenant(int $tenant,string $token,?callable $get=null): bool {
    $pdo=db(); $get??=static fn(string $path): array => zapapi_read($token,$path);
    $q=$pdo->prepare('INSERT INTO gateway_sync_state(tenant_id,last_attempt_at) VALUES(?,NOW()) ON DUPLICATE KEY UPDATE last_attempt_at=NOW()');
    $q->execute([$tenant]);
    try {
        $pdo->prepare('DELETE FROM gateway_receipts WHERE tenant_id=? AND received_at<DATE_SUB(NOW(),INTERVAL 30 DAY)')->execute([$tenant]);
        $q=$pdo->prepare("SELECT id,provider_id FROM deliveries WHERE tenant_id=? AND status='submitted' AND provider_message_id IS NULL AND provider_status IS NULL AND provider_id IS NOT NULL AND (gateway_checked_at IS NULL OR gateway_checked_at<DATE_SUB(NOW(),INTERVAL 15 MINUTE)) ORDER BY COALESCE(gateway_checked_at,'1970-01-01'),id LIMIT 10");
        $q->execute([$tenant]);
        foreach($q->fetchAll() as $delivery) {
            $jobId=(string)$delivery['provider_id'];
            if(!ctype_digit($jobId) || (int)$jobId<1) {
                $pdo->prepare("UPDATE deliveries SET status='needs_review',provider_status='uncertain',error_text='Identificador de job inválido. Verifique antes de reenviar.',gateway_checked_at=NOW() WHERE tenant_id=? AND id=?")->execute([$tenant,$delivery['id']]); continue;
            }
            $job=$get('/v1/jobs/'.$jobId); $state=(string)($job['status']??'');
            if(!in_array($state,['queued','retry','processing','done','failed','uncertain'],true)) throw new RuntimeException('Estado de job desconhecido.');
            $response=$job['response']??null;
            if(is_string($response)) $response=json_decode($response,true);
            $messageId=$response['messages'][0]['id']??null;
            if($state==='done' && (!is_string($messageId) || !preg_match('~\A[A-Za-z0-9._:+/=\-]{1,255}\z~D',$messageId))) $state='uncertain';
            $pdo->beginTransaction();
            try {
                if($state==='done') {
                    $u=$pdo->prepare("UPDATE deliveries SET provider_message_id=?,provider_status='accepted',gateway_checked_at=NOW() WHERE tenant_id=? AND id=?");
                    $u->execute([$messageId,$tenant,$delivery['id']]);
                    $r=$pdo->prepare('SELECT status FROM gateway_receipts WHERE tenant_id=? AND message_id=?'); $r->execute([$tenant,$messageId]);
                    if(($receipt=$r->fetchColumn())!==false) gateway_record_status($pdo,$tenant,$messageId,(string)$receipt);
                } elseif($state==='failed'||$state==='uncertain') {
                    $u=$pdo->prepare('UPDATE deliveries SET status=?,provider_status=?,error_text=?,gateway_checked_at=NOW() WHERE tenant_id=? AND id=?');
                    $u->execute([$state==='failed'?'failed':'needs_review',$state,$state==='failed'?'A ZapAPI informou falha no envio.':'Resultado incerto. Verifique antes de reenviar.',$tenant,$delivery['id']]);
                } else $pdo->prepare('UPDATE deliveries SET gateway_checked_at=NOW() WHERE tenant_id=? AND id=?')->execute([$tenant,$delivery['id']]);
                $pdo->commit();
            } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        }
        $q=$pdo->prepare('SELECT after_id FROM gateway_sync_state WHERE tenant_id=?'); $q->execute([$tenant]); $cursor=(int)$q->fetchColumn();
        for($page=0;$page<2;$page++) {
            $result=$get('/v1/events?after_id='.$cursor.'&limit=25');
            if(!is_array($result['data']??null) || !isset($result['next_after_id'],$result['has_more']) || !ctype_digit((string)$result['next_after_id'])) throw new RuntimeException('Página de eventos inválida.');
            $next=(int)$result['next_after_id']; $more=(bool)$result['has_more'];
            if($next<$cursor || ($more && $next===$cursor)) throw new RuntimeException('Cursor de eventos inválido.');
            $pdo->beginTransaction();
            try {
                foreach($result['data'] as $event) if(is_array($event)) gateway_apply_event($pdo,$tenant,$event);
                $pdo->prepare('UPDATE gateway_sync_state SET after_id=?,last_error=NULL WHERE tenant_id=?')->execute([$next,$tenant]);
                $pdo->commit();
            } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            $cursor=$next;
            if(!$more) {
                gateway_refresh_campaigns($pdo,$tenant);
                $pdo->prepare('UPDATE gateway_sync_state SET last_success_at=NOW(),last_error=NULL WHERE tenant_id=?')->execute([$tenant]);
                return true;
            }
        }
        gateway_refresh_campaigns($pdo,$tenant);
        return false;
    } catch(Throwable $e) {
        $pdo->prepare('UPDATE gateway_sync_state SET last_error=? WHERE tenant_id=?')->execute(['Falha na sincronização. Confira os escopos e a conexão.',$tenant]);
        throw $e;
    }
}

function run_gateway_sync(int $limit=10): array {
    $pdo=db(); $q=$pdo->query("SELECT s.tenant_id,s.setting_value FROM settings s LEFT JOIN gateway_sync_state g ON g.tenant_id=s.tenant_id WHERE s.setting_key='zapapi_monitor_token' AND s.setting_value<>'' ORDER BY COALESCE(g.last_attempt_at,'1970-01-01'),s.tenant_id");
    $rows=$q->fetchAll(); $blocked=[]; $completed=0; $failed=0;
    foreach($rows as $i=>$row) {
        $tenant=(int)$row['tenant_id'];
        if($i>=max(1,$limit)) { $blocked[]=$tenant; continue; }
        try {
            $token=secret_decrypt((string)$row['setting_value']);
            if($token==='') throw new RuntimeException('Credencial inválida.');
            if(sync_gateway_tenant($tenant,$token)) $completed++; else $blocked[]=$tenant;
        } catch(Throwable) {
            $pdo->prepare('INSERT INTO gateway_sync_state(tenant_id,last_attempt_at,last_error) VALUES(?,NOW(),?) ON DUPLICATE KEY UPDATE last_attempt_at=NOW(),last_error=VALUES(last_error)')->execute([$tenant,'Falha na sincronização. Confira os escopos e a conexão.']);
            $failed++; $blocked[]=$tenant;
        }
    }
    return ['completed'=>$completed,'failed'=>$failed,'blocked'=>$blocked];
}
