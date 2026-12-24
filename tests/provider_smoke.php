<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/campaigns.php';
require dirname(__DIR__).'/app/zapapi_sync.php';

if(envv('CAMPAIGN_DELIVERY_ENABLED')!=='1') throw new RuntimeException('Provider smoke requires delivery enabled against local mocks.');
if(!preg_match('~^http://127\\.0\\.0\\.1:[0-9]+$~',envv('ZAPAPI_BASE_URL'))) throw new RuntimeException('Provider smoke requires a local ZapAPI mock.');
$events=zapapi_read('qa-token','/v1/events?after_id=0&limit=25');
$job=zapapi_read('qa-token','/v1/jobs/123');
if(($events['has_more']??true)!==false || ($job['status']??'')!=='done') throw new RuntimeException('ZapAPI read mock failed.');
$pdo=db(); $suffix=bin2hex(random_bytes(5)); $tenantId=0;
try {
    $q=$pdo->prepare('INSERT INTO tenants(name,slug) VALUES(?,?)'); $q->execute(['Provider QA','provider-qa-'.$suffix]); $tenantId=(int)$pdo->lastInsertId();
    $q=$pdo->prepare('INSERT INTO hotels(tenant_id,name,city,state) VALUES(?,?,?,?)'); $q->execute([$tenantId,'Provider QA Hotel','QA','SP']); $hotelId=(int)$pdo->lastInsertId();
    $q=$pdo->prepare('INSERT INTO leads(tenant_id,hotel_id,name,email,phone,source,consent_at,marketing_consent_at,unsubscribe_token) VALUES(?,?,?,?,?,\'qa\',NOW(),NOW(),?)');
    $q->execute([$tenantId,$hotelId,'Provider QA Guest','provider-qa-'.$suffix.'@example.test','5511999990000',bin2hex(random_bytes(32))]); $leadId=(int)$pdo->lastInsertId();
    setting_put($tenantId,'zapapi_token',secret_encrypt('qa-token'));
    setting_put($tenantId,'mail_from',secret_encrypt('reservas@example.test'));
    setting_put($tenantId,'mail_from_name',secret_encrypt('Hotel QA'));
    setting_put($tenantId,'smtp_host',secret_encrypt('127.0.0.1'));
    setting_put($tenantId,'smtp_port',secret_encrypt(envv('PUBLISTATION_SMTP_PORT','8083')));
    setting_put($tenantId,'smtp_encryption',secret_encrypt('none'));
    $q=$pdo->prepare('INSERT INTO landing_pages(tenant_id,title,slug,headline,body,offer) VALUES(?,?,?,?,?,?)');
    $q->execute([$tenantId,'QA Landing','qa-landing','QA Headline','QA Body','QA CTA']); $landingId=(int)$pdo->lastInsertId();
    $components=[['type'=>'body','parameters'=>[['type'=>'text','text'=>'{campaign_link}']]]];
    $q=$pdo->prepare("INSERT INTO campaigns(tenant_id,name,channel,subject,body,template_name,template_language,template_components,landing_page_id,status) VALUES(?,?,'whatsapp',?,?,?,'pt_BR',?,?,'draft')");
    $q->execute([$tenantId,'Provider QA WhatsApp','Oferta QA','Referência QA','qa_tracking',json_encode($components,JSON_UNESCAPED_UNICODE),$landingId]); $whatsappId=(int)$pdo->lastInsertId();
    $result=queue_campaign($tenantId,$whatsappId); if($result['count']!==1||$result['status']!=='queued') throw new RuntimeException('WhatsApp campaign did not queue one explicitly opted-in test contact.');
    $blocked=run_campaign_worker(10,[$tenantId]); if($blocked['sent']!==0||$blocked['failed']!==0) throw new RuntimeException('Blocked WhatsApp tenant was processed.');
    $worker=run_campaign_worker(10); if($worker['failed']!==0||$worker['sent']!==1) throw new RuntimeException('WhatsApp local mock delivery failed.');
    $q=$pdo->prepare('SELECT status,provider_id FROM deliveries WHERE tenant_id=? AND campaign_id=? AND lead_id=?'); $q->execute([$tenantId,$whatsappId,$leadId]); $whatsapp=$q->fetch();
    if(($whatsapp['status']??'')!=='submitted'||!str_starts_with((string)($whatsapp['provider_id']??''),'mock-')) throw new RuntimeException('WhatsApp delivery was not recorded as asynchronously submitted.');
    $tracking=campaign_tracking_link(['tenant_id'=>$tenantId,'campaign_id'=>$whatsappId,'landing_page_id'=>$landingId],['lead_id'=>$leadId]);
    parse_str((string)parse_url($tracking,PHP_URL_QUERY),$params);
    if((int)(campaign_tracking_reference((string)($params['campaign_link']??''))['campaign_id']??0)!==$whatsappId) throw new RuntimeException('Tracked WhatsApp reference was not validated.');
    $q=$pdo->prepare("INSERT INTO campaigns(tenant_id,name,channel,subject,body,landing_page_id,status) VALUES(?,?,'email',?,?,?, 'draft')"); $q->execute([$tenantId,'Provider QA Email','Oferta QA','Conteúdo SMTP de validação',$landingId]); $emailId=(int)$pdo->lastInsertId();
    $result=queue_campaign($tenantId,$emailId); if($result['count']!==1||$result['status']!=='queued') throw new RuntimeException('Email campaign did not queue one opted-in test contact.');
    $worker=run_campaign_worker(10); if($worker['failed']!==0||$worker['sent']!==1) throw new RuntimeException('Email local SMTP mock delivery failed.');
    $q=$pdo->prepare('SELECT status FROM deliveries WHERE tenant_id=? AND campaign_id=? AND lead_id=?'); $q->execute([$tenantId,$emailId,$leadId]);
    if($q->fetchColumn()!=='sent') throw new RuntimeException('Email delivery was not recorded as sent by the local SMTP mock.');
    $pdo->prepare("UPDATE leads SET origin_city='Campinas / SP' WHERE id=?")->execute([$leadId]);
    $audience=json_encode(['city'=>'Campinas','state'=>'SP','event'=>'QA','event_date'=>'2027-01-14','suggested_start'=>'2026-12-01']);
    $q=$pdo->prepare("INSERT INTO campaigns(tenant_id,name,channel,body,audience_spec,status) VALUES(?,?,'email',?,?,'draft')");
    $q->execute([$tenantId,'Provider QA Segmento','Conteúdo QA',$audience]); $segmentId=(int)$pdo->lastInsertId();
    if(queue_campaign($tenantId,$segmentId)['count']!==1) throw new RuntimeException('Targeted campaign did not queue the matching contact.');
    $pdo->prepare("UPDATE leads SET origin_city='Campinas / RJ' WHERE id=?")->execute([$leadId]);
    $worker=run_campaign_worker(10);
    if($worker['skipped']!==1||$worker['sent']!==0||$worker['failed']!==0) throw new RuntimeException('Changed city was not excluded before delivery.');
    $pdo->prepare("UPDATE leads SET origin_city='Campinas / SP' WHERE id=?")->execute([$leadId]);
    $q->execute([$tenantId,'Provider QA Opt-out','Conteúdo QA',$audience]); $optoutId=(int)$pdo->lastInsertId();
    if(queue_campaign($tenantId,$optoutId)['count']!==1) throw new RuntimeException('Opt-out fixture did not queue.');
    $pdo->prepare('UPDATE leads SET unsubscribed_at=NOW() WHERE id=?')->execute([$leadId]);
    $worker=run_campaign_worker(10);
    if($worker['skipped']!==1||$worker['sent']!==0||$worker['failed']!==0) throw new RuntimeException('Revoked consent was not excluded before delivery.');
    echo "PASS WhatsApp template components and SMTP email delivery used local mocks only.\n";
} finally {
    if($tenantId) { $q=$pdo->prepare('DELETE FROM tenants WHERE id=?'); $q->execute([$tenantId]); }
}
