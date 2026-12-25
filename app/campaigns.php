<?php
declare(strict_types=1);
require_once __DIR__.'/opportunity.php';

function campaign_delivery_enabled(): bool { return envv('CAMPAIGN_DELIVERY_ENABLED','0')==='1'; }

function campaign_audience_for_opportunity(int $tenant,int $opportunityId): array {
    $q=db()->prepare('SELECT o.city_name,o.state,o.event_name,o.event_date,o.campaign_start,o.occasion_scope,o.occasion_city,o.occasion_state,
        h.city hotel_city,h.state hotel_state FROM opportunities o JOIN hotels h ON h.id=o.hotel_id AND h.tenant_id=o.tenant_id
        WHERE o.tenant_id=? AND o.id=?');
    $q->execute([$tenant,$opportunityId]); $row=$q->fetch();
    $state=$row?brazil_state_code((string)$row['state']):null;
    if(!$row || $state===null || trim((string)$row['city_name'])==='') throw new RuntimeException('Oportunidade não encontrada ou sem cidade e UF válidas neste espaço.');
    return ['city'=>$row['city_name'],'state'=>$state,'event'=>$row['event_name'],'event_date'=>$row['event_date'],'suggested_start'=>$row['campaign_start'],
        'hotel_city'=>$row['hotel_city'],'hotel_state'=>$row['hotel_state'],'occasion_scope'=>$row['occasion_scope']];
}

function campaign_audience_decode(?string $raw): ?array {
    if($raw===null || $raw==='') return null;
    $spec=json_decode($raw,true);
    if(is_array($spec) && isset($spec['ai_plan_id'],$spec['cities']) && is_int($spec['ai_plan_id']) && $spec['ai_plan_id']>0 && is_array($spec['cities']) && $spec['cities']) {
        foreach($spec['cities'] as $city) if(!is_array($city)||!is_string($city['city']??null)||trim($city['city'])===''||!is_string($city['state']??null)||brazil_state_code($city['state'])!==$city['state']) throw new RuntimeException('Público da campanha inválido.');
        return $spec;
    }
    if(!is_array($spec)||!is_string($spec['city']??null)||trim($spec['city'])===''||!is_string($spec['state']??null)||brazil_state_code($spec['state'])!==$spec['state']) throw new RuntimeException('Público da campanha inválido.');
    return $spec;
}

function campaign_origin_matches(?string $origin,array $audience): bool {
    if(isset($audience['cities'])) {
        foreach($audience['cities'] as $city) if(campaign_origin_matches($origin,$city)) return true;
        return false;
    }
    if($origin===null) return false;
    [$city,$state]=split_city_origin($origin);
    return $state!==null && $state===($audience['state']??null) && normalized_city_key($city)===normalized_city_key((string)($audience['city']??''));
}

function campaign_tracking_link(array $campaign,array $lead): string {
    if(empty($campaign['landing_page_id'])) return '';
    $reference=['type'=>'campaign_link','tenant'=>(int)$campaign['tenant_id'],'campaign'=>(int)$campaign['campaign_id'],'lead'=>(int)$lead['lead_id'],'landing'=>(int)$campaign['landing_page_id']];
    $token=secret_encrypt(json_encode($reference,JSON_THROW_ON_ERROR));
    return rtrim(envv('APP_URL'),'/').'/?'.http_build_query(['campaign_link'=>$token],'','&',PHP_QUERY_RFC3986);
}

function campaign_tracking_reference(string $token): ?array {
    if($token==='' || strlen($token)>1024) return null;
    $data=json_decode(secret_decrypt($token),true);
    if(!is_array($data)||($data['type']??'')!=='campaign_link') return null;
    foreach(['tenant','campaign','lead','landing'] as $key) if(!isset($data[$key])||!is_int($data[$key])||$data[$key]<1) return null;
    $q=db()->prepare("SELECT c.id campaign_id,c.tenant_id,c.channel,l.id lead_id,p.id landing_id,p.slug landing_slug,t.slug tenant_slug FROM campaigns c JOIN landing_pages p ON p.id=c.landing_page_id AND p.tenant_id=c.tenant_id AND p.active=1 JOIN tenants t ON t.id=c.tenant_id JOIN leads l ON l.id=? AND l.tenant_id=c.tenant_id WHERE c.id=? AND c.tenant_id=? AND p.id=? AND EXISTS (SELECT 1 FROM deliveries d WHERE d.tenant_id=c.tenant_id AND d.campaign_id=c.id AND d.lead_id=l.id AND d.status IN ('processing','sent','submitted'))");
    $q->execute([$data['lead'],$data['campaign'],$data['tenant'],$data['landing']]);
    $row=$q->fetch();
    return $row?:null;
}

function tenant_mail_config(int $tenant): array {
    $get=static fn(string $key,string $fallback=''): string => secret_decrypt(setting_get($tenant,$key)) ?: $fallback;
    return ['from'=>$get('mail_from',envv('MAIL_FROM')),'from_name'=>$get('mail_from_name',envv('MAIL_FROM_NAME','PubliStation')),'host'=>$get('smtp_host',envv('SMTP_HOST')),'port'=>(int)$get('smtp_port',envv('SMTP_PORT','587')),'username'=>$get('smtp_username',envv('SMTP_USERNAME')),'password'=>$get('smtp_password',envv('SMTP_PASSWORD')),'encryption'=>$get('smtp_encryption',envv('SMTP_ENCRYPTION','tls'))];
}
function valid_email_address(string $email): bool { return !preg_match('/[\r\n]/',$email) && filter_var($email,FILTER_VALIDATE_EMAIL)!==false; }
function parse_template_components(string $raw): array {
    $raw=trim($raw);
    if($raw==='') return [];
    if(strlen($raw)>8000) throw new RuntimeException('Os componentes do template não podem exceder 8 KB.');
    try { $components=json_decode($raw,true,16,JSON_THROW_ON_ERROR); }
    catch(JsonException) { throw new RuntimeException('Os componentes WhatsApp precisam estar em JSON válido.'); }
    if(!is_array($components)||!array_is_list($components)||count($components)>10) throw new RuntimeException('Informe uma lista JSON com até 10 componentes de template.');
    foreach($components as $component) {
        if(!is_array($component)||!in_array($component['type']??null,['header','body','button'],true)||!is_array($component['parameters']??null)||!array_is_list($component['parameters'])||count($component['parameters'])>10) throw new RuntimeException('Cada componente precisa de tipo header, body ou button e uma lista de parâmetros.');
        foreach($component['parameters'] as $parameter) if(!is_array($parameter)||($parameter['type']??null)!=='text'||!is_string($parameter['text']??null)||strlen($parameter['text'])>1024) throw new RuntimeException('Cada parâmetro de template deve usar type text e um texto de até 1024 bytes.');
    }
    return $components;
}
function queue_campaign(int $tenant,int $campaignId): array {
    $pdo=db(); $q=$pdo->prepare('SELECT * FROM campaigns WHERE tenant_id=? AND id=?'); $q->execute([$tenant,$campaignId]); $campaign=$q->fetch(); if(!$campaign) throw new RuntimeException('Campanha não encontrada.');
    if(!empty(campaign_audience_decode($campaign['audience_spec']??null)['ai_plan_id'])) throw new RuntimeException('Execute esta campanha pelo Estúdio de IA.');
    $enabled=campaign_delivery_enabled();
    if($enabled && $campaign['channel']==='email' && tenant_mail_config($tenant)['from']==='') throw new RuntimeException('Configure um remetente de e-mail neste espaço ou defina MAIL_FROM.');
    if($enabled && $campaign['channel']==='whatsapp') { if(secret_decrypt(setting_get($tenant,'zapapi_token'))==='') throw new RuntimeException('Configure um token ZapAPI para este espaço.'); if(trim((string)$campaign['template_name'])==='') throw new RuntimeException('Campanhas de WhatsApp precisam de um modelo aprovado pela Meta.'); }
    if(!empty($campaign['landing_page_id'])) {
        $q=$pdo->prepare('SELECT id FROM landing_pages WHERE id=? AND tenant_id=? AND active=1'); $q->execute([$campaign['landing_page_id'],$tenant]);
        if(!$q->fetchColumn()) throw new RuntimeException('Landing page da campanha não está ativa neste espaço.');
        if($campaign['channel']==='whatsapp'&&!str_contains((string)$campaign['template_components'],'{campaign_link}')) throw new RuntimeException('Inclua {campaign_link} em um parâmetro do modelo WhatsApp para rastrear o acesso.');
    }
    $contact=$campaign['channel']==='email'?'email':'phone';
    $audience=campaign_audience_decode($campaign['audience_spec']??null);
    $sql="SELECT l.id,l.origin_city FROM leads l WHERE l.tenant_id=? AND l.marketing_consent_at IS NOT NULL AND l.unsubscribed_at IS NULL AND l.`$contact` IS NOT NULL AND l.`$contact`<>'' AND NOT EXISTS (SELECT 1 FROM deliveries d WHERE d.tenant_id=l.tenant_id AND d.campaign_id=? AND d.lead_id=l.id AND (d.status IN ('sent','submitted','queued','processing','needs_review') OR d.provider_id IS NOT NULL))";
    $q=$pdo->prepare($sql); $q->execute([$tenant,$campaignId]); $ids=[];
    foreach($q->fetchAll() as $lead) if($audience===null||campaign_origin_matches($lead['origin_city'],$audience)) $ids[]=(int)$lead['id'];
    if(!$ids) throw new RuntimeException('Não há leads consentidos e elegíveis para esta campanha.');
    $status=$enabled?'queued':'preview'; $insert=$pdo->prepare('INSERT INTO deliveries(tenant_id,campaign_id,lead_id,status) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE status=IF(status IN (\'sent\',\'submitted\'),status,VALUES(status)),error_text=NULL');
    foreach($ids as $id) $insert->execute([$tenant,$campaignId,$id,$status]);
    $q=$pdo->prepare('UPDATE campaigns SET status=? WHERE id=? AND tenant_id=?'); $q->execute([$status,$campaignId,$tenant]);
    activity('campaign',$campaignId,$enabled?'queued':'preview',['contacts'=>count($ids),'channel'=>$campaign['channel']]);
    return ['count'=>count($ids),'status'=>$status];
}
function smtp_reply($stream): string {
    $result=''; do { $line=fgets($stream,2048); if($line===false) throw new RuntimeException('Conexão SMTP encerrada inesperadamente.'); $result.=$line; } while(strlen($line)>=4 && $line[3]==='-');
    return $result;
}
function smtp_command($stream,string $command,array $codes): string {
    if($command!=='') fwrite($stream,$command."\r\n"); $reply=smtp_reply($stream); $code=(int)substr($reply,0,3); if(!in_array($code,$codes,true)) throw new RuntimeException('Servidor SMTP retornou '.$code.'.'); return $reply;
}
function campaign_email_html(string $body,string $link,string $unsubscribe,?string $image=null): string {
    $escape=static fn(string $s): string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $banner=$image?'<p><img src="'.$escape($image).'" alt="Arte da campanha" width="600" style="max-width:100%;height:auto"></p>':'';
    $cta=$link!==''?'<p><a href="'.$escape($link).'">Consultar a oferta</a></p>':'';
    return '<!doctype html><html lang="pt-BR"><body style="font-family:Arial,sans-serif;color:#173344"><main style="max-width:600px;margin:auto">'
        .$banner.'<p>'.nl2br($escape($body)).'</p>'.$cta.'<p style="font-size:12px"><a href="'.$escape($unsubscribe).'">Cancelar inscrição</a></p></main></body></html>';
}
function campaign_multipart(string $plain,string $html): array {
    $boundary='publistation_'.bin2hex(random_bytes(16));
    $part=static fn(string $type,string $content): string=>"--".$boundary."\r\nContent-Type: ".$type."; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($content),76,"\r\n");
    return ['multipart/alternative; boundary="'.$boundary.'"',$part('text/plain',$plain).$part('text/html',$html)."--".$boundary."--\r\n"];
}
function smtp_send(string $to,string $subject,string $body,string $unsubscribe,array $config,?string $html=null): void {
    $host=$config['host']; $port=(int)$config['port']; $encryption=strtolower($config['encryption']); $from=$config['from']; $fromName=$config['from_name'];
    if(!valid_email_address($from)||!valid_email_address($to)||$host===''||preg_match('/[^A-Za-z0-9.:-]/',$host)||$port<1||$port>65535||!in_array($encryption,['tls','ssl','none'],true)) throw new RuntimeException('Configuração SMTP ou endereço de e-mail inválido.');
    $context=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]]); $target=($encryption==='ssl'?'ssl://':'').$host.':'.$port; $stream=@stream_socket_client($target,$errno,$errstr,15,STREAM_CLIENT_CONNECT,$context); if(!$stream) throw new RuntimeException('Não foi possível conectar ao SMTP.'); stream_set_timeout($stream,15);
    try {
        smtp_reply($stream); smtp_command($stream,'EHLO publistation.local',[250]);
        if($encryption==='tls') { smtp_command($stream,'STARTTLS',[220]); if(!stream_socket_enable_crypto($stream,true,STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('Não foi possível iniciar TLS no SMTP.'); smtp_command($stream,'EHLO publistation.local',[250]); }
        $username=$config['username']; if($username!=='') { smtp_command($stream,'AUTH LOGIN',[334]); smtp_command($stream,base64_encode($username),[334]); smtp_command($stream,base64_encode($config['password']),[235]); }
        smtp_command($stream,'MAIL FROM:<'.$from.'>',[250]); smtp_command($stream,'RCPT TO:<'.$to.'>',[250,251]); smtp_command($stream,'DATA',[354]);
        $encodedSubject='=?UTF-8?B?'.base64_encode(str_replace(["\r","\n"],'',$subject)).'?='; $encodedName='=?UTF-8?B?'.base64_encode(str_replace(["\r","\n"],'',$fromName)).'?=';
        $plain=$body."\n\nCancelar inscrição: ".$unsubscribe;
        if($html!==null) [$type,$encoded]=campaign_multipart($plain,$html);
        else { $type='text/plain; charset=UTF-8'; $encoded=chunk_split(base64_encode($plain),76,"\r\n"); }
        $headers=['From: '.$encodedName.' <'.$from.'>','To: <'.$to.'>','Subject: '.$encodedSubject,'Date: '.date(DATE_RFC2822),'Message-ID: <'.bin2hex(random_bytes(12)).'@publistation.local>','MIME-Version: 1.0','Content-Type: '.$type,'List-Unsubscribe: <'.$unsubscribe.'>','List-Unsubscribe-Post: List-Unsubscribe=One-Click'];
        if($html===null) $headers[]='Content-Transfer-Encoding: base64';
        $message=implode("\r\n",$headers)."\r\n\r\n".$encoded."\r\n."; smtp_command($stream,$message,[250]); smtp_command($stream,'QUIT',[221]);
    } finally { fclose($stream); }
}
function send_campaign_delivery(array $campaign,array $lead): array {
    $pdo=db(); $unsubscribe=rtrim(envv('APP_URL',''),'/?').'/?unsubscribe='.rawurlencode((string)$lead['unsubscribe_token']);
    $trackingLink=campaign_tracking_link($campaign,$lead);
    if($campaign['channel']==='email') {
        if(!valid_email_address((string)$lead['email'])) throw new RuntimeException('O endereço de e-mail do lead é inválido.');
        $subject=str_replace(["\r","\n"],'',(string)($campaign['subject']?:$campaign['name']));
        $config=tenant_mail_config((int)$campaign['tenant_id']);
        $body=(string)$campaign['body'].($trackingLink!==''?"\n\nAcesse a oferta: ".$trackingLink:'');
        $html=null; $spec=campaign_audience_decode($campaign['audience_spec']??null);
        if(!empty($spec['ai_plan_id'])) {
            $q=$pdo->prepare("SELECT a.id FROM ai_assets a JOIN ai_plans p ON p.tenant_id=a.tenant_id AND p.asset_id=a.id WHERE p.tenant_id=? AND p.id=? AND a.approved=1 AND a.mime IN ('image/png','image/jpeg','image/webp')");
            $q->execute([$campaign['tenant_id'],$spec['ai_plan_id']]); $asset=$q->fetchColumn();
            $image=$asset?rtrim(envv('APP_URL'),'/').'/asset.php?id='.(int)$asset:null;
            $html=campaign_email_html((string)$campaign['body'],$trackingLink,$unsubscribe,$image);
        }
        if($config['host']!=='') smtp_send((string)$lead['email'],$subject,$body,$unsubscribe,$config,$html);
        else {
            $from=$config['from']; if(!valid_email_address($from)) throw new RuntimeException('Remetente de e-mail inválido.'); $name=str_replace(["\r","\n"],'',$config['from_name']); $headers='From: =?UTF-8?B?'.base64_encode($name).'?= <'.$from.'>'."\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nList-Unsubscribe: <".$unsubscribe.'>'."\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click";
            $message=$body."\n\nCancelar inscrição: ".$unsubscribe;
            if($html!==null) {
                [$type,$message]=campaign_multipart($message,$html);
                $headers=str_replace('Content-Type: text/plain; charset=UTF-8','Content-Type: '.$type,$headers);
            }
            if(!mail((string)$lead['email'],$subject,$message,$headers)) throw new RuntimeException('A função mail() recusou o envio. Configure SMTP_HOST para usar SMTP autenticado.');
        }
        return ['sent',null];
    }
    $token=secret_decrypt(setting_get((int)$campaign['tenant_id'],'zapapi_token')); if($token===''||!function_exists('curl_init')) throw new RuntimeException('Token ZapAPI ou extensão cURL ausente.');
    $url=rtrim(envv('ZAPAPI_BASE_URL','https://zapapi.inf.br'),'/').'/v1/messages'; $template=['name'=>$campaign['template_name'],'language'=>['code'=>$campaign['template_language']?:'pt_BR']]; $components=parse_template_components((string)($campaign['template_components']??''));
    if($trackingLink!=='') foreach($components as &$component) foreach($component['parameters'] as &$parameter) $parameter['text']=str_replace('{campaign_link}',$trackingLink,$parameter['text']);
    unset($component,$parameter);
    if($components) $template['components']=$components; $payload=['to'=>preg_replace('/\D/','',(string)$lead['phone']),'type'=>'template','template'=>$template];
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Idempotency-Key: publistation-'.$campaign['campaign_id'].'-'.$lead['lead_id'],'Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode($payload,JSON_UNESCAPED_UNICODE)]); $resp=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $networkError=curl_error($ch); curl_close($ch);
    if(($code===200||$code===202) && $resp) { $data=json_decode((string)$resp,true); $job=(string)($data['job_id']??$data['id']??''); return $job!==''?['submitted',$job]:['needs_review',null]; }
    throw new RuntimeException('ZapAPI rejeitou o envio (HTTP '.$code.'). '.$networkError);
}
function run_campaign_worker(int $limit=25,array $blockedWhatsappTenants=[]): array {
    if(!campaign_delivery_enabled()) return ['claimed'=>0,'sent'=>0,'failed'=>0,'disabled'=>true];
    $limit=max(1,min(100,$limit)); $pdo=db();
    $blocked=array_values(array_unique(array_filter(array_map('intval',$blockedWhatsappTenants),static fn(int $id): bool => $id>0)));
    $filter=$blocked?" AND (c.channel<>'whatsapp' OR d.tenant_id NOT IN (".implode(',',$blocked).'))':'';
    $q=$pdo->query("SELECT d.id delivery_id,d.tenant_id,d.campaign_id,d.lead_id,c.name,c.channel,c.subject,c.body,c.template_name,c.template_language,c.template_components,c.landing_page_id,c.audience_spec,c.status campaign_status,l.email,l.phone,l.origin_city,l.marketing_consent_at,l.unsubscribed_at,l.unsubscribe_token FROM deliveries d JOIN campaigns c ON c.id=d.campaign_id AND c.tenant_id=d.tenant_id JOIN leads l ON l.id=d.lead_id AND l.tenant_id=d.tenant_id WHERE d.status='queued' AND c.status IN ('queued','processing') AND (c.scheduled_at IS NULL OR c.scheduled_at<=NOW())".$filter." ORDER BY d.id ASC LIMIT ".$limit);
    $rows=$q->fetchAll(); $sent=0;$failed=0;$skipped=0;
    foreach($rows as $row) {
        $claim=$pdo->prepare("UPDATE deliveries SET status='processing',claimed_at=NOW(),last_attempt_at=NOW(),attempts=attempts+1 WHERE id=? AND status='queued'"); $claim->execute([$row['delivery_id']]); if($claim->rowCount()!==1) continue;
        $set=$pdo->prepare("UPDATE campaigns SET status='processing' WHERE id=? AND tenant_id=? AND status='queued'"); $set->execute([$row['campaign_id'],$row['tenant_id']]);
        try {
            $audience=campaign_audience_decode($row['audience_spec']??null);
            if(!empty($audience['ai_plan_id'])) {
                require_once __DIR__.'/ai_campaigns.php';
                if(!ai_delivery_eligible((int)$row['tenant_id'],(int)$audience['ai_plan_id'],(int)$row['lead_id'],$row['channel']) || ai_recent_contact((int)$row['tenant_id'],(int)$row['lead_id'],(int)$row['delivery_id'])) {
                    $pdo->prepare("UPDATE deliveries SET status='skipped',error_text='Contato fora das regras do fluxo de IA.' WHERE tenant_id=? AND id=?")->execute([$row['tenant_id'],$row['delivery_id']]); $skipped++; continue;
                }
            }
            if($row['marketing_consent_at']===null || $row['unsubscribed_at']!==null || ($audience!==null&&!campaign_origin_matches($row['origin_city'],$audience))) {
                $u=$pdo->prepare("UPDATE deliveries SET status='skipped',error_text=? WHERE id=? AND tenant_id=?");
                $u->execute(['Contato sem autorização atual ou fora da cidade da campanha.',$row['delivery_id'],$row['tenant_id']]); $skipped++; continue;
            }
            [$status,$providerId]=send_campaign_delivery($row,$row); $u=$pdo->prepare('UPDATE deliveries SET status=?,provider_id=?,error_text=?,sent_at=IF(?=\'sent\',NOW(),NULL) WHERE id=? AND tenant_id=?'); $u->execute([$status,$providerId,$status==='needs_review'?'Resposta da ZapAPI sem identificador. Verifique antes de reenviar.':null,$status,$row['delivery_id'],$row['tenant_id']]); if($status==='needs_review') $failed++; else $sent++;
        }
        catch(Throwable $e) { $u=$pdo->prepare("UPDATE deliveries SET status='failed',error_text=? WHERE id=? AND tenant_id=?"); $u->execute([mb_substr($e->getMessage(),0,490),$row['delivery_id'],$row['tenant_id']]); $failed++; }
    }
    $pdo->exec("UPDATE campaigns c SET c.status=IF(EXISTS(SELECT 1 FROM deliveries d WHERE d.campaign_id=c.id AND d.tenant_id=c.tenant_id AND d.status='queued'),'queued',IF(EXISTS(SELECT 1 FROM deliveries d WHERE d.campaign_id=c.id AND d.tenant_id=c.tenant_id AND d.status IN ('failed','needs_review')),'completed_with_errors',IF(EXISTS(SELECT 1 FROM deliveries d WHERE d.campaign_id=c.id AND d.tenant_id=c.tenant_id AND d.status='skipped'),'completed_with_skips','sent'))) WHERE c.status IN ('queued','processing') AND (c.scheduled_at IS NULL OR c.scheduled_at<=NOW())");
    return ['claimed'=>count($rows),'sent'=>$sent,'failed'=>$failed,'skipped'=>$skipped];
}
