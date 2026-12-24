<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/opportunity.php';
$pdo=db(); $tenants=[]; $suffix=bin2hex(random_bytes(6));
function radar_check(bool $ok,string $message): void { if(!$ok) throw new RuntimeException($message); }
try {
    foreach(['a','b'] as $letter) {
        $pdo->prepare('INSERT INTO tenants(name,slug) VALUES(?,?)')->execute(['Radar QA','radar-'.$letter.'-'.$suffix]);
        $tenants[]=(int)$pdo->lastInsertId();
    }
    [$a,$b]=$tenants;
    $q=$pdo->prepare("INSERT INTO hotels(tenant_id,name,city,state,latitude,longitude,radius_km) VALUES(?,'QA','Caxambu','MG',-21.98,-44.93,150)");
    $q->execute([$a]); $hotel=(int)$pdo->lastInsertId(); $q->execute([$b]);
    $q=$pdo->prepare("INSERT INTO cities(tenant_id,hotel_id,name,state,distance_km,source) VALUES(?,?,?,'MG',20,'manual')");
    $q->execute([$a,$hotel,'Passa Quatro']);
    setting_put($a,'brave_api_key',secret_encrypt('qa-key'));
    radar_check(radar_event_window('Festival de 12 a 15 de junho de 2028')===['2028-06-12','2028-06-15'],'Intervalo de evento');
    radar_check(radar_event_window('Congresso em 2028-06-15')===['2028-06-15','2028-06-15'],'Data ISO');
    radar_check(radar_event_window('De 2028-06-15 a 2028-06-18')===[null,null],'Datas ambíguas exigem revisão');
    radar_check(radar_source_url('https://example.test/a?utm_source=x&x=1#frag')==='https://example.test/a?x=1','URL canônica');
    radar_check(radar_source_url('javascript:alert(1)')===null,'URL insegura');
    radar_check(radar_classify_topic('Romaria religiosa')==='religion','Categoria religiosa');
    radar_check(radar_classify_topic('Campeonato de futebol')==='sport','Categoria esportiva');
    radar_check(radar_signal_lead_days('news','health',20)<radar_signal_lead_days('event','business',20),'Notícias têm prazo próprio');
    radar_check(configure_radar_discovery($a,false,10,true)===4,'Destino e origem enfileirados');
    $search=static function(string $key,string $city,string $state,string $kind,int $index): array {
        if($key!=='qa-key') throw new RuntimeException('Chave incorreta');
        $date=date('Y-m-d',strtotime('+30 days'));
        return [
          ['title'=>$city.' congresso','description'=>'Congresso em '.$date,'url'=>'https://example.test/'.$kind.'/'.rawurlencode($city).'?utm_source=qa','page_age'=>date('Y-m-d')],
          ['title'=>'Outra cidade','description'=>'Sem relação','url'=>'https://example.test/other']
        ];
    };
    $result=run_radar_discovery_worker(5,$search,$a);
    radar_check($result===['completed'=>4,'failed'=>0,'candidates'=>4],'Busca de eventos e notícias');
    $q=$pdo->prepare('SELECT * FROM radar_signals WHERE tenant_id=? ORDER BY id'); $q->execute([$a]); $signals=$q->fetchAll();
    radar_check(count($signals)===4,'Resultados deduplicados e filtrados');
    $event=null; $news=null;
    foreach($signals as $s) {
        if($s['kind']==='event' && $s['scope']==='destination') $event=$s;
        if($s['kind']==='news' && $s['scope']==='origin') $news=$s;
    }
    radar_check($event && $event['starts_on'] && $news && $news['starts_on']===null && $news['published_on'],'Publicação não é data de evento');
    radar_check(configure_radar_discovery($a,false,10,true)===4,'Reconsulta agendada');
    $result=run_radar_discovery_worker(5,$search,$a);
    radar_check($result['candidates']===0,'Reconsulta não duplica fontes');
    $review=['review_status'=>'approved','topic'=>'business','starts_on'=>date('Y-m-d',strtotime('+30 days')),
        'ends_on'=>date('Y-m-d',strtotime('+32 days')),'impact_level'=>'4','impact_reason'=>'Delegação prevista em fonte pública.'];
    $denied=false; try { save_radar_signal_review($b,(int)$event['id'],$review); } catch(RuntimeException) { $denied=true; }
    radar_check($denied,'Revisão entre tenants bloqueada');
    save_radar_signal_review($a,(int)$event['id'],$review);
    save_radar_signal_review($a,(int)$news['id'],array_merge($review,['topic'=>'health']));
    generate_opportunities($a,$hotel,10,static fn(int $year,string $state): array => []);
    $q=$pdo->prepare('SELECT COUNT(*) FROM opportunities WHERE tenant_id=? AND radar_signal_id=?'); $q->execute([$a,$event['id']]);
    radar_check((int)$q->fetchColumn()===1,'Evento de destino convertido em oportunidade');
    $q->execute([$a,$news['id']]); radar_check((int)$q->fetchColumn()===1,'Notícia de origem limitada à cidade');
    $q->execute([$b,$event['id']]); radar_check((int)$q->fetchColumn()===0,'Isolamento das oportunidades');
    configure_radar_discovery($a,false,10,true);
    $changed=static function(string $key,string $city,string $state,string $kind,int $index) use($search): array {
        $rows=$search($key,$city,$state,$kind,$index); $rows[0]['title']=$city.' programação atualizada'; return $rows;
    };
    run_radar_discovery_worker(5,$changed,$a);
    $q=$pdo->prepare('SELECT review_status,source_changed_at FROM radar_signals WHERE tenant_id=? AND id=?'); $q->execute([$a,$event['id']]); $updated=$q->fetch();
    radar_check($updated['review_status']==='needs_review' && $updated['source_changed_at'],'Fonte alterada volta para revisão');
    $q=$pdo->prepare('SELECT COUNT(*) FROM opportunities WHERE tenant_id=? AND radar_signal_id=?'); $q->execute([$a,$event['id']]);
    radar_check((int)$q->fetchColumn()===0,'Fonte alterada remove sugestão antiga');
    save_radar_signal_review($a,(int)$event['id'],['review_status'=>'dismissed','topic'=>'business']);
    $q->execute([$a,$event['id']]); radar_check((int)$q->fetchColumn()===0,'Descarte remove sugestão antiga');
    echo "PASS Radar de eventos e notícias, revisão, deduplicação, atribuição e isolamento".PHP_EOL;
} finally {
    foreach($tenants as $tenant) $pdo->prepare('DELETE FROM tenants WHERE id=?')->execute([$tenant]);
}
