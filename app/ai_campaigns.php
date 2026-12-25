<?php
declare(strict_types=1);
require_once __DIR__.'/ai_providers.php';
require_once __DIR__.'/campaigns.php';

function ai_json(array $value): string { return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR); }
function ai_decode(?string $value): array { $data=json_decode($value??'',true); return is_array($data)?$data:[]; }
function ai_plan(int $tenant,int $id): array {
    $q=db()->prepare('SELECT * FROM ai_plans WHERE tenant_id=? AND id=?'); $q->execute([$tenant,$id]);
    $row=$q->fetch(); if(!$row) throw new RuntimeException('Campanha de IA não encontrada neste espaço.');
    return $row;
}
function ai_cities(string $raw): array {
    $out=[];
    foreach(preg_split('/[\r\n;]+/u',$raw) as $line) {
        if(trim($line)==='') continue;
        [$city,$state]=split_city_origin(trim($line));
        if($state===null || $city==='' || mb_strlen($city)>120) throw new RuntimeException('Informe uma cidade e UF por linha, como Campinas / SP.');
        $out[normalized_city_key($city).'/'.$state]=['city'=>$city,'state'=>$state];
    }
    if(!$out || count($out)>30) throw new RuntimeException('Informe de 1 a 30 cidades-alvo.');
    return array_values($out);
}
function ai_geo_match(?string $origin,array $cities): bool {
    foreach($cities as $city) if(campaign_origin_matches($origin,$city)) return true;
    return false;
}
function ai_schema(): array {
    $fields=['name','objective','strategy','offer','subject','email','subject_alt','email_alt','follow_subject','follow_email','whatsapp_copy',
        'landing_headline','landing_body','landing_cta','art_prompt','art_title','art_subtitle'];
    $props=[]; foreach($fields as $field) $props[$field]=['type'=>'string'];
    return ['type'=>'object','properties'=>$props,'required'=>$fields,'additionalProperties'=>false];
}
function ai_validate_content(array $data): array {
    $limits=['name'=>160,'objective'=>500,'strategy'=>3000,'offer'=>500,'subject'=>200,'email'=>12000,'subject_alt'=>200,'email_alt'=>12000,
        'follow_subject'=>200,'follow_email'=>12000,'whatsapp_copy'=>1000,'landing_headline'=>200,
        'landing_body'=>12000,'landing_cta'=>160,'art_prompt'=>1500,'art_title'=>100,'art_subtitle'=>150];
    $out=[];
    foreach($limits as $key=>$max) {
        $value=$data[$key]??null;
        if(!is_string($value) || trim($value)==='' || mb_strlen($value)>$max || str_contains($value,"\0"))
            throw new RuntimeException('Conteúdo inválido no campo '.$key.'.');
        $out[$key]=trim($value);
    }
    foreach(['subject','subject_alt','follow_subject'] as $key) if(preg_match('/[\r\n]/',$out[$key])) throw new RuntimeException('Assunto de e-mail inválido.');
    return $out;
}
function ai_create_plan(int $tenant,string $brief,array $cities,?int $opportunity=null,?string $requestKey=null): int {
    $brief=trim($brief);
    if($brief==='' || mb_strlen($brief)>3000) throw new RuntimeException('Descreva a necessidade em até 3.000 caracteres.');
    if(!$cities) throw new RuntimeException('Selecione as cidades-alvo.');
    $start=null;
    if($opportunity!==null) {
        $q=db()->prepare('SELECT campaign_start FROM opportunities WHERE tenant_id=? AND id=?'); $q->execute([$tenant,$opportunity]);
        $date=$q->fetchColumn(); if($date===false) throw new RuntimeException('Oportunidade não encontrada neste espaço.');
        $start=max(date('Y-m-d H:i:s'),$date.' 09:00:00');
    }
    $key=$requestKey??hash('sha256',ai_json([$opportunity,$brief,$cities]));
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("INSERT INTO ai_plans(tenant_id,opportunity_id,request_key,brief,cities_json,start_at) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
        $q->execute([$tenant,$opportunity,$key,$brief,ai_json($cities),$start]); $id=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT IGNORE INTO ai_jobs(tenant_id,plan_id,kind) VALUES(?,?,'content')")->execute([$tenant,$id]);
        $pdo->commit(); return $id;
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_context(int $tenant,array $plan): string {
    $q=db()->prepare('SELECT name,city,state FROM hotels WHERE tenant_id=?'); $q->execute([$tenant]); $hotel=$q->fetch();
    $brand=setting_get($tenant,'ai_brand_voice','Comunicação acolhedora e objetiva.');
    $context=['hotel'=>$hotel,'destino_hospedagem'=>['cidade'=>$hotel['city']??'','uf'=>$hotel['state']??''],
        'instrucao_comercial'=>'Venda exclusivamente a hospedagem deste hotel na cidade do hotel. As cidades-alvo são origens dos hóspedes.',
        'marca'=>$brand,'necessidade'=>$plan['brief'],'cidades_alvo'=>ai_decode($plan['cities_json'])];
    $q=db()->prepare("SELECT l.origin_city,COUNT(DISTINCT b.id) bookings FROM leads l JOIN bookings b ON b.tenant_id=l.tenant_id AND b.lead_id=l.id
        WHERE l.tenant_id=? AND l.origin_city IS NOT NULL AND b.created_at>=DATE_SUB(NOW(),INTERVAL 24 MONTH)
        GROUP BY l.origin_city ORDER BY bookings DESC LIMIT 10");
    $q->execute([$tenant]); $context['origens_com_reservas']=$q->fetchAll();
    $q=db()->prepare("SELECT id,content_json FROM ai_plans WHERE tenant_id=? AND id<>? AND status IN ('active','completed','paused') ORDER BY id DESC LIMIT 5");
    $q->execute([$tenant,$plan['id']]); $previous=[];
    foreach($q->fetchAll() as $past) {
        $metrics=ai_metrics($tenant,(int)$past['id']); $name=ai_decode($past['content_json'])['name']??'';
        $previous[]=['nome'=>$name,'leads'=>$metrics['attributed_leads'],'reservas'=>$metrics['attributed_bookings'],'receita'=>$metrics['attributed_revenue']];
    }
    $context['campanhas_anteriores']=$previous;
    if($plan['opportunity_id']) {
        $q=db()->prepare('SELECT event_name,event_date,campaign_start,rationale FROM opportunities WHERE tenant_id=? AND id=?');
        $q->execute([$tenant,$plan['opportunity_id']]); $context['oportunidade']=$q->fetch()?:null;
    }
    return 'Prepare campanha hoteleira completa com oferta sem preço ou disponibilidade inventados. Inclua duas mensagens de e-mail, sugestão de WhatsApp para revisão, landing e direção de arte. Contexto em JSON: '.ai_json($context);
}
function ai_asset_store(int $tenant,?int $plan,string $label,string $mime,string $bytes,bool $approved=false,?int $parent=null,string $variant='square'): int {
    if(strlen($bytes)>15*1024*1024 || !in_array($mime,['image/png','image/jpeg','image/webp','image/svg+xml'],true))
        throw new RuntimeException('Arquivo de imagem inválido.');
    $q=db()->prepare('INSERT INTO ai_assets(tenant_id,plan_id,label,mime,bytes,approved,parent_id,variant) VALUES(?,?,?,?,?,?,?,?)');
    $q->execute([$tenant,$plan,mb_substr($label,0,160),$mime,$bytes,$approved?1:0,$parent,$variant]); return (int)db()->lastInsertId();
}
function ai_brand_art(int $tenant,array $content,string $format='square',?string $background=null,string $backgroundMime='image/png'): string {
    [$width,$height,$font,$top,$lineHeight]=match($format) {
        'vertical'=>[1080,1920,64,900,76], 'horizontal'=>[1200,628,46,240,54], default=>[1024,1024,55,510,66]
    };
    $color=setting_get($tenant,'ai_brand_color','#164e63');
    if(!preg_match('/^#[0-9a-fA-F]{6}$/D',$color)) $color='#164e63';
    $q=db()->prepare('SELECT name FROM hotels WHERE tenant_id=?'); $q->execute([$tenant]); $hotel=(string)$q->fetchColumn();
    $escape=static fn(string $s): string=>htmlspecialchars($s,ENT_QUOTES|ENT_XML1|ENT_SUBSTITUTE,'UTF-8');
    $photo=''; $logo=''; $photoId=(int)setting_get($tenant,'ai_brand_photo','0');
    if($background!==null) {
        if(!in_array($backgroundMime,['image/png','image/jpeg','image/webp'],true)) throw new RuntimeException('Formato de fundo inválido.');
        $photo='<image width="'.$width.'" height="'.$height.'" preserveAspectRatio="xMidYMid slice" href="data:'.$backgroundMime.';base64,'.base64_encode($background).'"/>';
    } elseif($photoId) {
        $q=db()->prepare('SELECT mime,bytes FROM ai_assets WHERE tenant_id=? AND id=? AND plan_id IS NULL AND approved=1');
        $q->execute([$tenant,$photoId]); $asset=$q->fetch();
        if($asset && in_array($asset['mime'],['image/png','image/jpeg','image/webp'],true))
            $photo='<image width="'.$width.'" height="'.$height.'" preserveAspectRatio="xMidYMid slice" href="data:'.$asset['mime'].';base64,'.base64_encode($asset['bytes']).'"/>';
    }
    $logoId=(int)setting_get($tenant,'ai_brand_logo','0');
    if($logoId) {
        $q=db()->prepare('SELECT mime,bytes FROM ai_assets WHERE tenant_id=? AND id=? AND plan_id IS NULL AND approved=1');
        $q->execute([$tenant,$logoId]); $asset=$q->fetch();
        if($asset && in_array($asset['mime'],['image/png','image/jpeg','image/webp'],true))
            $logo='<image x="70" y="60" width="220" height="100" preserveAspectRatio="xMinYMid meet" href="data:'.$asset['mime'].';base64,'.base64_encode($asset['bytes']).'"/>';
    }
    $wrap=static function(string $s,int $width) use($escape): array {
        $lines=[]; $line='';
        foreach(preg_split('/\s+/u',$s) as $word) {
            if($line!=='' && mb_strlen($line.' '.$word)>$width) { $lines[]=$escape($line); $line=''; }
            $line=trim($line.' '.$word);
        }
        if($line!=='') $lines[]=$escape($line); return array_slice($lines,0,4);
    };
    $title=$wrap($content['art_title'],$format==='horizontal'?36:24); $subtitle=$wrap($content['art_subtitle'],42);
    if($format==='horizontal') $subtitle=array_slice($subtitle,0,2);
    $texts=''; $y=$top;
    foreach($title as $line) { $texts.='<text x="70" y="'.$y.'" font-size="'.$font.'" font-weight="bold">'.$line.'</text>'; $y+=$lineHeight; }
    $y+=18; foreach($subtitle as $line) { $texts.='<text x="70" y="'.$y.'" font-size="27">'.$line.'</text>'; $y+=36; }
    return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$width.'" height="'.$height.'" viewBox="0 0 '.$width.' '.$height.'"><rect width="'.$width.'" height="'.$height.'" fill="'.$color.'"/>'.$photo.'<rect width="'.$width.'" height="'.$height.'" fill="'.$color.'" opacity=".64"/>'.($logo?:'<text x="70" y="110" fill="white" font-family="Arial,sans-serif" font-size="28">'.$escape($hotel).'</text>').'<g fill="white" font-family="Arial,sans-serif">'.$texts.'</g></svg>';
}
function run_ai_jobs(int $limit=1,?callable $textTransport=null,?callable $imageTransport=null,?int $onlyTenant=null): array {
    $pdo=db(); $result=['completed'=>0,'failed'=>0];
    // A crash after a paid request must not silently repeat it.
    $pdo->exec("UPDATE ai_plans p JOIN ai_jobs j ON j.tenant_id=p.tenant_id AND j.plan_id=p.id
        SET p.status='failed',p.last_error='Execução interrompida; revise o consumo antes de repetir.'
        WHERE j.kind<>'analysis' AND j.status='processing' AND j.claimed_at<DATE_SUB(NOW(),INTERVAL 10 MINUTE)");
    $pdo->exec("UPDATE ai_jobs SET status='failed',last_error='Execução interrompida; revise o consumo antes de tentar novamente.' WHERE status='processing' AND claimed_at<DATE_SUB(NOW(),INTERVAL 10 MINUTE)");
    $q=$pdo->prepare("SELECT * FROM ai_jobs WHERE status='queued'".($onlyTenant!==null?' AND tenant_id=?':'')." ORDER BY id LIMIT ".max(1,min(5,$limit)));
    $q->execute($onlyTenant!==null?[$onlyTenant]:[]); $rows=$q->fetchAll();
    foreach($rows as $job) {
        $tenant=(int)$job['tenant_id']; $id=(int)$job['id']; $planId=(int)$job['plan_id'];
        $q=$pdo->prepare("UPDATE ai_jobs SET status='processing',claimed_at=NOW(),attempts=attempts+1 WHERE tenant_id=? AND id=? AND status='queued'");
        $q->execute([$tenant,$id]); if($q->rowCount()!==1) continue;
        try {
            $plan=ai_plan($tenant,$planId);
            if($job['kind']==='content') {
                $content=ai_validate_content(ai_provider_text($tenant,$planId,ai_context($tenant,$plan),ai_schema(),$textTransport));
                $pdo->beginTransaction();
                $pdo->prepare("UPDATE ai_plans SET content_json=?,status='art_pending',last_error=NULL WHERE tenant_id=? AND id=?")->execute([ai_json($content),$tenant,$planId]);
                $pdo->prepare("INSERT IGNORE INTO ai_jobs(tenant_id,plan_id,kind) VALUES(?,?,'art')")->execute([$tenant,$planId]);
                $pdo->commit();
            } elseif($job['kind']==='art') {
                $content=ai_validate_content(ai_decode($plan['content_json']));
                $mode=setting_get($tenant,'ai_art_mode','template');
                if($mode==='openai') {
                    $bytes=ai_provider_image($tenant,$planId,'Crie uma arte promocional conceitual de hotelaria, sem texto ou instalações específicas inventadas. '.$content['art_prompt'],$imageTransport);
                    $mime='image/png';
                } else { $bytes=ai_brand_art($tenant,$content); $mime='image/svg+xml'; }
                $pdo->beginTransaction();
                $asset=ai_asset_store($tenant,$planId,$content['art_title'],$mime,$bytes);
                foreach(['vertical','horizontal'] as $variant) {
                    $rendition=ai_brand_art($tenant,$content,$variant,$mime==='image/png'?$bytes:null);
                    ai_asset_store($tenant,$planId,$content['art_title'].' · '.$variant,'image/svg+xml',$rendition,false,$asset,$variant);
                }
                $pdo->prepare("UPDATE ai_plans SET asset_id=?,status='review',last_error=NULL WHERE tenant_id=? AND id=?")->execute([$asset,$tenant,$planId]);
                $pdo->commit();
            } elseif($job['kind']==='refine') {
                $previous=ai_validate_content(ai_decode($plan['content_json']));
                $prompt=ai_context($tenant,$plan).' Conteúdo atual: '.ai_json($previous).' Ajustes solicitados: '.(string)$plan['refinement'];
                $content=ai_validate_content(ai_provider_text($tenant,$planId,$prompt,ai_schema(),$textTransport));
                $pdo->prepare("UPDATE ai_plans SET content_json=?,status='review',revision=revision+1,last_error=NULL WHERE tenant_id=? AND id=?")
                    ->execute([ai_json($content),$tenant,$planId]);
            } elseif($job['kind']==='analysis') {
                $q=$pdo->prepare('SELECT id,metrics_json FROM ai_insights WHERE tenant_id=? AND plan_id=? ORDER BY id DESC LIMIT 1'); $q->execute([$tenant,$planId]); $snapshot=$q->fetch();
                if(!$snapshot) throw new RuntimeException('Métricas não encontradas.');
                $fields=['observations','hypotheses','recommendations','limitations']; $props=[];
                foreach($fields as $field) $props[$field]=['type'=>'string'];
                $schema=['type'=>'object','properties'=>$props,'required'=>$fields,'additionalProperties'=>false];
                $analysis=ai_provider_text($tenant,$planId,'Analise somente os dados agregados abaixo. Separe observações, hipóteses, recomendações e limitações. Não afirme causalidade. Dados: '.$snapshot['metrics_json'],$schema,$textTransport);
                foreach($fields as $field) if(!is_string($analysis[$field]??null)||trim($analysis[$field])===''||mb_strlen($analysis[$field])>5000) throw new RuntimeException('Análise inválida.');
                $pdo->prepare('UPDATE ai_insights SET analysis_json=? WHERE tenant_id=? AND plan_id=? AND id=?')->execute([ai_json($analysis),$tenant,$planId,$snapshot['id']]);
            } else throw new RuntimeException('Tipo de tarefa inválido.');
            $pdo->prepare("UPDATE ai_jobs SET status='completed',completed_at=NOW(),last_error=NULL WHERE tenant_id=? AND id=?")->execute([$tenant,$id]);
            if($job['kind']==='art') {
                try { ai_refresh_audience($tenant,$planId); }
                catch(RuntimeException $e) { $pdo->prepare('UPDATE ai_plans SET last_error=? WHERE tenant_id=? AND id=?')->execute([mb_substr($e->getMessage(),0,300),$tenant,$planId]); }
            }
            $result['completed']++;
        } catch(Throwable $e) {
            if($pdo->inTransaction()) $pdo->rollBack();
            $message=$e instanceof RuntimeException?mb_substr($e->getMessage(),0,300):'Falha interna na geração.';
            $pdo->prepare("UPDATE ai_jobs SET status='failed',completed_at=NOW(),last_error=? WHERE tenant_id=? AND id=?")->execute([$message,$tenant,$id]);
            if($job['kind']!=='analysis') $pdo->prepare("UPDATE ai_plans SET status='failed',last_error=? WHERE tenant_id=? AND id=?")->execute([$message,$tenant,$planId]);
            $result['failed']++;
        }
    }
    return $result;
}

function ai_lead_candidates(int $tenant,array $cities,string $brief=''): Generator {
    $q=db()->prepare("SELECT l.id,l.origin_city,l.email,l.phone,l.stage,l.notes,l.created_at,l.marketing_consent_at,l.unsubscribed_at,
      (SELECT COUNT(*) FROM tracking_events t WHERE t.tenant_id=l.tenant_id AND t.lead_id=l.id AND t.created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY) AND t.event_type IN ('campaign_click','lead_capture')) interactions,
      (SELECT COUNT(*) FROM bookings b WHERE b.tenant_id=l.tenant_id AND b.lead_id=l.id) bookings_count,
      (SELECT COUNT(*) FROM bookings b WHERE b.tenant_id=l.tenant_id AND b.lead_id=l.id AND b.checkin>=CURDATE()) future_bookings
      FROM leads l WHERE l.tenant_id=? AND l.id<? AND l.marketing_consent_at IS NOT NULL AND l.unsubscribed_at IS NULL ORDER BY l.id DESC LIMIT 500");
    $cursor=PHP_INT_MAX; $seen=[];
    $words=preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower($brief,'UTF-8'),-1,PREG_SPLIT_NO_EMPTY);
    $words=array_values(array_diff(array_filter($words,static fn($w)=>mb_strlen($w)>=5),['hotel','hotéis','campanha','para','oferta','hospedagem','cidade','turistas']));
    do {
      $q->execute([$tenant,$cursor]); $rows=$q->fetchAll();
      foreach($rows as $row) {
        $cursor=(int)$row['id'];
        if(!ai_geo_match($row['origin_city'],$cities) || $row['stage']==='booked' || (int)$row['future_bookings']>0) continue;
        $email=valid_email_address((string)$row['email'])?strtolower(trim((string)$row['email'])):'';
        $phone=preg_replace('/\D/','',(string)$row['phone']); if(strlen($phone)<10 || strlen($phone)>15) $phone='';
        if($email==='') continue; // The first step is email.
        if(($email!=='' && isset($seen['e:'.$email])) || ($phone!=='' && isset($seen['p:'.$phone]))) continue;
        $score=25; $reasons=['cidade compatível +25'];
        if(in_array($row['stage'],['qualified','proposal'],true)) { $score+=25; $reasons[]='interesse comercial +25'; }
        elseif($row['stage']==='contacted') { $score+=10; $reasons[]='contato anterior +10'; }
        if((int)$row['interactions']>0) { $score+=15; $reasons[]='interação recente +15'; }
        if((int)$row['bookings_count']>0) { $score+=10; $reasons[]='reserva anterior +10'; }
        $interest=preg_split('/[^\p{L}\p{N}]+/u',mb_strtolower((string)$row['notes'],'UTF-8'),-1,PREG_SPLIT_NO_EMPTY);
        if(array_intersect($words,$interest)) { $score+=15; $reasons[]='interesse registrado relacionado +15'; }
        if(strtotime((string)$row['created_at'])>=strtotime('-30 days')) { $score+=5; $reasons[]='cadastro recente +5'; }
        if($score<45) continue;
        if($email!=='') $seen['e:'.$email]=true;
        if($phone!=='') $seen['p:'.$phone]=true;
        yield ['id'=>(int)$row['id'],'score'=>min(100,$score),'reason'=>implode('; ',$reasons),'email'=>$email,'phone'=>$phone,'origin'=>$row['origin_city']];
      }
    } while(count($rows)===500);
}
function ai_refresh_audience(int $tenant,int $planId): int {
    $pdo=db(); $own=!$pdo->inTransaction(); if($own) $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("SELECT * FROM ai_plans WHERE tenant_id=? AND id=? AND status='review' FOR UPDATE"); $q->execute([$tenant,$planId]); $plan=$q->fetch();
        if(!$plan) throw new RuntimeException('A lista só pode ser revisada em rascunho.');
        $q=$pdo->prepare('SELECT lead_id FROM ai_audience WHERE tenant_id=? AND plan_id=? AND included=0'); $q->execute([$tenant,$planId]);
        $excluded=array_fill_keys(array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN)),true);
        $pdo->prepare('DELETE FROM ai_audience WHERE tenant_id=? AND plan_id=?')->execute([$tenant,$planId]);
        $insert=$pdo->prepare('INSERT INTO ai_audience(tenant_id,plan_id,lead_id,score,reason,included) VALUES(?,?,?,?,?,?)');
        $count=0;
        foreach(ai_lead_candidates($tenant,ai_decode($plan['cities_json']),$plan['brief']) as $c) {
            $insert->execute([$tenant,$planId,$c['id'],$c['score'],$c['reason'],isset($excluded[$c['id']])?0:1]); $count++;
        }
        if($own) $pdo->commit(); return $count;
    } catch(Throwable $e) { if($own && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_save_draft(int $tenant,int $id,array $content,array $cities): void {
    $content=ai_validate_content($content);
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("UPDATE ai_plans SET content_json=?,cities_json=?,revision=revision+1 WHERE tenant_id=? AND id=? AND status='review'");
        $q->execute([ai_json($content),ai_json($cities),$tenant,$id]);
        if($q->rowCount()!==1) throw new RuntimeException('A campanha foi alterada por outra pessoa.');
        ai_refresh_audience($tenant,$id); $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_rebuild_art(int $tenant,int $id): void {
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("UPDATE ai_plans SET status='art_pending',revision=revision+1 WHERE tenant_id=? AND id=? AND status='review'"); $q->execute([$tenant,$id]);
        if($q->rowCount()!==1) throw new RuntimeException('Campanha indisponível para nova arte.');
        $pdo->prepare("INSERT INTO ai_jobs(tenant_id,plan_id,kind) VALUES(?,?,'art') ON DUPLICATE KEY UPDATE status='queued',claimed_at=NULL,completed_at=NULL,last_error=NULL")->execute([$tenant,$id]);
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_request_refinement(int $tenant,int $id,string $request): void {
    $request=trim($request); if($request==='' || mb_strlen($request)>2000) throw new RuntimeException('Descreva o ajuste em até 2.000 caracteres.');
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("UPDATE ai_plans SET status='refining',refinement=? WHERE tenant_id=? AND id=? AND status='review'"); $q->execute([$request,$tenant,$id]);
        if($q->rowCount()!==1) throw new RuntimeException('Campanha indisponível para ajuste.');
        $pdo->prepare("INSERT INTO ai_jobs(tenant_id,plan_id,kind) VALUES(?,?,'refine') ON DUPLICATE KEY UPDATE status='queued',claimed_at=NULL,completed_at=NULL,last_error=NULL")->execute([$tenant,$id]);
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_replace_art(int $tenant,int $id,string $mime,string $bytes): void {
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("SELECT id FROM ai_plans WHERE tenant_id=? AND id=? AND status='review' FOR UPDATE"); $q->execute([$tenant,$id]);
        if(!$q->fetchColumn()) throw new RuntimeException('Arte bloqueada após aprovação.');
        $content=ai_validate_content(ai_decode(ai_plan($tenant,$id)['content_json']));
        $asset=ai_asset_store($tenant,$id,'Arte enviada pelo hotel',$mime,$bytes);
        foreach(['vertical','horizontal'] as $format)
            ai_asset_store($tenant,$id,'Arte · '.$format,'image/svg+xml',ai_brand_art($tenant,$content,$format,$bytes,$mime),false,$asset,$format);
        $pdo->prepare("UPDATE ai_plans SET asset_id=?,revision=revision+1 WHERE tenant_id=? AND id=?")->execute([$asset,$tenant,$id]);
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_retry_job(int $tenant,int $id): void {
    $pdo=db(); $pdo->beginTransaction();
    try {
        $plan=ai_plan($tenant,$id); if($plan['status']!=='failed') throw new RuntimeException('A campanha não está em falha.');
        $q=$pdo->prepare("UPDATE ai_jobs SET status='queued',claimed_at=NULL,completed_at=NULL,last_error=NULL WHERE tenant_id=? AND plan_id=? AND status='failed'");
        $q->execute([$tenant,$id]); if(!$q->rowCount()) throw new RuntimeException('Nenhuma tarefa falha para repetir.');
        $pdo->prepare("UPDATE ai_plans SET status='queued',last_error=NULL WHERE tenant_id=? AND id=?")->execute([$tenant,$id]); $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_approve(int $tenant,int $id,int $user,string $start,array $whatsapp=[],bool $experiment=false): void {
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$start);
    if(!$date || $date->format('Y-m-d\TH:i')!==$start) throw new RuntimeException('Informe uma data e hora válidas.');
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT id FROM ai_plans WHERE tenant_id=? AND id=? FOR UPDATE'); $q->execute([$tenant,$id]);
        if(!$q->fetchColumn()) throw new RuntimeException('Campanha não encontrada.');
        $plan=ai_plan($tenant,$id);
        if($plan['status']!=='review' || !$plan['asset_id']) throw new RuntimeException('Revise a campanha e a arte antes de aprovar.');
        $content=ai_validate_content(ai_decode($plan['content_json'])); $cities=ai_decode($plan['cities_json']);
        $q=$pdo->prepare('SELECT COUNT(*) FROM ai_audience WHERE tenant_id=? AND plan_id=? AND included=1'); $q->execute([$tenant,$id]);
        if(!(int)$q->fetchColumn()) throw new RuntimeException('Gere e revise uma lista de contatos antes de aprovar.');
        $q=$pdo->prepare('SELECT id FROM ai_assets WHERE tenant_id=? AND plan_id=? AND id=?'); $q->execute([$tenant,$id,$plan['asset_id']]);
        if(!$q->fetchColumn()) throw new RuntimeException('Arte não encontrada neste espaço.');
        $waName=trim((string)($whatsapp['name']??'')); $components=''; $lang='pt_BR';
        if($waName!=='') {
            if(empty($whatsapp['approved']) || !preg_match('/^[a-z0-9_]{1,180}$/D',$waName)) throw new RuntimeException('Informe um modelo WhatsApp aprovado pela Meta.');
            $lang=(string)($whatsapp['language']??'pt_BR'); if(!preg_match('/^[a-z]{2}(?:_[A-Z]{2})?$/D',$lang)) throw new RuntimeException('Idioma do modelo inválido.');
            $parts=parse_template_components((string)($whatsapp['components']??''));
            foreach($parts as &$part) foreach($part['parameters'] as &$parameter) $parameter['text']=str_replace('{whatsapp_copy}',$content['whatsapp_copy'],$parameter['text']);
            unset($part,$parameter);
            $components=ai_json($parts); parse_template_components($components);
            if(!str_contains($components,'{campaign_link}')) throw new RuntimeException('O modelo WhatsApp precisa de um parâmetro para {campaign_link}.');
        }
        $slug='campanha-ia-'.$id.'-'.bin2hex(random_bytes(4));
        $q=$pdo->prepare('INSERT INTO landing_pages(tenant_id,title,slug,headline,body,offer,active,hero_asset_id) VALUES(?,?,?,?,?,?,1,?)');
        $q->execute([$tenant,$content['name'],$slug,$content['landing_headline'],$content['landing_body']."\n\nOferta: ".$content['offer'],$content['landing_cta'],$plan['asset_id']]); $landing=(int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE ai_assets SET approved=1 WHERE tenant_id=? AND plan_id=? AND id=?')->execute([$tenant,$id,$plan['asset_id']]);
        $pdo->prepare('UPDATE ai_assets SET approved=1 WHERE tenant_id=? AND plan_id=? AND parent_id=?')->execute([$tenant,$id,$plan['asset_id']]);
        $steps=[['email',0,$content['subject'],$content['email']],['email',4,$content['follow_subject'],$content['follow_email']]];
        if($waName!=='') $steps[]=['whatsapp',4,null,$content['whatsapp_copy']];
        $spec=ai_json(['ai_plan_id'=>$id,'cities'=>$cities]);
        $campaign=$pdo->prepare("INSERT INTO campaigns(tenant_id,name,channel,subject,body,status,landing_page_id,audience_spec,template_name,template_language,template_components) VALUES(?,?,?,?,?,'draft',?,?,?,?,?)");
        $stepInsert=$pdo->prepare('INSERT INTO ai_flow_steps(tenant_id,plan_id,step_no,delay_days,channel,campaign_id) VALUES(?,?,?,?,?,?)');
        foreach($steps as $index=>[$channel,$delay,$subject,$body]) {
            $campaign->execute([$tenant,mb_substr($content['name'].' · etapa '.($index+1),0,160),$channel,$subject,$body,$landing,$spec,
                $channel==='whatsapp'?$waName:null,$channel==='whatsapp'?$lang:null,$channel==='whatsapp'?$components:null]);
            $campaignId=(int)$pdo->lastInsertId();
            $stepInsert->execute([$tenant,$id,$index+1,$delay,$channel,$campaignId]);
            if($index===0 && $experiment) {
                $campaign->execute([$tenant,mb_substr($content['name'].' · variante B',0,160),'email',$content['subject_alt'],$content['email_alt'],$landing,$spec,null,null,null]);
                $variant=(int)$pdo->lastInsertId();
                $pdo->prepare('UPDATE ai_flow_steps SET variant_campaign_id=? WHERE tenant_id=? AND plan_id=? AND step_no=1')->execute([$variant,$tenant,$id]);
            }
        }
        $pdo->prepare("UPDATE ai_plans SET status='approved',approved_by=?,approved_at=NOW(),start_at=?,landing_id=?,delivery_json=? WHERE tenant_id=? AND id=?")
            ->execute([$user,$date->format('Y-m-d H:i:s'),$landing,ai_json(['whatsapp_template'=>$waName]),$tenant,$id]);
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_activate(int $tenant,int $id): void {
    if(!campaign_delivery_enabled()) throw new RuntimeException('O ambiente está em modo de prévia. Habilite a entrega antes de iniciar.');
    $mail=tenant_mail_config($tenant);
    if(!valid_email_address($mail['from'])) throw new RuntimeException('Configure o remetente de e-mail do hotel.');
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT id FROM ai_plans WHERE tenant_id=? AND id=? FOR UPDATE'); $q->execute([$tenant,$id]);
        if(!$q->fetchColumn()) throw new RuntimeException('Campanha não encontrada.');
        $plan=ai_plan($tenant,$id);
        if($plan['status']==='paused') {
            $pdo->prepare("UPDATE ai_plans SET status='active' WHERE tenant_id=? AND id=?")->execute([$tenant,$id]);
            $pdo->prepare("UPDATE campaigns c JOIN ai_flow_steps s ON s.tenant_id=c.tenant_id AND (s.campaign_id=c.id OR s.variant_campaign_id=c.id) SET c.status='queued' WHERE s.tenant_id=? AND s.plan_id=? AND EXISTS (SELECT 1 FROM deliveries d WHERE d.tenant_id=c.tenant_id AND d.campaign_id=c.id AND d.status='queued')")->execute([$tenant,$id]);
            $pdo->commit(); return;
        }
        if($plan['status']!=='approved') throw new RuntimeException('A campanha precisa estar aprovada.');
        $wa=ai_decode($plan['delivery_json'])['whatsapp_template']??'';
        if($wa!=='' && secret_decrypt(setting_get($tenant,'zapapi_token'))==='') throw new RuntimeException('Configure a ZapAPI para ativar o fluxo.');
        $pdo->prepare("INSERT INTO ai_enrollments(tenant_id,plan_id,lead_id,due_at) SELECT tenant_id,plan_id,lead_id,GREATEST(NOW(),COALESCE(?,NOW())) FROM ai_audience WHERE tenant_id=? AND plan_id=? AND included=1")
            ->execute([$plan['start_at'],$tenant,$id]);
        $pdo->prepare("UPDATE ai_plans SET status='active' WHERE tenant_id=? AND id=?")->execute([$tenant,$id]); $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_delivery_eligible(int $tenant,int $planId,int $leadId,string $channel): bool {
    $q=db()->prepare("SELECT l.*,p.cities_json FROM leads l JOIN ai_audience a ON a.tenant_id=l.tenant_id AND a.lead_id=l.id
      JOIN ai_plans p ON p.tenant_id=a.tenant_id AND p.id=a.plan_id
      JOIN ai_enrollments e ON e.tenant_id=a.tenant_id AND e.plan_id=a.plan_id AND e.lead_id=a.lead_id AND e.status='active'
      WHERE l.tenant_id=? AND l.id=? AND p.id=? AND p.status='active' AND a.included=1");
    $q->execute([$tenant,$leadId,$planId]); $lead=$q->fetch();
    if(!$lead || !$lead['marketing_consent_at'] || $lead['unsubscribed_at'] || $lead['stage']==='booked' || !ai_geo_match($lead['origin_city'],ai_decode($lead['cities_json']))) return false;
    if($channel==='email' && !valid_email_address((string)$lead['email'])) return false;
    if($channel==='whatsapp' && !preg_match('/^\d{10,15}$/D',preg_replace('/\D/','',(string)$lead['phone']))) return false;
    $q=db()->prepare('SELECT COUNT(*) FROM bookings WHERE tenant_id=? AND lead_id=? AND checkin>=CURDATE()'); $q->execute([$tenant,$leadId]);
    return (int)$q->fetchColumn()===0;
}
function ai_recent_contact(int $tenant,int $lead,int $exceptDelivery=0): bool {
    $q=db()->prepare("SELECT COUNT(*) FROM deliveries d JOIN campaigns c ON c.tenant_id=d.tenant_id AND c.id=d.campaign_id
      WHERE d.tenant_id=? AND d.lead_id=? AND d.id<>? AND (
        (d.status IN ('sent','submitted','processing') AND d.last_attempt_at>=DATE_SUB(NOW(),INTERVAL 3 DAY))
        OR (d.status='queued' AND c.status IN ('queued','processing') AND (c.scheduled_at IS NULL OR c.scheduled_at<=NOW()) AND (?=0 OR d.id<?))
      )");
    $q->execute([$tenant,$lead,$exceptDelivery,$exceptDelivery,$exceptDelivery]); return (int)$q->fetchColumn()>0;
}
function run_ai_engagements(int $limit=100): int {
    $pdo=db();
    $rows=$pdo->query("SELECT e.id,e.tenant_id,e.plan_id,e.lead_id FROM ai_enrollments e
      JOIN ai_plans p ON p.tenant_id=e.tenant_id AND p.id=e.plan_id AND p.status IN ('active','completed')
      WHERE e.status IN ('active','completed') AND EXISTS (
        SELECT 1 FROM tracking_events t JOIN ai_flow_steps s ON s.tenant_id=t.tenant_id
        AND (s.campaign_id=t.campaign_id OR s.variant_campaign_id=t.campaign_id)
        WHERE t.tenant_id=e.tenant_id AND t.lead_id=e.lead_id AND s.plan_id=e.plan_id AND t.event_type='campaign_click'
      ) ORDER BY e.id LIMIT ".max(1,min(500,$limit)))->fetchAll();
    $count=0;
    foreach($rows as $row) {
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare("UPDATE ai_enrollments SET status='handoff' WHERE tenant_id=? AND id=? AND status IN ('active','completed')");
            $q->execute([$row['tenant_id'],$row['id']]);
            if($q->rowCount()) {
                $pdo->prepare("INSERT IGNORE INTO ai_tasks(tenant_id,plan_id,lead_id,enrollment_id,reason) VALUES(?,?,?,?,'Clique na oferta; avaliar atendimento comercial.')")
                    ->execute([$row['tenant_id'],$row['plan_id'],$row['lead_id'],$row['id']]); $count++;
            }
            $pdo->commit();
        } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    return $count;
}
function run_ai_flows(int $limit=25): array {
    $result=['queued'=>0,'finished'=>0,'skipped'=>0,'handoffs'=>0];
    if(!campaign_delivery_enabled()) return $result;
    $result['handoffs']=run_ai_engagements();
    $pdo=db(); $rows=$pdo->query("SELECT e.* FROM ai_enrollments e JOIN ai_plans p ON p.id=e.plan_id AND p.tenant_id=e.tenant_id
      WHERE e.status='active' AND p.status='active' AND e.due_at<=NOW() ORDER BY e.due_at,e.id LIMIT ".max(1,min(100,$limit)))->fetchAll();
    foreach($rows as $row) {
        $tenant=(int)$row['tenant_id']; $plan=(int)$row['plan_id']; $lead=(int)$row['lead_id']; $enrollment=(int)$row['id']; $step=(int)$row['next_step'];
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare("SELECT id FROM ai_enrollments WHERE tenant_id=? AND id=? AND status='active' AND due_at<=NOW() FOR UPDATE"); $q->execute([$tenant,$enrollment]);
            if(!$q->fetchColumn()) { $pdo->rollBack(); continue; }
            $q=$pdo->prepare('SELECT s.*,d.status delivery_status,d.last_attempt_at FROM ai_flow_steps s LEFT JOIN ai_dispatches x ON x.enrollment_id=? AND x.step_no=s.step_no LEFT JOIN deliveries d ON d.id=x.delivery_id AND d.tenant_id=s.tenant_id WHERE s.tenant_id=? AND s.plan_id=? AND s.step_no=?');
            $q->execute([$enrollment,$tenant,$plan,$step]); $current=$q->fetch();
            if(!$current) {
                $pdo->prepare("UPDATE ai_enrollments SET status='completed' WHERE tenant_id=? AND id=?")->execute([$tenant,$enrollment]); $result['finished']++;
            } elseif($current['delivery_status']!==null) {
                if(in_array($current['delivery_status'],['sent','submitted'],true)) {
                    $q=$pdo->prepare('SELECT delay_days FROM ai_flow_steps WHERE tenant_id=? AND plan_id=? AND step_no=?'); $q->execute([$tenant,$plan,$step+1]); $delay=$q->fetchColumn();
                    if($delay===false) { $pdo->prepare("UPDATE ai_enrollments SET status='completed' WHERE tenant_id=? AND id=?")->execute([$tenant,$enrollment]); $result['finished']++; }
                    else $pdo->prepare('UPDATE ai_enrollments SET next_step=next_step+1,due_at=DATE_ADD(COALESCE(?,NOW()),INTERVAL ? DAY) WHERE tenant_id=? AND id=?')->execute([$current['last_attempt_at'],(int)$delay,$tenant,$enrollment]);
                } elseif(!in_array($current['delivery_status'],['queued','processing'],true)) {
                    $pdo->prepare("UPDATE ai_enrollments SET status='review' WHERE tenant_id=? AND id=?")->execute([$tenant,$enrollment]);
                } else $pdo->prepare('UPDATE ai_enrollments SET due_at=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE tenant_id=? AND id=?')->execute([$tenant,$enrollment]);
            } elseif(!ai_delivery_eligible($tenant,$plan,$lead,$current['channel'])) {
                $pdo->prepare("UPDATE ai_enrollments SET status='skipped' WHERE tenant_id=? AND id=?")->execute([$tenant,$enrollment]); $result['skipped']++;
            } elseif(ai_recent_contact($tenant,$lead)) {
                $pdo->prepare('UPDATE ai_enrollments SET due_at=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE tenant_id=? AND id=?')->execute([$tenant,$enrollment]);
            } else {
                $campaignId=(int)$current['campaign_id'];
                if(!empty($current['variant_campaign_id']) && hexdec(substr(hash('sha256',$plan.':'.$lead),0,2))<128) $campaignId=(int)$current['variant_campaign_id'];
                $pdo->prepare("INSERT INTO deliveries(tenant_id,campaign_id,lead_id,status) VALUES(?,?,?,'queued')")->execute([$tenant,$campaignId,$lead]); $delivery=(int)$pdo->lastInsertId();
                $pdo->prepare('INSERT INTO ai_dispatches(enrollment_id,step_no,delivery_id) VALUES(?,?,?)')->execute([$enrollment,$step,$delivery]);
                $pdo->prepare("UPDATE campaigns SET status='queued' WHERE tenant_id=? AND id=?")->execute([$tenant,$campaignId]);
                $pdo->prepare('UPDATE ai_enrollments SET due_at=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE tenant_id=? AND id=?')->execute([$tenant,$enrollment]); $result['queued']++;
            }
            $pdo->commit();
        } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    $pdo->exec("UPDATE ai_plans p SET p.status='completed' WHERE p.status='active'
        AND EXISTS (SELECT 1 FROM ai_enrollments e WHERE e.tenant_id=p.tenant_id AND e.plan_id=p.id)
        AND NOT EXISTS (SELECT 1 FROM ai_enrollments e WHERE e.tenant_id=p.tenant_id AND e.plan_id=p.id AND e.status IN ('active','review'))");
    return $result;
}

function ai_metrics(int $tenant,int $planId): array {
    $plan=ai_plan($tenant,$planId); $pdo=db();
    $q=$pdo->prepare("SELECT COUNT(*) total,COALESCE(SUM(included=1),0) included FROM ai_audience WHERE tenant_id=? AND plan_id=?");
    $q->execute([$tenant,$planId]); $aud=$q->fetch();
    $q=$pdo->prepare("SELECT d.status,COUNT(*) n FROM deliveries d JOIN ai_flow_steps s ON s.tenant_id=d.tenant_id AND (s.campaign_id=d.campaign_id OR s.variant_campaign_id=d.campaign_id) WHERE s.tenant_id=? AND s.plan_id=? GROUP BY d.status");
    $q->execute([$tenant,$planId]); $deliveries=[]; foreach($q->fetchAll() as $r) $deliveries[$r['status']]=(int)$r['n'];
    $q=$pdo->prepare("SELECT t.event_type,COUNT(*) total,COUNT(DISTINCT t.lead_id) leads FROM tracking_events t JOIN ai_flow_steps s ON s.tenant_id=t.tenant_id AND (s.campaign_id=t.campaign_id OR s.variant_campaign_id=t.campaign_id) WHERE s.tenant_id=? AND s.plan_id=? GROUP BY t.event_type");
    $q->execute([$tenant,$planId]); $events=[]; foreach($q->fetchAll() as $r) $events[$r['event_type']]=['total'=>(int)$r['total'],'unique_leads'=>(int)$r['leads']];
    $q=$pdo->prepare("SELECT COUNT(DISTINCT l.id) leads,COUNT(DISTINCT CASE WHEN b.id IS NOT NULL THEN l.id END) booked_leads,COUNT(DISTINCT b.id) bookings,COALESCE(SUM(b.amount),0) revenue
      FROM leads l JOIN ai_flow_steps s ON s.tenant_id=l.tenant_id AND (s.campaign_id=l.campaign_id OR s.variant_campaign_id=l.campaign_id)
      LEFT JOIN bookings b ON b.tenant_id=l.tenant_id AND b.lead_id=l.id WHERE s.tenant_id=? AND s.plan_id=?");
    $q->execute([$tenant,$planId]); $at=$q->fetch(); $revenue=(float)$at['revenue'];
    $cost=$plan['cost_cents']===null?null:(int)$plan['cost_cents']/100;
    $media=$plan['media_cents']===null?null:(int)$plan['media_cents']/100;
    $contribution=$plan['contribution_cents']===null?null:(int)$plan['contribution_cents']/100;
    $q=$pdo->prepare('SELECT campaign_id,variant_campaign_id FROM ai_flow_steps WHERE tenant_id=? AND plan_id=? AND step_no=1');
    $q->execute([$tenant,$planId]); $first=$q->fetch(); $variants=[];
    if($first) foreach(['A'=>$first['campaign_id'],'B'=>$first['variant_campaign_id']] as $label=>$campaignId) {
        if(!$campaignId) continue;
        $q=$pdo->prepare("SELECT COUNT(DISTINCT CASE WHEN status IN ('sent','submitted') THEN lead_id END) sent FROM deliveries WHERE tenant_id=? AND campaign_id=?");
        $q->execute([$tenant,$campaignId]); $sent=(int)$q->fetchColumn();
        $q=$pdo->prepare("SELECT COUNT(DISTINCT lead_id) FROM tracking_events WHERE tenant_id=? AND campaign_id=? AND event_type='campaign_click'");
        $q->execute([$tenant,$campaignId]); $clicked=(int)$q->fetchColumn();
        $q=$pdo->prepare("SELECT COUNT(DISTINCT l.id) leads,COUNT(DISTINCT b.id) bookings,COALESCE(SUM(b.amount),0) revenue FROM leads l LEFT JOIN bookings b ON b.tenant_id=l.tenant_id AND b.lead_id=l.id WHERE l.tenant_id=? AND l.campaign_id=?");
        $q->execute([$tenant,$campaignId]); $v=$q->fetch();
        $variants[$label]=['sent_or_submitted'=>$sent,'unique_clicks'=>$clicked,'click_rate'=>$sent>0?$clicked/$sent:null,
            'leads'=>(int)$v['leads'],'bookings'=>(int)$v['bookings'],'revenue'=>(float)$v['revenue']];
    }
    $views=$events['page_view']['total']??0; $captures=$events['lead_capture']['total']??0;
    return ['audience_selected'=>(int)$aud['included'],'audience_reviewed'=>(int)$aud['total'],'deliveries'=>$deliveries,'tracking'=>$events,'first_step_variants'=>$variants,
        'landing_conversion_rate'=>$views>0?$captures/$views:null,'lead_to_booking_rate'=>(int)$at['leads']>0?(int)$at['booked_leads']/(int)$at['leads']:null,
        'attributed_leads'=>(int)$at['leads'],'attributed_bookings'=>(int)$at['bookings'],'attributed_revenue'=>$revenue,
        'cost'=>$cost,'media_cost'=>$media,'contribution_before_marketing'=>$contribution,
        'cost_per_lead'=>$cost!==null && (int)$at['leads']>0?$cost/(int)$at['leads']:null,
        'cost_per_booking'=>$cost!==null && (int)$at['bookings']>0?$cost/(int)$at['bookings']:null,
        'roas'=>$media!==null && $media>0?$revenue/$media:null,
        'roi'=>$cost!==null && $cost>0 && $contribution!==null?($contribution-$cost)/$cost:null,
        'attribution_note'=>'Reservas vinculadas a leads capturados com o identificador de uma etapa. Cliques podem incluir verificadores automáticos.'];
}
function ai_request_analysis(int $tenant,int $id): void {
    $plan=ai_plan($tenant,$id);
    if(!in_array($plan['status'],['approved','active','paused','completed'],true)) throw new RuntimeException('Aprove a campanha antes de analisar.');
    $metrics=ai_metrics($tenant,$id); $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("SELECT status FROM ai_jobs WHERE tenant_id=? AND plan_id=? AND kind='analysis' FOR UPDATE"); $q->execute([$tenant,$id]);
        $status=$q->fetchColumn(); if(in_array($status,['queued','processing'],true)) throw new RuntimeException('Uma análise já está em processamento.');
        $pdo->prepare('INSERT INTO ai_insights(tenant_id,plan_id,metrics_json) VALUES(?,?,?)')->execute([$tenant,$id,ai_json($metrics)]);
        $pdo->prepare("INSERT INTO ai_jobs(tenant_id,plan_id,kind) VALUES(?,?,'analysis') ON DUPLICATE KEY UPDATE status='queued',claimed_at=NULL,completed_at=NULL,last_error=NULL")->execute([$tenant,$id]);
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ai_set_costs(int $tenant,int $id,array $input): void {
    ai_plan($tenant,$id); $values=[];
    foreach(['cost','media','contribution'] as $field) {
        $raw=trim((string)($input[$field]??''));
        if($raw==='') { $values[]=null; continue; }
        if(!preg_match('/^-?\d{1,8}(?:\.\d{1,2})?$/D',$raw) || ($field!=='contribution' && (float)$raw<0))
            throw new RuntimeException('Informe valores em reais com ponto decimal.');
        $values[]=(int)round((float)$raw*100);
    }
    if($values[0]!==null && $values[1]!==null && $values[1]>$values[0]) throw new RuntimeException('O custo de mídia integra o custo total.');
    db()->prepare('UPDATE ai_plans SET cost_cents=?,media_cents=?,contribution_cents=? WHERE tenant_id=? AND id=?')->execute([...$values,$tenant,$id]);
}
function ai_pause(int $tenant,int $id): void {
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("UPDATE ai_plans SET status='paused' WHERE tenant_id=? AND id=? AND status='active'"); $q->execute([$tenant,$id]);
        if($q->rowCount()!==1) throw new RuntimeException('Campanha não está ativa.');
        $pdo->prepare("UPDATE campaigns c JOIN ai_flow_steps s ON s.tenant_id=c.tenant_id AND (s.campaign_id=c.id OR s.variant_campaign_id=c.id) SET c.status='draft' WHERE s.tenant_id=? AND s.plan_id=? AND c.status IN ('queued','processing')")->execute([$tenant,$id]);
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function run_ai_proactive(int $limit=1): array {
    $pdo=db(); $result=['created'=>0];
    $q=$pdo->query("SELECT tenant_id FROM settings WHERE setting_key='ai_proactive' AND setting_value='1' ORDER BY tenant_id LIMIT 100");
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $tid) {
        $tenant=(int)$tid; $min=max(0,min(100,(int)setting_get($tenant,'ai_min_score','65')));
        $q=$pdo->prepare("SELECT COUNT(*) FROM ai_plans WHERE tenant_id=? AND origin='proactive' AND created_at>=CURDATE()"); $q->execute([$tenant]);
        if((int)$q->fetchColumn()>0) continue;
        $q=$pdo->prepare("SELECT * FROM opportunities WHERE tenant_id=? AND status='suggested' AND score>=? AND event_date>=CURDATE() AND campaign_start<=DATE_ADD(CURDATE(),INTERVAL 7 DAY) ORDER BY score DESC,campaign_start ASC LIMIT 100");
        $q->execute([$tenant,$min]);
        foreach($q->fetchAll() as $o) {
            if(brazil_state_code((string)$o['state'])===null || trim((string)$o['city_name'])==='') continue;
            $key=hash('sha256',ai_json(['proactive',$o['event_name'],$o['event_date'],$o['city_name'],$o['state']]));
            $check=$pdo->prepare('SELECT id FROM ai_plans WHERE tenant_id=? AND request_key=?'); $check->execute([$tenant,$key]); if($check->fetchColumn()) continue;
            $cities=ai_cities($o['city_name'].' / '.$o['state']);
            $id=ai_create_plan($tenant,'Oportunidade do radar: '.$o['event_name'].' em '.$o['event_date'].'. '.$o['rationale'],$cities,(int)$o['id'],$key);
            $pdo->prepare("UPDATE ai_plans SET origin='proactive' WHERE tenant_id=? AND id=?")->execute([$tenant,$id]);
            $result['created']++; break;
        }
        if($result['created']>=max(1,$limit)) break;
    }
    return $result;
}
function run_ai_automatic_insights(): array {
    $pdo=db(); $result=['snapshots'=>0,'analysis_queued'=>0];
    $q=$pdo->query("SELECT p.id,p.tenant_id FROM ai_plans p
      WHERE p.status IN ('active','paused','completed') AND EXISTS (
        SELECT 1 FROM ai_flow_steps s JOIN deliveries d ON d.tenant_id=s.tenant_id AND (d.campaign_id=s.campaign_id OR d.campaign_id=s.variant_campaign_id)
        WHERE s.tenant_id=p.tenant_id AND s.plan_id=p.id AND d.status IN ('sent','submitted')
      ) AND NOT EXISTS (SELECT 1 FROM ai_insights i WHERE i.tenant_id=p.tenant_id AND i.plan_id=p.id AND i.created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY))
      ORDER BY p.id LIMIT 1");
    $plan=$q->fetch(); if(!$plan) return $result;
    $tenant=(int)$plan['tenant_id']; $id=(int)$plan['id'];
    $auto=setting_get($tenant,'ai_auto_analysis')==='1';
    $q=$pdo->prepare("SELECT status FROM ai_jobs WHERE tenant_id=? AND plan_id=? AND kind='analysis'"); $q->execute([$tenant,$id]); $job=$q->fetchColumn();
    $q=$pdo->prepare("SELECT COUNT(*) FROM ai_insights WHERE tenant_id=? AND plan_id=? AND analysis_json IS NOT NULL AND created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)");
    $q->execute([$tenant,$id]); $recent=(int)$q->fetchColumn()>0;
    if($auto && !$recent && !in_array($job,['queued','processing','failed'],true)) {
        ai_request_analysis($tenant,$id); $result['analysis_queued']=1;
    } else {
        $pdo->prepare('INSERT INTO ai_insights(tenant_id,plan_id,metrics_json) VALUES(?,?,?)')->execute([$tenant,$id,ai_json(ai_metrics($tenant,$id))]);
    }
    $result['snapshots']=1; return $result;
}
