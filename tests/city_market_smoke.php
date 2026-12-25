<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/campaigns.php';
function market_check(bool $ok,string $message): void { if(!$ok) throw new RuntimeException($message); }
$pdo=db(); $tenants=[];
try {
    foreach(['a','b'] as $letter) {
        $pdo->prepare('INSERT INTO tenants(name,slug) VALUES(?,?)')->execute(['Market QA','market-'.$letter.'-'.bin2hex(random_bytes(5))]);
        $tenants[]=(int)$pdo->lastInsertId();
    }
    [$tenant,$other]=$tenants;
    $pdo->prepare("INSERT INTO hotels(tenant_id,name,city,state,latitude,longitude,radius_km) VALUES(?,'Hotel QA','São Lourenço','MG',-22.08,-45.03,350)")->execute([$tenant]);
    $hotel=(int)$pdo->lastInsertId();
    $q=$pdo->prepare("INSERT INTO cities(tenant_id,hotel_id,name,state,distance_km,population,source) VALUES(?,?,?,?,?,?,'manual')");
    foreach([['São Lourenço','MG',0],['Carmo de Minas','MG',11],['Campinas','SP',200],['Cidade sem referência','MG',400]] as [$name,$state,$distance])
        $q->execute([$tenant,$hotel,$name,$state,$distance,999]);
    $q=$pdo->prepare('SELECT * FROM cities WHERE tenant_id=? AND hotel_id=? ORDER BY distance_km'); $q->execute([$tenant,$hotel]);
    $summary=city_census_summary($q->fetchAll(),350);
    market_check($summary['count']===4 && $summary['within_radius']===3 && $summary['known']===3 && $summary['missing']===1,'Contagem e cobertura');
    market_check($summary['cities'][0]['census_population']===44798 && $summary['cities'][1]['census_population']===13797,'Censo por município');
    market_check($summary['cities'][3]['census_population']===null && $summary['population_total']===$summary['radius_population_total'],'Dados ausentes não viram população manual');
    market_check(city_census_summary([['name'=>'São Lourenço','state'=>'MG','distance_km'=>0],['name'=>'Sao Lourenco','state'=>'MG','distance_km'=>0]],350)['population_total']===44798,'Sem dupla contagem');
    $date=date('Y-m-d',strtotime('+40 days'));
    $q=$pdo->prepare('INSERT INTO events(tenant_id,hotel_id,city_name,state,event_date,name,category,verification) VALUES(?,?,?,?,?,?,?,\'verified\')');
    foreach([['São Lourenço','MG','Festival no hotel','hotel'],['Outra cidade','MG','Evento fora do destino','hotel'],
        ['Carmo de Minas','MG','Feriado na origem','municipal']] as [$city,$state,$name,$category])
        $q->execute([$tenant,$hotel,$city,$state,$date,$name,$category]);
    $calendar=static fn(int $year,string $state): array => (int)substr($date,0,4)===$year?[
        ['name'=>'Feriado nacional QA','date'=>$date,'category'=>'national','scope'=>'national'],
        ['name'=>'Feriado estadual SP QA','date'=>$date,'category'=>'national','scope'=>'state','state'=>'SP'],
        ['name'=>'Data sazonal QA','date'=>$date,'category'=>'hotel']]:[];
    generate_opportunities($tenant,$hotel,null,$calendar);
    $q=$pdo->prepare('SELECT * FROM opportunities WHERE tenant_id=? ORDER BY event_name,city_name'); $q->execute([$tenant]); $rows=$q->fetchAll(); $by=[];
    foreach($rows as $row) $by[$row['event_name']][]=$row;
    market_check(count($by['Festival no hotel']??[])===3 && $by['Festival no hotel'][0]['occasion_scope']==='destination' && $by['Festival no hotel'][0]['occasion_city']==='São Lourenço','Evento no destino para mercados de origem');
    market_check(!isset($by['Evento fora do destino']),'Evento de outra cidade não é vendido como destino');
    market_check(count($by['Feriado na origem']??[])===1 && $by['Feriado na origem'][0]['city_name']==='Carmo de Minas','Feriado restrito à origem');
    market_check(count($by['Feriado estadual SP QA']??[])===1 && $by['Feriado estadual SP QA'][0]['state']==='SP','Abrangência estadual na origem');
    market_check(count($by['Data sazonal QA']??[])===3 && $by['Data sazonal QA'][0]['occasion_scope']==='seasonal','Data sazonal sem local inventado');
    $spec=campaign_audience_for_opportunity($tenant,(int)$by['Festival no hotel'][0]['id']);
    market_check($spec['hotel_city']==='São Lourenço' && $spec['occasion_scope']==='destination','Campanha conserva destino e origem');
    $denied=false; try { campaign_audience_for_opportunity($other,(int)$by['Festival no hotel'][0]['id']); } catch(RuntimeException) { $denied=true; }
    market_check($denied,'Isolamento entre hotéis');
    echo "PASS Censo, totais, origem, destino e abrangência das oportunidades".PHP_EOL;
} finally {
    foreach($tenants as $tenant) $pdo->prepare('DELETE FROM tenants WHERE id=?')->execute([$tenant]);
}
