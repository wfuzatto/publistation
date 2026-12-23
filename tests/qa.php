<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/opportunity.php';
$pdo=db(); $tests=0;
function assert_qa(bool $condition,string $name): void { global $tests; $tests++; if(!$condition) throw new RuntimeException('FAIL '.$name); echo 'PASS '.$name.PHP_EOL; }
assert_qa((int)$pdo->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn()>=6,'migrações aplicadas');
$q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='leads' AND column_name='marketing_consent_at'"); assert_qa((int)$q->fetchColumn()===1,'consentimento de marketing separado');
$q=$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='campaigns' AND column_name='template_components'"); assert_qa((int)$q->fetchColumn()===1,'variáveis de template WhatsApp disponíveis');
foreach(['tenants','users','hotels','cities','events','opportunities','leads','campaigns','deliveries','landing_pages','bookings','activity_log','tracking_events','municipal_search_jobs'] as $table) { $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?'); $q->execute([$table]); assert_qa((int)$q->fetchColumn()===1,'tabela '.$table); }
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
    $pdo->rollBack();
} catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
echo 'QA tests concluídos: '.$tests.PHP_EOL;
