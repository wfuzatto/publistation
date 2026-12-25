<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
require __DIR__.'/app/opportunity.php';
require __DIR__.'/app/campaigns.php';
require __DIR__.'/app/landing_ai.php';
header('Referrer-Policy: same-origin');

if(isset($_GET['health'])) {
    header('Content-Type: application/json; charset=utf-8');
    try { $health=db(); echo json_encode(['ok'=>true,'app'=>'PubliStation','schema'=>(int)$health->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn()],JSON_UNESCAPED_SLASHES); }
    catch(Throwable) { http_response_code(503); echo '{"ok":false,"error":"database_unavailable"}'; }
    exit;
}
$page=(string)($_GET['page']??'dashboard'); $error=''; $notice='';
try {
    $pdo=db();
    if(isset($_GET['privacy'])) {
        $workspace=trim((string)$_GET['privacy']); $q=$pdo->prepare('SELECT t.id,t.name,h.name hotel_name FROM tenants t JOIN hotels h ON h.tenant_id=t.id WHERE t.slug=? LIMIT 1'); $q->execute([$workspace]); $privacyTenant=$q->fetch();
        if(!$privacyTenant) { http_response_code(404); echo 'Aviso não encontrado.'; exit; }
        $customPrivacy=secret_decrypt(setting_get((int)$privacyTenant['id'],'privacy_url')); if($customPrivacy!==''&&filter_var($customPrivacy,FILTER_VALIDATE_URL)&&preg_match('/^https?:\/\//i',$customPrivacy)) redirect($customPrivacy);
        $privacyContact=secret_decrypt(setting_get((int)$privacyTenant['id'],'privacy_contact_email'));
        ?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Aviso de privacidade · <?=h($privacyTenant['name'])?></title><link rel="icon" href="data:,"><link rel="stylesheet" href="assets/app.css"></head><body class="public-page"><main class="capture-card" style="max-width:760px;margin:8vh auto"><div class="capture-top"><span class="eyebrow">PRIVACIDADE</span><h1><?=h($privacyTenant['name'])?></h1><p>Este aviso explica o tratamento de dados usado neste formulário de contato.</p></div><h2>Dados e finalidades</h2><p>O hotel <?=h($privacyTenant['hotel_name'])?> recebe seu nome e o meio de contato informado para responder ao pedido enviado. Se informada, a cidade de origem pode ajudar a avaliar a oferta e organizar o atendimento. A origem da visita, os parâmetros UTM e os cliques em links individuais de campanhas podem ser registrados para medir visitas, conversões e reservas atribuídas.</p><p>O envio de ofertas por e-mail ou WhatsApp é opcional e depende da caixa específica de autorização. Esse consentimento pode ser cancelado a qualquer momento. O pedido de resposta ao hotel continua separado.</p><h2>Contato e direitos</h2><p>Para consultar ou solicitar correção, exclusão ou interrupção de comunicações, fale com o hotel pelos canais publicados por ele.<?= $privacyContact!==''&&valid_email_address($privacyContact)?' O endereço de contato informado é <a href="mailto:'.h($privacyContact).'">'.h($privacyContact).'</a>.':'' ?></p><p class="fine">Este aviso padrão é informativo e não substitui a política de privacidade própria do hotel. A equipe do hotel deve revisar e configurar o endereço completo do seu aviso em Configurações.</p><a class="button outline" href="/">Voltar ao formulário</a></main></body></html><?php exit;
    }
    if(isset($_GET['unsubscribe'])) {
        $token=(string)$_GET['unsubscribe']; $q=$pdo->prepare('SELECT id,tenant_id,landing_slug FROM leads WHERE unsubscribe_token=? LIMIT 1'); $q->execute([$token]); $optout=$q->fetch();
        if($optout && $_SERVER['REQUEST_METHOD']==='POST') {
            if(!isset($_POST['List-Unsubscribe']) || $_POST['List-Unsubscribe']!=='One-Click') verify_csrf();
            $q=$pdo->prepare('UPDATE leads SET unsubscribed_at=COALESCE(unsubscribed_at,NOW()) WHERE id=? AND tenant_id=?'); $q->execute([$optout['id'],$optout['tenant_id']]);
            $q=$pdo->prepare("INSERT INTO activity_log(tenant_id,entity_type,entity_id,action,details) VALUES(?, 'lead', ?, 'unsubscribed', '{}')"); $q->execute([$optout['tenant_id'],$optout['id']]);
        }
        ?><!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Preferências de comunicação · PubliStation</title><link rel="stylesheet" href="assets/app.css"><body class="public-page"><main class="capture-card" style="max-width:520px;margin:12vh auto"><div class="capture-top"><span class="eyebrow">PREFERÊNCIAS DE CONTATO</span><h2><?=(!$optout)?'Link inválido':($_SERVER['REQUEST_METHOD']==='POST'?'Inscrição removida':'Quer parar de receber campanhas?')?></h2><p><?=(!$optout)?'Este link não corresponde a um contato.':($_SERVER['REQUEST_METHOD']==='POST'?'Seu contato foi removido das próximas campanhas de marketing.':'Você pode cancelar sua inscrição nas campanhas deste hotel. Seu pedido de reserva continua separado.')?></p></div><?php if($optout && $_SERVER['REQUEST_METHOD']!=='POST'): ?><form method="post"><input type="hidden" name="_csrf" value="<?=h(csrf_token())?>"><button class="button primary full">Cancelar inscrição</button></form><?php endif; ?></main></body></html><?php exit;
    }
    if(isset($_GET['campaign_link'])) {
        $token=(string)$_GET['campaign_link']; $reference=campaign_tracking_reference($token);
        if(!$reference) { http_response_code(404); echo 'Oferta não encontrada.'; exit; }
        track_event((int)$reference['tenant_id'],(string)$reference['landing_slug'],'campaign_click',(int)$reference['lead_id'],(int)$reference['campaign_id']);
        $query=http_build_query(['landing'=>$reference['tenant_slug'].'/'.$reference['landing_slug'],'utm_source'=>'publistation','utm_medium'=>$reference['channel'],'utm_campaign'=>'campaign_'.$reference['campaign_id'],'ref'=>$token],'','&',PHP_QUERY_RFC3986);
        redirect('?'.$query);
    }
    $landingRoute=trim((string)($_GET['landing']??$_POST['landing']??''),'/');
    if ($landingRoute!=='') {
        [$tenantSlug,$landingSlug]=array_pad(explode('/',$landingRoute,2),2,'');
        $q=$pdo->prepare('SELECT p.*,t.name tenant_name,t.slug tenant_slug,h.id hotel_id FROM landing_pages p JOIN tenants t ON t.id=p.tenant_id JOIN hotels h ON h.tenant_id=t.id WHERE p.slug=? AND t.slug=? AND p.active=1 LIMIT 1'); $q->execute([$landingSlug,$tenantSlug]); $landing=$q->fetch();
        if(!$landing) { http_response_code(404); echo 'Página não encontrada.'; exit; }
        $trackingToken=(string)($_GET['ref']??$_POST['ref']??''); $reference=campaign_tracking_reference($trackingToken);
        $campaignId=$reference && (int)$reference['tenant_id']===(int)$landing['tenant_id'] && (int)$reference['landing_id']===(int)$landing['id'] ? (int)$reference['campaign_id'] : null;
        if(!$campaignId) $trackingToken='';
        if($_SERVER['REQUEST_METHOD']==='GET') track_event((int)$landing['tenant_id'],$landingSlug,'page_view',$campaignId?(int)$reference['lead_id']:null,$campaignId);
        if($_SERVER['REQUEST_METHOD']==='POST') {
            verify_csrf(); $name=trim((string)($_POST['name']??'')); $email=trim((string)($_POST['email']??'')); $phone=trim((string)($_POST['phone']??'')); $originCity=trim((string)($_POST['origin_city']??''));
            if(!empty($_POST['website'])) { $notice='Obrigado pelo contato.'; }
            elseif($name==='' || (!filter_var($email,FILTER_VALIDATE_EMAIL) && $phone==='') || mb_strlen($originCity)>120 || empty($_POST['consent'])) $error='Informe seu nome, contato válido, cidade com até 120 caracteres e autorize o retorno do hotel.';
            else { $token=bin2hex(random_bytes(32)); $q=$pdo->prepare("INSERT INTO leads(tenant_id,hotel_id,name,email,phone,origin_city,source,landing_slug,utm_source,utm_medium,utm_campaign,campaign_id,consent_at,marketing_consent_at,unsubscribe_token) VALUES(?,?,?,?,?,?,'landing',?,?,?,?,?,NOW(),IF(?,NOW(),NULL),?)"); $q->execute([$landing['tenant_id'],$landing['hotel_id'],$name,$email?:null,$phone?:null,$originCity?:null,$landing['slug'],substr((string)($_GET['utm_source']??$_POST['utm_source']??''),0,160),substr((string)($_GET['utm_medium']??$_POST['utm_medium']??''),0,160),substr((string)($_GET['utm_campaign']??$_POST['utm_campaign']??''),0,160),$campaignId,isset($_POST['marketing_consent'])?1:0,$token]); $leadId=(int)$pdo->lastInsertId(); track_event((int)$landing['tenant_id'],$landingSlug,'lead_capture',$leadId,$campaignId); $notice='Recebemos seu contato. A equipe do hotel retornará em breve.'; }
        }
        require __DIR__.'/app/public_landing.php'; exit;
    }
    $userCount=(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if($userCount===0) $page='setup';
    if($_SERVER['REQUEST_METHOD']==='POST') {
        verify_csrf(); $action=(string)($_POST['action']??'');
        if(($action==='setup'&&$userCount===0)||($action==='register_tenant'&&!current_user())) {
            $tenantName=trim((string)($_POST['tenant_name']??'')); $hotelName=trim((string)($_POST['hotel_name']??'')); $city=trim((string)($_POST['city']??'')); $state=strtoupper(trim((string)($_POST['state']??''))); $name=trim((string)($_POST['name']??'')); $email=strtolower(trim((string)($_POST['email']??''))); $password=(string)($_POST['password']??'');
            if($tenantName===''||mb_strlen($tenantName)>160||$hotelName===''||mb_strlen($hotelName)>160||$city===''||mb_strlen($city)>120||brazil_state_code($state)===null||$name===''||mb_strlen($name)>120||!filter_var($email,FILTER_VALIDATE_EMAIL)||mb_strlen($email)>190||strlen($password)<12) throw new RuntimeException('Preencha os campos. A senha deve ter pelo menos 12 caracteres.');
            $normalized=strtolower((string)iconv('UTF-8','ASCII//TRANSLIT',$tenantName)); $base=trim(preg_replace('/[^a-z0-9]+/','-',$normalized),'-') ?: 'hotel'; $slug=$base.'-'.substr(bin2hex(random_bytes(4)),0,6);
            $pdo->beginTransaction(); $q=$pdo->prepare('INSERT INTO tenants(name,slug) VALUES(?,?)'); $q->execute([$tenantName,$slug]); $tid=(int)$pdo->lastInsertId();
            $q=$pdo->prepare('INSERT INTO hotels(tenant_id,name,city,state) VALUES(?,?,?,?)'); $q->execute([$tid,$hotelName,$city,$state]); $hid=(int)$pdo->lastInsertId();
            $q=$pdo->prepare("INSERT INTO cities(tenant_id,hotel_id,name,state,distance_km,source) VALUES(?,?,?,?,0,'hotel')"); $q->execute([$tid,$hid,$city,$state]);
            $q=$pdo->prepare("INSERT INTO users(tenant_id,name,email,password_hash,role) VALUES(?,?,?,?, 'owner')"); $q->execute([$tid,$name,$email,password_hash($password,PASSWORD_DEFAULT)]); $uid=(int)$pdo->lastInsertId(); $pdo->commit();
            session_regenerate_id(true); $_SESSION['user']=['id'=>$uid,'tenant_id'=>$tid,'name'=>$name,'email'=>$email,'role'=>'owner','tenant_name'=>$tenantName,'tenant_slug'=>$slug]; flash('Espaço criado. Guarde o identificador do espaço: '.$slug); redirect('?page=dashboard');
        }
        if($action==='login') {
            $space=trim((string)($_POST['workspace']??'')); $email=strtolower(trim((string)($_POST['email']??''))); $q=$pdo->prepare('SELECT u.*,t.name tenant_name,t.slug tenant_slug FROM users u JOIN tenants t ON t.id=u.tenant_id WHERE t.slug=? AND u.email=? LIMIT 1'); $q->execute([$space,$email]); $u=$q->fetch();
            if(!$u || !password_verify((string)($_POST['password']??''),$u['password_hash'])) throw new RuntimeException('Espaço, e-mail ou senha inválidos.');
            session_regenerate_id(true); $_SESSION['user']=['id'=>(int)$u['id'],'tenant_id'=>(int)$u['tenant_id'],'name'=>$u['name'],'email'=>$u['email'],'role'=>$u['role'],'tenant_name'=>$u['tenant_name'],'tenant_slug'=>$u['tenant_slug'],'must_change_password'=>(int)$u['must_change_password']]; redirect((int)$u['must_change_password']===1?'?page=change_password':'?page=dashboard');
        }
        if($action==='logout') { session_destroy(); redirect('?page=login'); }
        if(!current_user()) throw new RuntimeException('Entre na sua conta para continuar.');
        if(!empty(current_user()['must_change_password']) && $action!=='change_password') throw new RuntimeException('Troque a senha inicial antes de continuar.');
        $tenant=tenant_id();
        if(!role_allows_action((string)current_user()['role'],$action)) throw new RuntimeException('Seu perfil não tem permissão para esta ação.');
        if(str_starts_with($action,'ai_') && $action!=='ai_copy') {
            require_once __DIR__.'/app/ai_actions.php';
            try {
                $planId=ai_handle_action($action,$tenant,(int)current_user()['id'],$_POST);
                activity('ai_plan',$planId,$action);
                flash('Solicitação registrada.');
            } catch(RuntimeException $e) {
                if($e instanceof PDOException) throw $e;
                flash($e->getMessage(),'error');
            }
            redirect('?page=ai'.(!empty($planId)?'&plan_id='.$planId:(!empty($_POST['plan_id'])?'&plan_id='.(int)$_POST['plan_id']:'')));
        }
        if($action==='save_radar_discovery' || $action==='request_radar_discovery') {
            $q=$pdo->prepare('SELECT enabled,max_cities FROM radar_discovery_settings WHERE tenant_id=?'); $q->execute([$tenant]); $config=$q->fetch()?:['enabled'=>0,'max_cities'=>10];
            $now=$action==='request_radar_discovery';
            $enabled=$now?(bool)$config['enabled']:isset($_POST['enabled']);
            $limit=$now?(int)$config['max_cities']:(int)($_POST['max_cities']??10);
            $jobs=configure_radar_discovery($tenant,$enabled,$limit,$now);
            activity('radar',0,$now?'discovery_requested':'discovery_configured',['jobs'=>$jobs,'enabled'=>$enabled]);
            flash($now?$jobs.' buscas agendadas para o processador.':'Configuração de buscas salva.'); redirect('?page=opportunities');
        }
        if($action==='add_radar_signal') {
            $id=add_manual_radar_signal($tenant,$_POST); activity('radar_signal',$id,'created');
            flash('Fonte adicionada para revisão.'); redirect('?page=opportunities');
        }
        if($action==='review_radar_signal') {
            $id=(int)($_POST['signal_id']??0); save_radar_signal_review($tenant,$id,$_POST);
            activity('radar_signal',$id,'reviewed',['status'=>$_POST['review_status']]);
            $q=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=? ORDER BY id LIMIT 1'); $q->execute([$tenant]);
            try { generate_opportunities($tenant,(int)$q->fetchColumn()); flash('Revisão salva e radar recalculado.'); }
            catch(Throwable) { flash('Revisão salva. Recalcule o radar para atualizar as sugestões.'); }
            redirect('?page=opportunities');
        }
        if($action==='save_automation') {
            configure_opportunity_automation($tenant,isset($_POST['automation_enabled']),(int)($_POST['max_cities']??50));
            activity('automation',0,'configured',['enabled'=>isset($_POST['automation_enabled']),'max_cities'=>(int)($_POST['max_cities']??50)]);
            flash('Agendamento do radar salvo.'); redirect('?page=opportunities');
        }
        if($action==='save_hotel') mark_opportunities_dirty($tenant,true);
        elseif(in_array($action,['add_city','discover_cities','verify_event','add_event','import_events','save_booking'],true)) mark_opportunities_dirty($tenant);
        if($action==='change_password') { $password=(string)($_POST['password']??'');$confirmation=(string)($_POST['password_confirmation']??'');if(strlen($password)<12||$password!==$confirmation)throw new RuntimeException('As senhas devem coincidir e ter pelo menos 12 caracteres.');$q=$pdo->prepare('UPDATE users SET password_hash=?,must_change_password=0 WHERE id=? AND tenant_id=?');$q->execute([password_hash($password,PASSWORD_DEFAULT),(int)current_user()['id'],$tenant]);$_SESSION['user']['must_change_password']=0;session_regenerate_id(true);flash('Senha atualizada.');redirect('?page=dashboard'); }
        if($action==='save_hotel') {
            $name=trim((string)($_POST['hotel_name']??''));$city=trim((string)($_POST['city']??''));$state=strtoupper(trim((string)($_POST['state']??'')));$lat=trim((string)($_POST['latitude']??''));$lon=trim((string)($_POST['longitude']??''));$radius=(int)($_POST['radius_km']??150);
            if($name===''||$city===''||brazil_state_code($state)===null||$radius<10||$radius>1000) throw new RuntimeException('Informe hotel, cidade, UF e raio entre 10 e 1.000 km.');
            $state=(string)brazil_state_code($state);
            if(($lat==='')!==($lon==='')||($lat!==''&&(!is_numeric($lat)||!is_numeric($lon)||(float)$lat < -90||(float)$lat > 90||(float)$lon < -180||(float)$lon > 180))) throw new RuntimeException('Latitude e longitude devem ser informadas juntas e dentro da faixa válida.');
            $q=$pdo->prepare('UPDATE hotels SET name=?,city=?,state=?,latitude=?,longitude=?,radius_km=? WHERE tenant_id=?');$q->execute([$name,$city,$state,$lat===''?null:(float)$lat,$lon===''?null:(float)$lon,$radius,$tenant]);$h=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=?');$h->execute([$tenant]);$hotelId=(int)$h->fetchColumn();$pdo->prepare("DELETE FROM cities WHERE tenant_id=? AND hotel_id=? AND source='hotel' AND (name<>? OR state<>?)")->execute([$tenant,$hotelId,$city,$state]);$base=$pdo->prepare("INSERT INTO cities(tenant_id,hotel_id,name,state,latitude,longitude,distance_km,source) VALUES(?,?,?,?,?,?,0,'hotel') ON DUPLICATE KEY UPDATE latitude=VALUES(latitude),longitude=VALUES(longitude),distance_km=0,source='hotel'");$base->execute([$tenant,$hotelId,$city,$state,$lat===''?null:(float)$lat,$lon===''?null:(float)$lon]);activity('hotel',0,'settings_changed',['city'=>$city,'state'=>$state,'radius_km'=>$radius]);flash('Dados do hotel e raio salvos.');redirect('?page=settings');
        }
        if($action==='add_city') {
            $q=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=?'); $q->execute([$tenant]); $hotel=(int)$q->fetchColumn();
            $q=$pdo->prepare("INSERT INTO cities(tenant_id,hotel_id,name,state,latitude,longitude,distance_km,population,source) VALUES(?,?,?,?,?,?,?,?, 'manual') ON DUPLICATE KEY UPDATE distance_km=VALUES(distance_km),population=VALUES(population)");
            $city=trim((string)($_POST['city']??''));$state=strtoupper(trim((string)($_POST['state']??'')));$lat=trim((string)($_POST['latitude']??''));$lon=trim((string)($_POST['longitude']??''));$population=trim((string)($_POST['population']??''));$distance=(float)($_POST['distance_km']??0);
            if($city===''||brazil_state_code($state)===null||$distance<0||$distance>1000||(($lat==='')!==($lon===''))||($lat!==''&&(!is_numeric($lat)||!is_numeric($lon)||(float)$lat < -90||(float)$lat > 90||(float)$lon < -180||(float)$lon > 180))) throw new RuntimeException('Confira cidade, UF, distância e coordenadas opcionais.');
            $q->execute([$tenant,$hotel,$city,$state,$lat===''?null:(float)$lat,$lon===''?null:(float)$lon,$distance,$population===''?null:max(0,(int)$population)]);activity('city',0,'added',['city'=>$city,'state'=>$state,'distance_km'=>$distance]);
            flash('Cidade adicionada à área de prospecção.'); redirect('?page=settings');
        }
        if($action==='discover_cities') { $q=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=?'); $q->execute([$tenant]); $count=discover_cities($tenant,(int)$q->fetchColumn()); flash($count.' municípios encontrados ou atualizados no cadastro local.'); redirect('?page=settings'); }
        if($action==='generate_opportunities') { $q=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=?'); $q->execute([$tenant]); $count=generate_opportunities($tenant,(int)$q->fetchColumn()); flash($count.' oportunidades recalculadas para os próximos 15 meses.'); redirect('?page=opportunities'); }
        if($action==='queue_holiday_search') { $q=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=?'); $q->execute([$tenant]); $hotel=(int)$q->fetchColumn(); $year=(int)($_POST['search_year']??date('Y')); $pending=enqueue_municipal_searches($tenant,$hotel,$year); activity('municipal_search',0,'queued',['year'=>$year,'pending'=>$pending]); flash($pending.' pesquisas municipais aguardam o próximo ciclo do cron. Os resultados entrarão como candidatos para revisão.'); redirect('?page=opportunities'); }
        if($action==='discover_holidays') { $cityName=trim((string)($_POST['city_name']??'')); $state=strtoupper(trim((string)($_POST['state']??''))); $year=max((int)date('Y'),min((int)date('Y')+2,(int)($_POST['year']??date('Y')))); if($cityName===''||brazil_state_code($state)===null)throw new RuntimeException('Selecione uma cidade e informe a UF com duas letras.');$apiKey=secret_decrypt(setting_get($tenant,'brave_api_key'));$candidates=search_municipal_holidays($apiKey,$cityName,$state,$year);$h=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=?');$h->execute([$tenant]);$hotel=(int)$h->fetchColumn();$added=0;foreach($candidates as $candidate){$check=$pdo->prepare('SELECT id FROM events WHERE tenant_id=? AND hotel_id=? AND city_name=? AND event_date=? AND source_url=?');$check->execute([$tenant,$hotel,$cityName,$candidate['date'],$candidate['url']]);if($check->fetchColumn())continue;$insert=$pdo->prepare("INSERT INTO events(tenant_id,hotel_id,city_name,state,event_date,name,category,source_url,verification,source_snippet,discovery_query) VALUES(?,?,?,?,?,?,'municipal',?,'needs_review',?,?)");$insert->execute([$tenant,$hotel,$cityName,$state,$candidate['date'],$candidate['name'],$candidate['url'],$candidate['snippet'],'feriados municipais '.$cityName.' '.$state.' '.$year]);$added++;}activity('city',0,'municipal_holiday_search',['city'=>$cityName,'year'=>$year,'candidates'=>$added]);flash($added.' datas candidatas encontradas. Revise as fontes oficiais antes de confirmar.');redirect('?page=opportunities'); }
        if($action==='verify_event') { $q=$pdo->prepare('UPDATE events SET verification=? WHERE id=? AND tenant_id=?'); $q->execute([$_POST['verification']==='verified'?'verified':'needs_review',(int)$_POST['event_id'],$tenant]); activity('event',(int)$_POST['event_id'],'verification_changed',['verification'=>$_POST['verification']]); flash('Revisão do evento atualizada. Recalcule o radar para aplicar a nova confiança.'); redirect('?page=opportunities'); }
        if($action==='add_event') { $q=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=?');$q->execute([$tenant]);$hotel=(int)$q->fetchColumn();$date=(string)($_POST['event_date']??'');$city=trim((string)($_POST['city_name']??''));$state=strtoupper(trim((string)($_POST['state']??'')));$name=trim((string)($_POST['event_name']??''));$category=(string)($_POST['category']??'');$source=trim((string)($_POST['source_url']??''));$dateObject=DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$dateObject||$dateObject->format('Y-m-d')!==$date||$city===''||$name===''||brazil_state_code($state)===null||!in_array($category,['municipal','hotel','national'],true))throw new RuntimeException('Confira nome, data, cidade, UF e tipo do evento.');if($source!==''&&(!filter_var($source,FILTER_VALIDATE_URL)||!preg_match('/^https?:\/\//i',$source)))throw new RuntimeException('A fonte deve ser uma URL HTTP ou HTTPS válida.');$q=$pdo->prepare('INSERT INTO events(tenant_id,hotel_id,city_name,state,event_date,name,category,source_url,verification) VALUES(?,?,?,?,?,?,?,?,?)');$q->execute([$tenant,$hotel,$city,$state,$date,$name,$category,$source?:null,empty($_POST['verified'])?'needs_review':'verified']);activity('event',(int)$pdo->lastInsertId(),'created',['category'=>$category,'verification'=>empty($_POST['verified'])?'needs_review':'verified']);flash('Evento salvo. Ele aparecerá após recalcular oportunidades.');redirect('?page=opportunities'); }
        if($action==='import_events') {
            if(empty($_FILES['event_file']['tmp_name'])||($_FILES['event_file']['size']??0)>2_000_000) throw new RuntimeException('Selecione um CSV de até 2 MB.');
            $q=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=?'); $q->execute([$tenant]); $hotel=(int)$q->fetchColumn(); $fh=fopen($_FILES['event_file']['tmp_name'],'r'); if(!$fh) throw new RuntimeException('Não foi possível ler o CSV.');
            $added=0; $seen=0; $q=$pdo->prepare("INSERT INTO events(tenant_id,hotel_id,event_date,city_name,state,name,category,source_url,verification) VALUES(?,?,?,?,?,?,?,?,'needs_review')");
            try { while(($row=fgetcsv($fh,2000,','))!==false) { if(++$seen>2000) throw new RuntimeException('O CSV pode conter no máximo 2.000 linhas.'); if(count($row)<5) continue;
                $date=trim((string)$row[0]); $city=trim((string)$row[1]); $state=strtoupper(trim((string)$row[2])); $name=trim((string)$row[3]); $category=trim((string)$row[4])?:'municipal'; $source=trim((string)($row[5]??''));
                $dateObject=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
                if(!$dateObject||$dateObject->format('Y-m-d')!==$date||$city===''||brazil_state_code($state)===null||$name===''||!in_array($category,['municipal','hotel','national'],true)) continue;
                if($source!==''&&(!filter_var($source,FILTER_VALIDATE_URL)||!preg_match('/^https?:\/\//i',$source))) continue;
                $q->execute([$tenant,$hotel,$date,$city,$state,mb_substr($name,0,180),$category,$source?:null]); $added++;
            } } finally { fclose($fh); }
            activity('event',0,'csv_imported',['rows'=>$added]); flash($added.' eventos válidos importados para revisão.'); redirect('?page=opportunities');
        }
        if($action==='save_lead') { $q=$pdo->prepare('SELECT id FROM hotels WHERE tenant_id=?'); $q->execute([$tenant]); $hid=(int)$q->fetchColumn(); $email=trim((string)($_POST['email']??'')); $phone=trim((string)($_POST['phone']??'')); if(trim((string)($_POST['name']??''))===''||mb_strlen(trim((string)$_POST['name']))>120||($email===''&&$phone==='')||($email!==''&&!valid_email_address($email))||mb_strlen($phone)>30) throw new RuntimeException('Informe um nome válido e um e-mail ou telefone válido.'); $token=bin2hex(random_bytes(32)); $consent=isset($_POST['consent'])?1:0; $q=$pdo->prepare('INSERT INTO leads(tenant_id,hotel_id,name,email,phone,origin_city,source,consent_at,marketing_consent_at,notes,unsubscribe_token) VALUES(?,?,?,?,?,?,?,IF(?,NOW(),NULL),IF(?,NOW(),NULL),?,?)'); $q->execute([$tenant,$hid,trim((string)$_POST['name']),$email?:null,$phone?:null,trim((string)($_POST['origin_city']??''))?:null,'manual',$consent,$consent,trim((string)($_POST['notes']??''))?:null,$token]); activity('lead',(int)$pdo->lastInsertId(),'created',['source'=>'manual']); flash('Lead cadastrado.'); redirect('?page=leads'); }
        if($action==='unsubscribe_lead') { $leadId=(int)($_POST['lead_id']??0); $q=$pdo->prepare('UPDATE leads SET unsubscribed_at=COALESCE(unsubscribed_at,NOW()) WHERE id=? AND tenant_id=?'); $q->execute([$leadId,$tenant]); if($q->rowCount()===0) { $check=$pdo->prepare('SELECT id FROM leads WHERE id=? AND tenant_id=? AND unsubscribed_at IS NOT NULL'); $check->execute([$leadId,$tenant]); if(!$check->fetchColumn()) throw new RuntimeException('Lead não encontrado neste espaço.'); } activity('lead',$leadId,'unsubscribed',['channel'=>'manual']); flash('Contato removido das próximas campanhas.'); redirect('?page=leads'); }
        if($action==='update_lead_origin') {
            $origin=trim((string)($_POST['origin_city']??''));
            if(mb_strlen($origin)>120) throw new RuntimeException('A cidade de origem deve ter até 120 caracteres.');
            $leadId=(int)($_POST['lead_id']??0);
            $q=$pdo->prepare('SELECT id FROM leads WHERE id=? AND tenant_id=?'); $q->execute([$leadId,$tenant]);
            if(!$q->fetchColumn()) throw new RuntimeException('Lead não encontrado neste espaço.');
            $q=$pdo->prepare('UPDATE leads SET origin_city=? WHERE id=? AND tenant_id=?'); $q->execute([$origin?:null,$leadId,$tenant]);
            activity('lead',$leadId,'origin_updated'); flash('Cidade de origem atualizada.'); redirect('?page=leads');
        }
        if($action==='update_lead') { $stage=(string)$_POST['stage']; if(!in_array($stage,['new','contacted','qualified','proposal','booked','lost'],true)) throw new RuntimeException('Etapa inválida.'); $q=$pdo->prepare('UPDATE leads SET stage=? WHERE id=? AND tenant_id=?'); $q->execute([$stage,(int)$_POST['lead_id'],$tenant]); activity('lead',(int)$_POST['lead_id'],'stage_changed',['stage'=>$stage]); flash('Etapa do lead atualizada.'); redirect('?page=leads'); }
        if($action==='save_booking') {
            $reference=trim((string)($_POST['reference_code']??'')); $amount=trim((string)($_POST['amount']??'')); $checkin=trim((string)($_POST['checkin']??'')); $checkout=trim((string)($_POST['checkout']??'')); $source=trim((string)($_POST['source']??'direct')); $lead=(int)($_POST['lead_id']??0);
            if($reference===''||mb_strlen($reference)>80||!is_numeric($amount)||(float)$amount<0||(float)$amount>99999999.99||mb_strlen($source)>100) throw new RuntimeException('Informe uma referência, valor entre 0 e 99.999.999,99 e origem com até 100 caracteres.');
            foreach(['check-in'=>$checkin,'check-out'=>$checkout] as $label=>$date) { if($date==='') continue; $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date); if(!$parsed||$parsed->format('Y-m-d')!==$date) throw new RuntimeException('A data de '.$label.' é inválida.'); }
            if($checkin!==''&&$checkout!==''&&$checkout<=$checkin) throw new RuntimeException('O check-out deve ser posterior ao check-in.');
            if($lead>0) { $check=$pdo->prepare('SELECT id FROM leads WHERE id=? AND tenant_id=?'); $check->execute([$lead,$tenant]); if(!$check->fetchColumn()) throw new RuntimeException('Lead não pertence a este espaço.'); }
            $q=$pdo->prepare('INSERT INTO bookings(tenant_id,lead_id,reference_code,amount,checkin,checkout,source) VALUES(?,?,?,?,?,?,?)'); $q->execute([$tenant,$lead?:null,$reference,(float)$amount,$checkin?:null,$checkout?:null,$source?:null]); $bookingId=(int)$pdo->lastInsertId();
            if($lead) { $s=$pdo->prepare("UPDATE leads SET stage='booked' WHERE id=? AND tenant_id=?"); $s->execute([$lead,$tenant]); }
            activity('booking',$bookingId,'created',['lead_id'=>$lead?:null,'amount'=>(float)$amount]); flash('Reserva registrada para atribuição.'); redirect('?page=funnel');
        }
        if($action==='save_landing') {
            $draft=validate_landing_draft($_POST);
            $q=$pdo->prepare('INSERT INTO landing_pages(tenant_id,title,slug,headline,body,offer) VALUES(?,?,?,?,?,?)');
            $q->execute([$tenant,$draft['title'],$draft['slug'],$draft['headline'],$draft['body'],$draft['offer']]);
            $pageId=(int)$pdo->lastInsertId(); activity('landing',$pageId,'published',['slug'=>$draft['slug']]);
            flash('Landing page publicada: /?landing='.current_user()['tenant_slug'].'/'.$draft['slug']); redirect('?page=landing');
        }
        if($action==='save_campaign') {
            $channel=(string)($_POST['channel']??''); if(!in_array($channel,['email','whatsapp'],true)) throw new RuntimeException('Canal inválido.');
            $name=trim((string)($_POST['name']??'')); $body=trim((string)($_POST['body']??''));
            if($name===''||mb_strlen($name)>160||$body==='') throw new RuntimeException('Informe nome e conteúdo válidos para a campanha.');
            $scheduled=trim((string)($_POST['scheduled_at']??''));
            if($scheduled!=='') {
                $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$scheduled);
                if(!$date||$date->format('Y-m-d\TH:i')!==$scheduled) throw new RuntimeException('Data de agendamento inválida.');
                $scheduled=$date->format('Y-m-d H:i:s');
            } else $scheduled=null;
            $components=parse_template_components((string)($_POST['template_components']??''));
            $landingId=(int)($_POST['landing_page_id']??0);
            if($landingId) { $check=$pdo->prepare('SELECT id FROM landing_pages WHERE id=? AND tenant_id=? AND active=1'); $check->execute([$landingId,$tenant]); if(!$check->fetchColumn()) throw new RuntimeException('Landing page não pertence a este espaço ou está inativa.'); }
            $opportunityId=(int)($_POST['opportunity_id']??0);
            $audience=$opportunityId?campaign_audience_for_opportunity($tenant,$opportunityId):null;
            $q=$pdo->prepare("INSERT INTO campaigns(tenant_id,name,channel,subject,body,template_name,template_language,template_components,scheduled_at,landing_page_id,audience_spec,status) VALUES(?,?,?,?,?,?,?,?,?,?,?,'draft')");
            $q->execute([$tenant,$name,$channel,trim((string)($_POST['subject']??''))?:null,$body,trim((string)($_POST['template_name']??''))?:null,trim((string)($_POST['template_language']??'pt_BR'))?:'pt_BR',$components?json_encode($components,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):null,$scheduled,$landingId?:null,$audience?json_encode($audience,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):null]);
            flash('Campanha salva como rascunho.'); redirect('?page=campaigns');
        }
        if($action==='send_campaign') { $result=queue_campaign($tenant,(int)$_POST['campaign_id']); flash($result['status']==='preview'?'Prévia registrada para '.$result['count'].' contatos consentidos. Nenhuma mensagem foi enviada.':$result['count'].' mensagens colocadas na fila. O worker de campanhas processa os envios via cron.'); redirect('?page=campaigns'); }
        if($action==='save_settings') { $privacyUrl=trim((string)($_POST['privacy_url']??'')); $privacyEmail=trim((string)($_POST['privacy_contact_email']??'')); $mailFrom=trim((string)($_POST['mail_from']??'')); if($privacyUrl!==''&&(!filter_var($privacyUrl,FILTER_VALIDATE_URL)||!preg_match('/^https?:\/\//i',$privacyUrl))) throw new RuntimeException('O aviso de privacidade deve usar uma URL HTTP ou HTTPS válida.'); if(($privacyEmail!==''&&!valid_email_address($privacyEmail))||($mailFrom!==''&&!valid_email_address($mailFrom))) throw new RuntimeException('Confira os endereços de e-mail configurados.'); foreach(['zapapi_token','openai_api_key','brave_api_key','mail_from','mail_from_name','smtp_host','smtp_port','smtp_username','smtp_password','smtp_encryption','privacy_url','privacy_contact_email'] as $key) { $val=trim((string)($_POST[$key]??'')); if($val!=='') setting_put($tenant,$key,secret_encrypt($val)); } setting_put($tenant,'ai_model',trim((string)($_POST['ai_model']??'gpt-4o-mini'))); activity('settings',0,'updated',['integrations'=>true]); flash('Configurações salvas. Chaves e dados do provedor são armazenados cifrados no banco.'); redirect('?page=settings'); }
        if($action==='create_team_user') { if(current_user()['role']!=='owner') throw new RuntimeException('Somente o proprietário pode gerenciar a equipe.'); $name=trim((string)$_POST['name']);$email=strtolower(trim((string)$_POST['email']));$password=(string)$_POST['password'];$role=(string)$_POST['role'];if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12||!in_array($role,['manager','marketer','sales','viewer'],true))throw new RuntimeException('Informe nome, e-mail válido, senha com 12 caracteres e perfil permitido.');$q=$pdo->prepare('INSERT INTO users(tenant_id,name,email,password_hash,role,must_change_password) VALUES(?,?,?,?,?,1)');$q->execute([$tenant,$name,$email,password_hash($password,PASSWORD_DEFAULT),$role]);activity('user',(int)$pdo->lastInsertId(),'created',['role'=>$role]);flash('Acesso criado. A nova pessoa terá de trocar a senha no primeiro login.');redirect('?page=team'); }
        if($action==='save_gateway_monitor') {
            $token=trim((string)($_POST['monitor_token']??'')); $disable=isset($_POST['disable_monitor']);
            if(!$disable && ($token==='' || strlen($token)>500 || preg_match('/[\r\n]/',$token))) throw new RuntimeException('Informe um token válido para consultar a ZapAPI.');
            if($disable || secret_decrypt(setting_get($tenant,'zapapi_monitor_token'))!==$token) {
                $lock=hash('sha256',envv('DB_DATABASE').'|publistation-worker');
                $q=$pdo->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$lock]);
                if((int)$q->fetchColumn()!==1) throw new RuntimeException('O processador está em execução. Tente salvar novamente.');
                try {
                    $pdo->beginTransaction();
                    if($disable) $pdo->prepare("DELETE FROM settings WHERE tenant_id=? AND setting_key='zapapi_monitor_token'")->execute([$tenant]);
                    else setting_put($tenant,'zapapi_monitor_token',secret_encrypt($token));
                    $pdo->prepare('DELETE FROM gateway_sync_state WHERE tenant_id=?')->execute([$tenant]);
                    $pdo->prepare('DELETE FROM gateway_receipts WHERE tenant_id=?')->execute([$tenant]);
                    $pdo->commit();
                } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
                finally { $q=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$lock]); }
                activity('settings',0,$disable?'gateway_monitor_disabled':'gateway_monitor_configured');
            }
            flash($disable?'Monitoramento ZapAPI desativado.':'Monitoramento ZapAPI configurado. O processador fará a consulta.'); redirect('?page=settings');
        }
        if($action==='ai_copy') {
            $key=secret_decrypt(setting_get($tenant,'openai_api_key'));
            $_SESSION['landing_draft']=generate_landing_draft((string)($_POST['topic']??''),$key,setting_get($tenant,'ai_model','gpt-4o-mini'));
            flash($key===''?'Rascunho local preparado. Configure a chave OpenAI para gerar com IA.':'Rascunho gerado. Revise os campos antes de publicar.','info');
            redirect('?page=landing');
        }
    }
} catch(Throwable $e) {
    if(isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    $error=envv('APP_DEBUG','0')==='1'?$e->getMessage():'Não foi possível concluir a solicitação. Confira a configuração e tente novamente.';
}
require __DIR__.'/app/pages.php';
