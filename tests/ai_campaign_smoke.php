<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/ai_actions.php';
function ai_check(bool $ok,string $message): void { if(!$ok) throw new RuntimeException($message); }
$pdo=db(); $tenants=[]; $oldDelivery=envv('CAMPAIGN_DELIVERY_ENABLED');
if(!preg_match('/(?:_ci|_qa_[a-f0-9]+)$/',(string)$pdo->query('SELECT DATABASE()')->fetchColumn()))
    throw new RuntimeException('Execute somente em banco isolado de QA ou CI.');
$content=['name'=>'Inverno QA','objective'=>'Reservas','strategy'=>'Público regional','offer'=>'Consultar disponibilidade',
    'subject'=>'Estadia no inverno','email'=>'Conheça o hotel.','subject_alt'=>'Seu inverno','email_alt'=>'Planeje sua estadia.','follow_subject'=>'Sua consulta','follow_email'=>'Podemos ajudar?',
    'whatsapp_copy'=>'Consulte o hotel.','landing_headline'=>'Estadia de inverno','landing_body'=>'Consulte as condições.',
    'landing_cta'=>'Consultar','art_prompt'=>'Paisagem de inverno abstrata','art_title'=>'Inverno','art_subtitle'=>'Hotel QA'];
$transport=static function(string $provider,array $payload) use($content): array {
    if($provider==='image') return ['data'=>[['b64_json'=>'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aXioAAAAASUVORK5CYII=']]];
    $schema=$provider==='openai'?$payload['response_format']['json_schema']['schema']:$payload['format'];
    $data=isset($schema['properties']['observations'])?['observations'=>'Dados observados','hypotheses'=>'Hipótese',
        'recommendations'=>'Revisar','limitations'=>'Amostra limitada']:$content;
    $json=json_encode($data,JSON_UNESCAPED_UNICODE);
    return $provider==='openai'?['choices'=>[['finish_reason'=>'stop','message'=>['content'=>$json]]],'usage'=>['prompt_tokens'=>10,'completion_tokens'=>20]]:
        ['done'=>true,'message'=>['content'=>$json],'prompt_eval_count'=>10,'eval_count'=>20];
};
try {
    foreach(['a','b'] as $letter) {
        $pdo->prepare('INSERT INTO tenants(name,slug) VALUES(?,?)')->execute(['AI QA','ai-qa-'.$letter.'-'.bin2hex(random_bytes(5))]);
        $tenants[]=(int)$pdo->lastInsertId();
    }
    [$a,$b]=$tenants;
    $q=$pdo->prepare("INSERT INTO hotels(tenant_id,name,city,state) VALUES(?,'Hotel QA','Passa Quatro','MG')");
    $q->execute([$a]); $hotel=(int)$pdo->lastInsertId(); $q->execute([$b]);
    foreach([$a,$b] as $tenant) {
        setting_put($tenant,'openai_api_key',secret_encrypt('qa-fake-key'));
        foreach(['ai_monthly_cents'=>'1000','ai_monthly_calls'=>'20','ai_text_estimate_cents'=>'25',
            'ai_image_estimate_cents'=>'200','ai_art_mode'=>'template','ai_ollama_model'=>'local-test'] as $k=>$v) setting_put($tenant,$k,$v);
    }
    $insert=$pdo->prepare("INSERT INTO leads(tenant_id,hotel_id,name,email,phone,origin_city,source,stage,marketing_consent_at,unsubscribe_token,notes) VALUES(?,?,?,?,?,?,'qa',?,?,?,?)");
    foreach([['one','Campinas / SP','qualified',true],['two','Campinas / SP','proposal',true],
        ['other','São Paulo / SP','qualified',true],['cold','Campinas / SP','new',true],['optout','Campinas / SP','qualified',false]] as [$name,$city,$stage,$consent]) {
        $insert->execute([$a,$hotel,$name,$name.'-'.bin2hex(random_bytes(3)).'@example.test','551199999'.str_pad((string)count($ids??[]),4,'0',STR_PAD_LEFT),$city,$stage,$consent?date('Y-m-d H:i:s'):null,bin2hex(random_bytes(32)),$name==='cold'?'':'festival de inverno']);
        $ids[$name]=(int)$pdo->lastInsertId();
    }
    $plan=ai_create_plan($a,'Festival de inverno para Campinas',ai_cities('Campinas / SP'));
    ai_check(ai_create_plan($a,'Festival de inverno para Campinas',ai_cities('Campinas / SP'))===$plan,'Deduplicação de pedidos');
    ai_check(run_ai_jobs(1,$transport,$transport,$a)['completed']===1,'Conteúdo OpenAI');
    ai_check(run_ai_jobs(1,$transport,$transport,$a)['completed']===1,'Arte da marca');
    $p=ai_plan($a,$plan); ai_check($p['status']==='review' && (int)$p['asset_id']>0,'Revisão com arte');
    $q=$pdo->prepare('SELECT lead_id FROM ai_audience WHERE tenant_id=? AND plan_id=? ORDER BY lead_id'); $q->execute([$a,$plan]);
    $selected=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    ai_check($selected===[$ids['one'],$ids['two']],'Filtro geográfico, consentimento e interesse registrado');
    $denied=false; try { ai_plan($b,$plan); } catch(RuntimeException) { $denied=true; } ai_check($denied,'Isolamento do plano');
    setting_put($a,'ai_text_provider','ollama');
    ai_check(ai_validate_content(ai_provider_text($a,$plan,'Teste',ai_schema(),$transport))===$content,'Ollama estruturado');
    if(envv('OLLAMA_ALLOW_LOOPBACK')==='1') {
        $ollama=ai_validate_content(ai_provider_text($a,$plan,'Teste HTTP local',ai_schema()));
        ai_check($ollama['name']==='Texto de teste name','Ollama via HTTP local');
    }
    setting_put($a,'ai_text_provider','openai');
    ai_check(strlen(ai_provider_image($a,$plan,'Arte de teste',$transport))>0,'Imagem OpenAI simulada');
    $failed=false; try { ai_provider_text($a,$plan,'Teste',ai_schema(),static fn()=>['choices'=>[]]); } catch(RuntimeException) { $failed=true; }
    ai_check($failed,'Resposta inválida rejeitada');
    setting_put($a,'ai_monthly_calls','1'); $limited=false;
    try { ai_provider_text($a,$plan,'Teste',ai_schema(),$transport); } catch(RuntimeException) { $limited=true; }
    ai_check($limited,'Limite mensal aplicado'); setting_put($a,'ai_monthly_calls','20');
    ai_check((int)$pdo->query("SELECT COUNT(*) FROM ai_assets WHERE parent_id=".(int)$p['asset_id'])->fetchColumn()===2,'Formatos de arte');
    ai_request_refinement($a,$plan,'Tom mais direto');
    ai_check(run_ai_jobs(1,$transport,$transport,$a)['completed']===1 && ai_plan($a,$plan)['status']==='review','Revisão pelo agente');
    ai_approve($a,$plan,1,date('Y-m-d\TH:i'),[],true);
    $q=$pdo->prepare('SELECT variant_campaign_id FROM ai_flow_steps WHERE tenant_id=? AND plan_id=? AND step_no=1'); $q->execute([$a,$plan]);
    ai_check((int)$q->fetchColumn()>0,'Variante A/B criada');
    ai_check(ai_plan($a,$plan)['status']==='approved','Aprovação');
    setting_put($a,'mail_from',secret_encrypt('reservas@example.test')); setting_put($a,'smtp_host',secret_encrypt('127.0.0.1'));
    setting_put($a,'smtp_port',secret_encrypt(envv('PUBLISTATION_SMTP_PORT','8083'))); setting_put($a,'smtp_encryption',secret_encrypt('none'));
    putenv('CAMPAIGN_DELIVERY_ENABLED=1');
    ai_activate($a,$plan);
    ai_check(run_ai_flows()['queued']===2,'Fluxo enfileirado');
    $pdo->prepare('UPDATE leads SET unsubscribed_at=NOW() WHERE tenant_id=? AND id=?')->execute([$a,$ids['two']]);
    $sent=run_campaign_worker(20); ai_check($sent['sent']===1 && $sent['skipped']===1 && $sent['failed']===0,'Consentimento revalidado no envio SMTP local');
    [$mime,$body]=campaign_multipart('Texto',campaign_email_html('<script>','https://example.test','https://example.test/optout'));
    ai_check(str_starts_with($mime,'multipart/alternative') && str_contains($body,'Content-Type: text/html'),'E-mail multipart');
    $q=$pdo->prepare("SELECT COUNT(*) FROM deliveries d JOIN ai_flow_steps s ON s.tenant_id=d.tenant_id AND (s.campaign_id=d.campaign_id OR s.variant_campaign_id=d.campaign_id) WHERE s.tenant_id=? AND s.plan_id=? AND d.status='sent'");
    $q->execute([$a,$plan]); ai_check((int)$q->fetchColumn()===1,'Entrega atribuída ao fluxo');
    $q=$pdo->prepare("SELECT campaign_id FROM deliveries WHERE tenant_id=? AND lead_id=? AND status='sent'"); $q->execute([$a,$ids['one']]); $campaignId=(int)$q->fetchColumn();
    track_event($a,'qa','campaign_click',$ids['one'],$campaignId);
    ai_check(run_ai_engagements()===1,'Clique encaminha para atendimento');
    ai_set_costs($a,$plan,['cost'=>'100.00','media'=>'40.00','contribution'=>'150.00']);
    $metrics=ai_metrics($a,$plan); ai_check($metrics['roi']===0.5 && $metrics['cost']===100,'Métricas financeiras');
    ai_request_analysis($a,$plan); ai_check(run_ai_jobs(1,$transport,$transport,$a)['completed']===1,'Análise estruturada');
    ai_pause($a,$plan); ai_check(ai_plan($a,$plan)['status']==='paused','Pausa');
    echo "PASS IA multitenant, provedores simulados, arte, público, fluxo SMTP local, consentimento, custos e análise".PHP_EOL;
} finally {
    putenv('CAMPAIGN_DELIVERY_ENABLED='.$oldDelivery);
    foreach($tenants as $tenant) $pdo->prepare('DELETE FROM tenants WHERE id=?')->execute([$tenant]);
}
