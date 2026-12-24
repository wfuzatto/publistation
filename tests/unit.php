<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/opportunity.php';
require dirname(__DIR__).'/app/campaigns.php';
require dirname(__DIR__).'/app/worker.php';
require dirname(__DIR__).'/app/landing_ai.php';
$tests=0;
function check(bool $condition,string $name): void { global $tests; $tests++; if(!$condition) throw new RuntimeException('FAIL '.$name); echo 'PASS '.$name.PHP_EOL; }
$originalTimezone=date_default_timezone_get(); date_default_timezone_set('UTC');
check(computus_easter(2024)->format('Y-m-d')==='2024-03-31','cálculo da Páscoa 2024');
check(computus_easter(2025)->format('Y-m-d')==='2025-04-20','cálculo da Páscoa 2025');
date_default_timezone_set($originalTimezone);
$dates=array_column(annual_events(2026),'name');
check(in_array('Carnaval',$dates,true)&&in_array('Corpus Christi',$dates,true),'feriados móveis presentes no calendário');
check(in_array('Dia dos Namorados',$dates,true)&&in_array('Férias de julho',$dates,true),'gatilhos hoteleiros presentes no calendário');
check(holiday_candidate_dates('Calendário municipal: 31 de fevereiro de 2026 e 13/05/2026',2026)===['2026-05-13'],'datas municipais textuais inválidas são descartadas');
check(holiday_candidate_dates('Feriado em 29 de fevereiro de 2028',2028)===['2028-02-29'],'data municipal válida em ano bissexto é aceita');
check(distance_km(-23.55,-46.63,-23.55,-46.63)===0.0,'distância nula para coordenadas iguais');
check(distance_km(0,0,1,0)>110 && distance_km(0,0,1,0)<112,'distância haversine em um grau de latitude');
check(brazil_state_code('São Paulo')==='SP'&&brazil_state_code('BR-RJ')==='RJ','UF reconhecida pelo nome e pelo código OSM');
check(brazil_state_code('')===null,'UF desconhecida não é presumida');
check(brazil_state_code('ZQ')===null,'UF fora do Brasil é rejeitada');
$municipalities=municipality_reference();
check(count($municipalities)>=5500,'cadastro municipal nacional disponível sem rede');
$homonyms=array_filter($municipalities,static fn(array $city): bool => normalized_city_key($city['name'])==='bom jesus');
check(count(array_unique(array_column($homonyms,'state')))>1,'municípios homônimos mantêm a UF e o código IBGE');
$sp=array_values(array_filter($municipalities,static fn(array $city): bool => $city['ibge_code']==='3550308'))[0]??null;
check($sp!==null&&$sp['state']==='SP'&&distance_km(-23.5505,-46.6333,$sp['latitude'],$sp['longitude'])<20,'coordenadas de São Paulo permitem busca por raio');
check(campaign_lead_days('municipal',0)===28&&campaign_lead_days('national',150)===42,'antecedência ponderada por evento e distância');
check(calibrated_lead_days('municipal',0,30)===45&&calibrated_lead_days('municipal',0,null)===28,'calibração da antecedência por histórico de reservas');
check(score_opportunity('municipal',10,'verified',100000)>score_opportunity('municipal',220,'needs_review',null),'score favorece proximidade e fonte validada');
check(normalized_city_key('São Paulo')===normalized_city_key('Sao Paulo'),'origens de cidade são comparadas sem diferenças de acento');
check(campaign_origin_matches('São José dos Campos / SP',['city'=>'Sao Jose dos Campos','state'=>'SP'])&&!campaign_origin_matches('São José dos Campos / RJ',['city'=>'São José dos Campos','state'=>'SP'])&&!campaign_origin_matches('São José dos Campos',['city'=>'São José dos Campos','state'=>'SP']),'público por cidade exige UF correspondente e aceita diferenças de acento');
check(booking_count_for_city(['bom jesus|PB'=>3,'bom jesus|RS'=>2],'Bom Jesus','PB')===3&&booking_count_for_city(['bom jesus|PB'=>3],'Bom Jesus','RS')===null,'histórico separa municípios homônimos por UF');
check(origin_booking_points(8)===13&&origin_booking_points(null)===0,'contribuição histórica por cidade é limitada e reproduzível');
check(weekend_window_context('2027-01-14')!==null&&weekend_opportunity_points('2027-01-14')===5&&weekend_window_context('2027-01-13')===null&&weekend_window_context('2027-01-14','hotel')===null,'feriado de terça ou quinta reconhece emenda provável sem presumir folga nem tratar gatilho como feriado');
check(score_opportunity('national',40,'national',400000,8)>score_opportunity('national',40,'national',400000,null),'histórico de reservas por cidade prioriza mercados conhecidos');
check(score_opportunity('national',40,'national',400000,null,5)>score_opportunity('national',40,'national',400000,null,0),'janela de potencial emenda aumenta a prioridade com peso limitado');
$ranked=prioritize_cities([['name'=>'Longe','distance_km'=>220,'population'=>null],['name'=>'Perto','distance_km'=>10,'population'=>null]],[],1);
check($ranked[0]['name']==='Perto'&&count($ranked)===1,'limite de cidades preserva a maior prioridade');
$deliverySetting=getenv('CAMPAIGN_DELIVERY_ENABLED'); putenv('CAMPAIGN_DELIVERY_ENABLED=0');
check(run_campaign_worker()['disabled']===true,'worker de campanhas respeita bloqueio global de envio');
putenv('CAMPAIGN_DELIVERY_ENABLED=1'); check(campaign_delivery_enabled(),'envio habilitado reconhece configuração explícita'); putenv('CAMPAIGN_DELIVERY_ENABLED=0');
check(worker_request_authorized(str_repeat('a',64),str_repeat('a',64),true,'POST')&&!worker_request_authorized(str_repeat('a',64),str_repeat('a',64),false,'POST')&&!worker_request_authorized('x',str_repeat('a',64),true,'POST')&&!worker_request_authorized(str_repeat('a',64),str_repeat('a',64),true,'GET'),'worker web exige HTTPS, POST e token válido');
$schedulerToken=str_repeat('a',64); $schedulerHash=hash('sha256',$schedulerToken);
check(scheduler_request_authorized($schedulerToken,$schedulerHash,true,'POST')&&!scheduler_request_authorized($schedulerToken,$schedulerHash,false,'POST')&&!scheduler_request_authorized($schedulerToken,$schedulerHash,true,'GET')&&!scheduler_request_authorized(str_repeat('b',64),$schedulerHash,true,'POST')&&!scheduler_request_authorized($schedulerToken,'',true,'POST'),'agendador exige HTTPS, POST e token com verificador configurado');
if($deliverySetting===false) putenv('CAMPAIGN_DELIVERY_ENABLED'); else putenv('CAMPAIGN_DELIVERY_ENABLED='.$deliverySetting);
check(role_allows_action('sales','save_booking')&&role_allows_action('sales','unsubscribe_lead')&&!role_allows_action('sales','send_campaign'),'permissões separadas para vendas e marketing');
check(role_allows_action('owner','create_team_user')&&!role_allows_action('manager','create_team_user'),'gerenciamento de equipe reservado ao proprietário');
$cipher=secret_encrypt('chave-de-teste'); check(secret_decrypt($cipher)==='chave-de-teste','criptografia autenticada de chaves');
check(valid_email_address('hospede@example.com')&&!valid_email_address("hospede@example.com\r\nBcc: atacante@example.com"),'validação de e-mail bloqueia injeção de cabeçalho');
$templateComponents='[{"type":"body","parameters":[{"type":"text","text":"Nome confirmado"}]}]';
check(count(parse_template_components($templateComponents))===1,'componentes JSON de template WhatsApp aceitos');
$invalidComponents=false; try { parse_template_components('{"type":"body"}'); } catch(RuntimeException) { $invalidComponents=true; }
check($invalidComponents,'componentes WhatsApp inválidos rejeitados');
$localDraft=generate_landing_draft('Fim de semana romântico','','gpt-4o-mini');
check($localDraft['slug']==='fim-de-semana-romantico'&&$localDraft['offer']!==''&&str_contains($localDraft['body'],'romântico'),'rascunho local preenche os campos sem chave de IA');
$aiDraft=generate_landing_draft('Férias de julho','test-key','gpt-4o-mini',static function(array $payload,string $key): array {
    if($key!=='test-key'||$payload['response_format']['type']!=='json_object'||$payload['messages'][1]['content']!=='Férias de julho') throw new RuntimeException('Payload inválido');
    return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(['title'=>'Férias','slug'=>'ferias','headline'=>'Férias no hotel','body'=>'Consulte as opções de estadia.','offer'=>'Consultar'])]]]];
});
check($aiDraft['headline']==='Férias no hotel'&&$aiDraft['slug']==='ferias','resposta estruturada da IA preenche rascunho validado');
$rejected=false; try { generate_landing_draft('Tema','test-key','model',static fn()=>['choices'=>[['finish_reason'=>'length','message'=>['content'=>'{}']]]]); } catch(RuntimeException) { $rejected=true; }
check($rejected,'resposta incompleta da IA não é publicada');
$rejected=false; try { validate_landing_draft(['title'=>'Teste','headline'=>'Título','body'=>'Texto','offer'=>'']); } catch(RuntimeException) { $rejected=true; }
check($rejected,'rascunho sem chamada para ação é rejeitado');
echo 'Unit tests concluídos: '.$tests.PHP_EOL;
