<?php
declare(strict_types=1);

function computus_easter(int $year): DateTimeImmutable {
    $date=new DateTimeImmutable(sprintf('%04d-03-21',$year),new DateTimeZone('America/Sao_Paulo'));
    return $date->modify('+'.easter_days($year).' days')->setTime(0,0);
}
function date_at(int $year, int $month, int $day): DateTimeImmutable { return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day)); }
function nth_weekday(int $year, int $month, int $weekday, int $nth): DateTimeImmutable {
    $d=date_at($year,$month,1); $offset=($weekday-(int)$d->format('w')+7)%7; return $d->modify('+'.($offset+7*($nth-1)).' days');
}
function annual_events(int $year): array {
    $e=computus_easter($year); $events=[];
    $add=static function(string $name, DateTimeImmutable $date, string $category='national') use (&$events): void { $events[]=['name'=>$name,'date'=>$date->format('Y-m-d'),'category'=>$category]; };
    foreach ([[1,1,'Confraternização Universal'],[4,21,'Tiradentes'],[5,1,'Dia do Trabalho'],[9,7,'Independência do Brasil'],[10,12,'Nossa Senhora Aparecida'],[11,2,'Finados'],[11,15,'Proclamação da República'],[11,20,'Dia da Consciência Negra'],[12,25,'Natal']] as [$m,$d,$name]) $add($name,date_at($year,$m,$d));
    $add('Carnaval',$e->modify('-47 days'),'hotel'); $add('Sexta-feira Santa',$e->modify('-2 days'),'national'); $add('Páscoa',$e,'hotel'); $add('Corpus Christi',$e->modify('+60 days'),'national');
    $add('Dia das Mães',nth_weekday($year,5,0,2),'hotel'); $add('Dia dos Namorados',date_at($year,6,12),'hotel'); $add('Férias de julho',date_at($year,7,10),'hotel'); $add('Dia das Crianças',date_at($year,10,12),'hotel'); $add('Réveillon',date_at($year,12,31),'hotel');
    return $events;
}
function national_calendar_events(int $year, string $state=''): array {
    static $cache=[]; $key=$year.'-'.strtoupper($state); if(isset($cache[$key])) return $cache[$key];
    $fallback=annual_events($year); if(!function_exists('curl_init')) return $cache[$key]=$fallback;
    $url='https://brasilapi.com.br/api/feriados/v1/'.$year.($state!==''?'?uf='.rawurlencode(strtoupper($state)):'');
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: PubliStation/1.0']]); $body=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
    $data=json_decode((string)$body,true); if($code!==200 || !is_array($data)) return $cache[$key]=$fallback;
    $mapped=[]; foreach($fallback as $event) if($event['category']==='hotel') $mapped[$event['date'].'|'.$event['name']]=$event;
    foreach($data as $row) { $date=(string)($row['date']??''); $name=trim((string)($row['name']??'')); $type=(string)($row['type']??'national'); if(preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)&&$name!=='') $mapped[$date.'|'.$name]=['date'=>$date,'name'=>$name,'category'=>'national','source'=>'brasilapi','scope'=>$type==='regional'?'state':'national','state'=>strtoupper($state)]; }
    return $cache[$key]=array_values($mapped);
}
function holiday_candidate_dates(string $text,int $year): array {
    $months=['janeiro'=>1,'fevereiro'=>2,'março'=>3,'marco'=>3,'abril'=>4,'maio'=>5,'junho'=>6,'julho'=>7,'agosto'=>8,'setembro'=>9,'outubro'=>10,'novembro'=>11,'dezembro'=>12]; $dates=[];
    if(preg_match_all('/\b(\d{1,2})\s+de\s+(janeiro|fevereiro|março|marco|abril|maio|junho|julho|agosto|setembro|outubro|novembro|dezembro)(?:\s+de\s+(\d{4}))?\b/u',$text,$matches,PREG_SET_ORDER)) foreach($matches as $m) { $y=(int)($m[3]??$year); $month=$months[$m[2]]; $day=(int)$m[1]; if($y===$year&&checkdate($month,$day,$year)) $dates[]=sprintf('%04d-%02d-%02d',$year,$month,$day); }
    if(preg_match_all('/\b(\d{1,2})[\/.\-](\d{1,2})(?:[\/.\-](\d{4}))?\b/',$text,$matches,PREG_SET_ORDER)) foreach($matches as $m) { $y=(int)($m[3]??$year); $day=(int)$m[1]; $month=(int)$m[2]; if($y===$year&&checkdate($month,$day,$year)) $dates[]=sprintf('%04d-%02d-%02d',$year,$month,$day); }
    return array_values(array_unique($dates));
}
function weekend_window_context(string $date,string $category='national'): ?string {
    if($category==='hotel') return null;
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date); if(!$parsed||$parsed->format('Y-m-d')!==$date) return null;
    return match((int)$parsed->format('N')) {1=>'Data na segunda-feira, conectada ao fim de semana; confirme os calendários de trabalho das cidades de origem.',2=>'Possível emenda na segunda-feira para a data de terça-feira; confirme os calendários de trabalho das cidades de origem.',4=>'Possível emenda na sexta-feira para a data de quinta-feira; confirme os calendários de trabalho das cidades de origem.',5=>'Data na sexta-feira, conectada ao fim de semana; confirme os calendários de trabalho das cidades de origem.',default=>null};
}
function weekend_opportunity_points(string $date,string $category='national'): int {
    if($category==='hotel') return 0;
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date); if(!$parsed||$parsed->format('Y-m-d')!==$date) return 0;
    return in_array((int)$parsed->format('N'),[2,4],true)?5:(in_array((int)$parsed->format('N'),[1,5],true)?3:0);
}
function search_municipal_holidays(string $apiKey,string $city,string $state,int $year): array {
    if($apiKey===''||!function_exists('curl_init')) throw new RuntimeException('Configure a chave da Brave Search API e habilite cURL para pesquisar feriados municipais.');
    $query='feriados municipais '.$city.' '.$state.' '.$year.' prefeitura lei municipal calendário oficial';
    $url=rtrim(envv('BRAVE_SEARCH_URL','https://api.search.brave.com/res/v1/web/search'),'?&').'?'.http_build_query(['q'=>$query,'count'=>10,'country'=>'BR','search_lang'=>'pt-br','safesearch'=>'moderate','result_filter'=>'web']);
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>12,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_HTTPHEADER=>['Accept: application/json','X-Subscription-Token: '.$apiKey,'User-Agent: PubliStation/1.0']]); $body=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $error=curl_error($ch); curl_close($ch);
    if($code!==200 || !$body) throw new RuntimeException('A pesquisa municipal falhou. HTTP '.$code.' '.$error);
    $payload=json_decode($body,true); $results=$payload['web']['results']??[]; if(!is_array($results)) return [];
    $candidates=[];
    foreach($results as $result) {
        $title=trim((string)($result['title']??'')); $url=(string)($result['url']??''); $snippet=trim(strip_tags((string)($result['description']??'').' '.implode(' ',(array)($result['extra_snippets']??[])))); $text=mb_strtolower($title.' '.$snippet);
        if($title==='' || !filter_var($url,FILTER_VALIDATE_URL) || !preg_match('/^https?:\/\//i',$url) || !preg_match('/feriad|anivers.rio|emancipa|padroeir|calend.rio municipal/u',$text)) continue;
        $dates=holiday_candidate_dates($text,$year);
        foreach(array_unique($dates) as $date) { $eventName=$title; if(mb_strlen($snippet)>260) $snippet=mb_substr($snippet,0,260); $candidates[$date.'|'.$url]=['date'=>$date,'name'=>mb_substr($eventName,0,180),'url'=>mb_substr($url,0,500),'snippet'=>$snippet]; }
    }
    return array_values($candidates);
}
function enqueue_municipal_searches(int $tenant,int $hotelId,int $year): int {
    $nowYear=(int)date('Y'); if($year<$nowYear||$year>$nowYear+2) throw new RuntimeException('O ano da pesquisa deve estar entre este ano e os próximos dois.');
    $pdo=db(); $hotel=$pdo->prepare('SELECT radius_km FROM hotels WHERE tenant_id=? AND id=?'); $hotel->execute([$tenant,$hotelId]); $radius=$hotel->fetchColumn(); if($radius===false) throw new RuntimeException('Hotel não encontrado para este espaço.');
    $q=$pdo->prepare("SELECT id,name,state FROM cities WHERE tenant_id=? AND hotel_id=? AND state<>'??' AND distance_km<=? ORDER BY distance_km"); $q->execute([$tenant,$hotelId,(int)$radius]); $cities=$q->fetchAll();
    if(!$cities) throw new RuntimeException('Não há cidades com UF identificada no raio. Revise ou adicione cidades manualmente.');
    $insert=$pdo->prepare("INSERT INTO municipal_search_jobs(tenant_id,hotel_id,city_id,city_name,state,target_year,status) VALUES(?,?,?,?,?,?,'queued') ON DUPLICATE KEY UPDATE status=IF(status='failed','queued',status),last_error=IF(status='failed',NULL,last_error),queued_at=IF(status='failed',NOW(),queued_at)");
    foreach($cities as $city) $insert->execute([$tenant,$hotelId,(int)$city['id'],$city['name'],$city['state'],$year]);
    $pending=$pdo->prepare("SELECT COUNT(*) FROM municipal_search_jobs WHERE tenant_id=? AND hotel_id=? AND target_year=? AND status IN ('queued','processing')"); $pending->execute([$tenant,$hotelId,$year]); return (int)$pending->fetchColumn();
}
function run_municipal_search_worker(int $limit=1): array {
    $limit=max(1,min(10,$limit)); $pdo=db(); $pdo->exec("UPDATE municipal_search_jobs SET status='queued',claimed_at=NULL WHERE status='processing' AND claimed_at<DATE_SUB(NOW(),INTERVAL 20 MINUTE)");
    $q=$pdo->query("SELECT id,tenant_id,hotel_id,city_id,city_name,state,target_year FROM municipal_search_jobs WHERE status='queued' ORDER BY queued_at,id LIMIT ".$limit); $jobs=$q->fetchAll(); $completed=0;$failed=0;$candidatesTotal=0;
    foreach($jobs as $job) {
        $claim=$pdo->prepare("UPDATE municipal_search_jobs SET status='processing',claimed_at=NOW(),attempts=attempts+1 WHERE id=? AND status='queued'"); $claim->execute([$job['id']]); if($claim->rowCount()!==1) continue;
        try {
            $apiKey=secret_decrypt(setting_get((int)$job['tenant_id'],'brave_api_key')); $candidates=search_municipal_holidays($apiKey,(string)$job['city_name'],(string)$job['state'],(int)$job['target_year']);
            $check=$pdo->prepare('SELECT id FROM events WHERE tenant_id=? AND hotel_id=? AND city_name=? AND event_date=? AND source_url=?');
            $insert=$pdo->prepare("INSERT INTO events(tenant_id,hotel_id,city_name,state,event_date,name,category,source_url,verification,source_snippet,discovery_query) VALUES(?,?,?,?,?,?,'municipal',?,'needs_review',?,?)"); $added=0;
            foreach($candidates as $candidate) { $check->execute([$job['tenant_id'],$job['hotel_id'],$job['city_name'],$candidate['date'],$candidate['url']]); if($check->fetchColumn()) continue; $insert->execute([$job['tenant_id'],$job['hotel_id'],$job['city_name'],$job['state'],$candidate['date'],$candidate['name'],$candidate['url'],$candidate['snippet'],'feriados municipais '.$job['city_name'].' '.$job['state'].' '.$job['target_year']]); $added++; }
            $done=$pdo->prepare("UPDATE municipal_search_jobs SET status='completed',last_error=NULL,claimed_at=NULL,completed_at=NOW() WHERE id=? AND tenant_id=?"); $done->execute([$job['id'],$job['tenant_id']]); $completed++;$candidatesTotal+=$added;
        } catch(Throwable $e) {
            $fail=$pdo->prepare("UPDATE municipal_search_jobs SET status='failed',last_error=?,claimed_at=NULL,completed_at=NOW() WHERE id=? AND tenant_id=?"); $fail->execute([mb_substr($e->getMessage(),0,300),$job['id'],$job['tenant_id']]); $failed++;
        }
    }
    return ['claimed'=>count($jobs),'completed'=>$completed,'failed'=>$failed,'candidates'=>$candidatesTotal];
}
function distance_km(float $lat1,float $lon1,float $lat2,float $lon2): float {
    $r=6371; $dLat=deg2rad($lat2-$lat1); $dLon=deg2rad($lon2-$lon1); $a=sin($dLat/2)**2+cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLon/2)**2; return 2*$r*asin(min(1,sqrt($a)));
}
function normalized_city_key(string $city): string {
    $lower=mb_strtolower(trim($city),'UTF-8');
    $ascii=strtr($lower,['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n','ý'=>'y']);
    return trim(preg_replace('/[^a-z0-9]+/',' ',$ascii));
}
function brazil_state_code(string $value): ?string {
    $states=['AC'=>'Acre','AL'=>'Alagoas','AP'=>'Amapá','AM'=>'Amazonas','BA'=>'Bahia','CE'=>'Ceará','DF'=>'Distrito Federal','ES'=>'Espírito Santo','GO'=>'Goiás','MA'=>'Maranhão','MT'=>'Mato Grosso','MS'=>'Mato Grosso do Sul','MG'=>'Minas Gerais','PA'=>'Pará','PB'=>'Paraíba','PR'=>'Paraná','PE'=>'Pernambuco','PI'=>'Piauí','RJ'=>'Rio de Janeiro','RN'=>'Rio Grande do Norte','RS'=>'Rio Grande do Sul','RO'=>'Rondônia','RR'=>'Roraima','SC'=>'Santa Catarina','SP'=>'São Paulo','SE'=>'Sergipe','TO'=>'Tocantins'];
    $normalized=mb_strtoupper(trim($value));
    if(preg_match('/(?:^|[-_ ])([A-Z]{2})$/u',$normalized,$match) && isset($states[$match[1]])) return $match[1];
    $ascii=mb_strtolower((string)iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$normalized));
    foreach($states as $code=>$name) if($ascii===mb_strtolower((string)iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name))) return $code;
    return null;
}
function campaign_lead_days(string $category, float $distance): int {
    $base=match($category) {'municipal'=>28,'hotel'=>45,default=>35};
    if ($distance > 250) $base += 14; elseif ($distance > 100) $base += 7;
    return min(90,max(21,$base));
}
function calibrated_lead_days(string $category,float $distance,?int $observedMedian): int {
    $baseline=campaign_lead_days($category,$distance); if($observedMedian===null||$observedMedian<1) return $baseline;
    return min(120,max($baseline,(int)ceil($observedMedian*1.25+7)));
}
function origin_booking_points(?int $bookings): int {
    return $bookings!==null?min(15,(int)round(log(1+max(0,$bookings))*6)):0;
}
function observed_booking_median(int $tenant): ?int {
    $q=db()->prepare('SELECT DATEDIFF(checkin,DATE(created_at)) AS lead_days FROM bookings WHERE tenant_id=? AND checkin IS NOT NULL AND checkin>DATE(created_at) AND created_at>=DATE_SUB(NOW(),INTERVAL 24 MONTH) ORDER BY lead_days'); $q->execute([$tenant]); $values=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    if(count($values)<3) return null; $middle=(int)floor(count($values)/2); return count($values)%2?$values[$middle]:(int)round(($values[$middle-1]+$values[$middle])/2);
}
function score_opportunity(string $category, float $distance, string $verification, ?int $population, ?int $originBookings=null, int $weekendPoints=0): int {
    $distanceScore=max(0,(int)round(35*(1-$distance/250)));
    $eventScore=match($category) {'municipal'=>25,'hotel'=>28,default=>22};
    $confidence=$verification==='verified'?20:($verification==='national'?20:8);
    $market=$population ? min(5,(int)round(log10(max(1,$population)))) : 2;
    $history=origin_booking_points($originBookings);
    return min(100,$distanceScore+$eventScore+$confidence+$market+$history+max(0,min(5,$weekendPoints)));
}
function generate_opportunities(int $tenant, int $hotelId): int {
    $pdo=db(); $q=$pdo->prepare('SELECT * FROM hotels WHERE tenant_id=? AND id=?'); $q->execute([$tenant,$hotelId]); $hotel=$q->fetch(); if(!$hotel) return 0;
    $cities=$pdo->prepare('SELECT * FROM cities WHERE tenant_id=? AND hotel_id=? ORDER BY distance_km'); $cities->execute([$tenant,$hotelId]); $cityRows=$cities->fetchAll();
    if(!$cityRows) $cityRows=[['name'=>$hotel['city'],'state'=>$hotel['state'],'distance_km'=>0,'population'=>null]];
    $bookingHistory=[]; $historyQuery=$pdo->prepare('SELECT l.origin_city,COUNT(*) booking_count FROM bookings b JOIN leads l ON l.id=b.lead_id AND l.tenant_id=b.tenant_id WHERE b.tenant_id=? AND b.created_at>=DATE_SUB(NOW(),INTERVAL 24 MONTH) AND l.origin_city IS NOT NULL AND TRIM(l.origin_city)<>\'\' GROUP BY l.origin_city'); $historyQuery->execute([$tenant]);
    foreach($historyQuery->fetchAll() as $historyRow) { $key=normalized_city_key((string)$historyRow['origin_city']); if($key!=='') $bookingHistory[$key]=($bookingHistory[$key]??0)+(int)$historyRow['booking_count']; }
    $from=new DateTimeImmutable('today'); $to=$from->modify('+15 months'); $events=[]; $observedMedian=observed_booking_median($tenant);
    for($y=(int)$from->format('Y');$y<=(int)$to->format('Y');$y++) foreach(national_calendar_events($y,(string)$hotel['state']) as $event) {
        $d=new DateTimeImmutable($event['date']); if($d >= $from && $d <= $to) $events[]=$event;
    }
    $q=$pdo->prepare("SELECT id,city_name,state,event_date,name,category,verification FROM events WHERE tenant_id=? AND hotel_id=? AND event_date BETWEEN ? AND ?");
    $q->execute([$tenant,$hotelId,$from->format('Y-m-d'),$to->format('Y-m-d')]);
    foreach($q->fetchAll() as $ev) $events[]=['id'=>(int)$ev['id'],'city'=>$ev['city_name'] ?: $hotel['city'],'state'=>$ev['state'] ?: $hotel['state'],'name'=>$ev['name'],'date'=>$ev['event_date'],'category'=>$ev['category'],'verification'=>$ev['verification']];
    $del=$pdo->prepare("DELETE FROM opportunities WHERE tenant_id=? AND hotel_id=? AND status='suggested'"); $del->execute([$tenant,$hotelId]);
    $insert=$pdo->prepare('INSERT INTO opportunities(tenant_id,hotel_id,event_id,city_name,state,event_name,event_date,distance_km,score,campaign_start,lead_days,rationale) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)'); $count=0;
    foreach($events as $event) foreach($cityRows as $city) {
        if(($event['scope']??'')==='state' && strtoupper((string)($city['state']??''))!==strtoupper((string)$hotel['state'])) continue;
        if(isset($event['city']) && mb_strtolower($event['city'])!==mb_strtolower($city['name']) && $event['category']==='municipal') continue;
        $distance=(float)$city['distance_km']; if($distance>(int)$hotel['radius_km']) continue;
        $verification=$event['verification'] ?? 'national'; $days=calibrated_lead_days($event['category'],$distance,$observedMedian); $start=(new DateTimeImmutable($event['date']))->modify('-'.$days.' days');
        $originBookings=$bookingHistory[normalized_city_key((string)$city['name'])]??null;
        $weekendContext=weekend_window_context((string)$event['date'],(string)$event['category']); $weekendPoints=weekend_opportunity_points((string)$event['date'],(string)$event['category']);
        $score=score_opportunity($event['category'],$distance,$verification,isset($city['population'])?(int)$city['population']:null,$originBookings,$weekendPoints);
        $history=$observedMedian!==null?'; mediana recente entre reserva e check-in de '.$observedMedian.' dias':' ; ainda sem histórico suficiente de reservas para calibrar a antecedência';
        $historyPoints=origin_booking_points($originBookings);
        $cityHistory=$originBookings===null?'histórico de reserva por origem indisponível (0 de 15 pontos)':$originBookings.' reservas atribuídas com origem nesta cidade nos últimos 24 meses ('.$historyPoints.' de 15 pontos de histórico)';
        $weekendWhy=$weekendContext!==null?'; '.$weekendContext.' ('.$weekendPoints.' de 5 pontos de janela)':'';
        $sourceWhy=$verification==='national'?'calendário nacional':($verification==='verified'?'fonte do evento verificada':'confirme a fonte e a disponibilidade antes de investir');
        $reason=sprintf('Cidade a %.1f km do hotel; evento %s; preparação recomendada de %d dias%s%s; %s; %s.', $distance, $event['category']==='municipal'?'municipal':($event['category']==='hotel'?'de demanda hoteleira':'nacional'), $days, $history, $weekendWhy, $cityHistory, $sourceWhy);
        $insert->execute([$tenant,$hotelId,$event['id']??null,$city['name'],$city['state'],$event['name'],$event['date'],$distance,$score,$start->format('Y-m-d'),$days,$reason]); $count++;
    }
    return $count;
}
function discover_cities(int $tenant, int $hotelId): int {
    $q=db()->prepare('SELECT * FROM hotels WHERE tenant_id=? AND id=?'); $q->execute([$tenant,$hotelId]); $hotel=$q->fetch();
    if(!$hotel || $hotel['latitude']===null || $hotel['longitude']===null) throw new RuntimeException('Informe latitude e longitude do hotel antes de buscar cidades.');
    if(!function_exists('curl_init')) throw new RuntimeException('A extensão cURL é necessária para consultar o OpenStreetMap.');
    $radius=(int)$hotel['radius_km']*1000; $lat=(float)$hotel['latitude']; $lon=(float)$hotel['longitude'];
    $query='[out:json][timeout:25];(node["place"~"city|town|village"](around:'.$radius.','.$lat.','.$lon.');way["place"~"city|town|village"](around:'.$radius.','.$lat.','.$lon.');relation["place"~"city|town|village"](around:'.$radius.','.$lat.','.$lon.'););out center tags;';
    $ch=curl_init('https://overpass-api.de/api/interpreter'); curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(['data'=>$query]),CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>35,CURLOPT_HTTPHEADER=>['User-Agent: PubliStation/1.0 (hotel marketing platform)']]); $body=curl_exec($ch); $error=curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
    if(!$body || $code>=400) throw new RuntimeException('Consulta de cidades indisponível. '.$error.' HTTP '.$code);
    $data=json_decode($body,true); if(!is_array($data['elements']??null)) throw new RuntimeException('Resposta inválida da fonte geográfica.');
    $save=db()->prepare('INSERT INTO cities(tenant_id,hotel_id,name,state,latitude,longitude,distance_km,population,source) VALUES(?,?,?,?,?,?,?,?,\'overpass\') ON DUPLICATE KEY UPDATE latitude=VALUES(latitude),longitude=VALUES(longitude),distance_km=VALUES(distance_km),population=VALUES(population),source=VALUES(source)'); $n=0;
    foreach($data['elements'] as $el) {
        $tags=$el['tags']??[]; $name=trim((string)($tags['name:pt']??$tags['name']??'')); if($name==='') continue;
        $clat=(float)($el['lat']??$el['center']['lat']??0); $clon=(float)($el['lon']??$el['center']['lon']??0); if(!$clat||!$clon) continue;
        $dist=distance_km($lat,$lon,$clat,$clon); if($dist>(int)$hotel['radius_km']) continue;
        $state=brazil_state_code((string)($tags['is_in:state_code']??$tags['addr:state']??$tags['is_in:state']??''))??'??'; $populationText=preg_replace('/\D/','',(string)($tags['population']??'')); $population=$populationText!==''?(int)$populationText:null; $save->execute([$tenant,$hotelId,$name,$state,$clat,$clon,$dist,$population]); $n++;
    }
    $base=db()->prepare('INSERT INTO cities(tenant_id,hotel_id,name,state,latitude,longitude,distance_km,source) VALUES(?,?,?,?,?,?,0,\'hotel\') ON DUPLICATE KEY UPDATE latitude=VALUES(latitude),longitude=VALUES(longitude),distance_km=0'); $base->execute([$tenant,$hotelId,$hotel['city'],$hotel['state'],$hotel['latitude'],$hotel['longitude']]);
    return $n;
}
