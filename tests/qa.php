<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/opportunity.php';
$pdo=db(); $tests=0;
function assert_qa(bool $condition,string $name): void { global $tests; $tests++; if(!$condition) throw new RuntimeException('FAIL '.$name); echo 'PASS '.$name.PHP_EOL; }
assert_qa((int)$pdo->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn()>=12,'migrações aplicadas');
$q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND ((table_name='campaigns' AND column_name='landing_page_id') OR (table_name='leads' AND column_name='campaign_id') OR (table_name='tracking_events' AND column_name='campaign_id'))");
assert_qa((int)$q->fetchColumn()===3,'colunas de atribuição de campanha disponíveis');
$q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='leads' AND column_name='marketing_consent_at'"); assert_qa((int)$q->fetchColumn()===1,'consentimento de marketing separado');
$q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='campaigns' AND column_name='template_components'"); assert_qa((int)$q->fetchColumn()===1,'variáveis de template WhatsApp disponíveis');
foreach(['tenants','users','hotels','cities','events','opportunities','leads','campaigns','deliveries','landing_pages','bookings','activity_log','tracking_events','municipal_search_jobs','opportunity_automation'] as $table) { $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?'); $q->execute([$table]); assert_qa((int)$q->fetchColumn()===1,'tabela '.$table); }
$suffix=bin2hex(random_bytes(4)); $pdo->beginTransaction();
try {
    $q=$pdo->prepare('INSERT INTO tenants(name,slug) VALUES(?,?)'); $q->execute(['QA A','qa-a-'.$suffix]); $a=(int)$pdo->lastInsertId(); $q->execute(['QA B','qa-b-'.$suffix]); $b=(int)$pdo->lastInsertId();
    $hotel=$pdo->prepare('INSERT INTO hotels(tenant_id,name,city,state) VALUES(?,?,?,?)'); $hotel->execute([$a,'QA Hotel A','Teste A','SP']); $ha=(int)$pdo->lastInsertId(); $hotel->execute([$b,'QA Hotel B','Teste B','RJ']); $hb=(int)$pdo->lastInsertId();
    $lead=$pdo->prepare("INSERT INTO leads(tenant_id,hotel_id,name,source) VALUES(?,?,?,'qa')"); $lead->execute([$a,$ha,'QA Lead A']); $lead->execute([$b,$hb,'QA Lead B']);
    $city=$pdo->prepare("INSERT INTO cities(tenant_id,hotel_id,name,state,distance_km,source) VALUES(?,?,?,?,0,'qa')"); $city->execute([$a,$ha,'Cidade QA A','SP']); $ca=(int)$pdo->lastInsertId(); $city->execute([$b,$hb,'Cidade QA B','RJ']); $cb=(int)$pdo->lastInsertId();
    $year=(int)date('Y'); $pendingA=enqueue_municipal_searches($a,$ha,$year); $pendingB=enqueue_municipal_searches($b,$hb,$year); assert_qa($pendingA===1&&$pendingB===1,'fila municipal criada por tenant e ano');
    $q=$pdo->prepare('SELECT name FROM leads WHERE tenant_id=? ORDER BY name'); $q->execute([$a]); $listA=$q->fetchAll(PDO::FETCH_COLUMN); $q->execute([$b]); $listB=$q->fetchAll(PDO::FETCH_COLUMN);
    assert_qa($listA===['QA Lead A']&&$listB===['QA Lead B'],'isolamento de leads por tenant_id');
    $q=$pdo->prepare('SELECT city_name FROM municipal_search_jobs WHERE tenant_id=?'); $q->execute([$a]); $jobsA=$q->fetchAll(PDO::FETCH_COLUMN); $q->execute([$b]); $jobsB=$q->fetchAll(PDO::FETCH_COLUMN);
    assert_qa($jobsA===['Cidade QA A']&&$jobsB===['Cidade QA B'],'isolamento da fila municipal por tenant_id');
    $missing=false; try { configure_opportunity_automation($b,true,10); } catch(RuntimeException) { $missing=true; }
    assert_qa($missing,'automação exige coordenadas e chave antes de ativar');
    $pdo->prepare('UPDATE hotels SET latitude=-23.55,longitude=-46.63 WHERE id=?')->execute([$ha]);
    setting_put($a,'brave_api_key',secret_encrypt('qa-brave'));
    configure_opportunity_automation($a,true,10);
    $calls=[];
    $services=[
        'discover'=>static function(int $tenant,int $hotel) use(&$calls): void { $calls[]=['discover',$tenant,$hotel]; },
        'generate'=>static function(int $tenant,int $hotel,int $limit) use(&$calls): void { $calls[]=['generate',$tenant,$hotel,$limit]; },
    ];
    $result=run_opportunity_automation_worker(1,$services,$a);
    assert_qa($result===['claimed'=>1,'completed'=>1,'failed'=>0]&&$calls===[['discover',$a,$ha],['generate',$a,$ha,10]],'agendamento descobre cidades, enfileira anos e recalcula por tenant');
    $q=$pdo->prepare('SELECT COUNT(*) FROM opportunity_automation WHERE tenant_id=?'); $q->execute([$b]);
    assert_qa((int)$q->fetchColumn()===0,'automação permanece isolada por tenant');
    $q=$pdo->prepare('SELECT next_run_at>NOW(),last_generated_at IS NOT NULL FROM opportunity_automation WHERE tenant_id=?'); $q->execute([$a]); $schedule=$q->fetch(PDO::FETCH_NUM);
    assert_qa((int)$schedule[0]===1&&(int)$schedule[1]===1,'execução registra próxima data e último cálculo');
    mark_opportunities_dirty($a);
    assert_qa(run_opportunity_automation_worker(1,$services,$a)['claimed']===0,'recalculo automático é limitado a uma vez por hora');
    $pdo->prepare('UPDATE opportunity_automation SET last_generated_at=DATE_SUB(NOW(),INTERVAL 2 HOUR) WHERE tenant_id=?')->execute([$a]);
    $services['generate']=static function(): void { throw new RuntimeException('falha QA'); };
    $result=run_opportunity_automation_worker(1,$services,$a);
    $q=$pdo->prepare('SELECT last_error,next_run_at>NOW() FROM opportunity_automation WHERE tenant_id=?'); $q->execute([$a]); $failure=$q->fetch(PDO::FETCH_NUM);
    assert_qa($result['failed']===1&&str_contains((string)$failure[0],'falha QA')&&(int)$failure[1]===1,'falhas são registradas e reagendadas');
    configure_opportunity_automation($a,false,10);
    assert_qa(run_opportunity_automation_worker(1,$services,$a)['claimed']===0,'automação desativada não executa');
    $q=$pdo->prepare("SELECT COUNT(*) FROM municipal_search_jobs WHERE tenant_id=? AND origin='automation' AND status='cancelled'"); $q->execute([$a]);
    assert_qa((int)$q->fetchColumn()>0,'desativar automação cancela buscas automáticas pendentes');
    $pdo->prepare('UPDATE hotels SET latitude=-23.5505,longitude=-46.6333,radius_km=30 WHERE id=?')->execute([$ha]);
    $found=discover_cities($a,$ha); $q=$pdo->prepare("SELECT COUNT(*) FROM cities WHERE tenant_id=? AND source='municipal_ref' AND population IS NOT NULL"); $q->execute([$a]);
    assert_qa($found>5&&(int)$q->fetchColumn()>5,'descoberta local grava municípios e população do censo');
    $q=$pdo->prepare('SELECT COUNT(*) FROM cities WHERE tenant_id=?'); $q->execute([$b]);
    assert_qa((int)$q->fetchColumn()===1,'descoberta geográfica respeita isolamento entre hotéis');
    $pdo->prepare('UPDATE hotels SET radius_km=10 WHERE id=?')->execute([$ha]); $narrow=discover_cities($a,$ha);
    $q=$pdo->prepare("SELECT COUNT(*) FROM cities WHERE tenant_id=? AND source='municipal_ref' AND distance_km>10.01"); $q->execute([$a]);
    assert_qa($narrow<$found&&(int)$q->fetchColumn()===0,'atualização remove municípios automáticos fora do novo raio');
    $pdo->rollBack();
} catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
echo 'QA tests concluídos: '.$tests.PHP_EOL;
