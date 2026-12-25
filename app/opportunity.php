<?php
declare(strict_types=1);
require_once __DIR__.'/radar_discovery.php';

function computus_easter(int $year): DateTimeImmutable {
    $a=$year%19; $b=intdiv($year,100); $c=$year%100; $d=intdiv($b,4); $e=$b%4;
    $f=intdiv($b+8,25); $g=intdiv($b-$f+1,3); $h=(19*$a+$b-$d-$g+15)%30;
    $i=intdiv($c,4); $k=$c%4; $l=(32+2*$e+2*$i-$h-$k)%7;
    $m=intdiv($a+11*$h+22*$l,451); $n=$h+$l-7*$m+114;
    return date_at($year,intdiv($n,31),($n%31)+1);
}
function date_at(int $year, int $month, int $day): DateTimeImmutable { return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day)); }
function nth_weekday(int $year, int $month, int $weekday, int $nth): DateTimeImmutable {
    $d=date_at($year,$month,1); $offset=($weekday-(int)$d->format('w')+7)%7; return $d->modify('+'.($offset+7*($nth-1)).' days');
}
function annual_events(int $year): array {
    $e=computus_easter($year); $events=[];
    $add=static function(string $name, DateTimeImmutable $date, string $category='national') use (&$events): void { $events[]=['name'=>$name,'date'=>$date->format('Y-m-d'),'category'=>$category]; };
    foreach ([[1,1,'Confraternização Universal'],[4,21,'Tiradentes'],[5,1,'Dia do Trabalho'],[9,7,'Independência do Brasil'],[10,12,'Nossa Senhora Aparecida'],[11,2,'Finados'],[11,15,'Proclamação da República'],[11,20,'Dia da Consciência Negra'],[12,25,'Natal']] as [$m,$d,$name]) $add($name,date_at($year,$m,$d));
    $add('Carnaval',$e->modify('-47 days'),'hotel'); $add('Sexta-feira Santa',$e->modify('-2 days'),'hotel'); $add('Páscoa',$e,'hotel'); $add('Corpus Christi',$e->modify('+60 days'),'hotel');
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
function booking_origin_counts(int $tenant): array {
    $q=db()->prepare("SELECT l.origin_city,COUNT(*) booking_count FROM bookings b JOIN leads l ON l.id=b.lead_id AND l.tenant_id=b.tenant_id WHERE b.tenant_id=? AND b.created_at>=DATE_SUB(NOW(),INTERVAL 24 MONTH) AND l.origin_city IS NOT NULL AND TRIM(l.origin_city)<>'' GROUP BY l.origin_city");
    $q->execute([$tenant]); $counts=[];
    foreach($q->fetchAll() as $row) { [$city,$state]=split_city_origin((string)$row['origin_city']); $key=normalized_city_key($city).($state!==null?'|'.$state:''); if($key!=='') $counts[$key]=($counts[$key]??0)+(int)$row['booking_count']; }
    return $counts;
}
function booking_count_for_city(array $history,string $city,string $state): ?int {
    $key=normalized_city_key($city);
    if($key==='') return null;
    $specific=$key.'|'.strtoupper($state);
    return isset($history[$specific])||isset($history[$key]) ? (int)($history[$specific]??0)+(int)($history[$key]??0) : null;
}
function prioritize_cities(array $cities,array $history,?int $limit): array {
    if($limit===null) return $cities;
    usort($cities,static function(array $a,array $b) use($history): int {
        $score=static fn(array $c): int => score_opportunity('municipal',(float)$c['distance_km'],'needs_review',isset($c['population'])?(int)$c['population']:null,booking_count_for_city($history,(string)$c['name'],(string)($c['state']??'')));
        return ($score($b)<=>$score($a)) ?: ((float)$a['distance_km']<=>(float)$b['distance_km']);
    });
    return array_slice($cities,0,max(1,min(500,$limit)));
}
function enqueue_municipal_searches(int $tenant,int $hotelId,int $year,?int $maxCities=null,?int $refreshDays=null): int {
    $nowYear=(int)date('Y'); if($year<$nowYear||$year>$nowYear+2) throw new RuntimeException('O ano da pesquisa deve estar entre este ano e os próximos dois.');
    $pdo=db(); $hotel=$pdo->prepare('SELECT radius_km FROM hotels WHERE tenant_id=? AND id=?'); $hotel->execute([$tenant,$hotelId]); $radius=$hotel->fetchColumn(); if($radius===false) throw new RuntimeException('Hotel não encontrado para este espaço.');
    $q=$pdo->prepare("SELECT id,name,state,distance_km,population FROM cities WHERE tenant_id=? AND hotel_id=? AND state<>'??' AND distance_km<=? ORDER BY distance_km"); $q->execute([$tenant,$hotelId,(int)$radius]); $cities=$q->fetchAll();
    if(!$cities) throw new RuntimeException('Não há cidades com UF identificada no raio. Revise ou adicione cidades manualmente.');
    if($maxCities!==null) $cities=prioritize_cities($cities,booking_origin_counts($tenant),$maxCities);
    $origin=$refreshDays===null?'manual':'automation';
    $insert=$pdo->prepare("INSERT INTO municipal_search_jobs(tenant_id,hotel_id,city_id,city_name,state,target_year,origin,status) VALUES(?,?,?,?,?,?,?,'queued') ON DUPLICATE KEY UPDATE city_name=VALUES(city_name),state=VALUES(state),queued_at=IF(status='cancelled',NOW(),queued_at),attempts=IF(status='cancelled',0,attempts),origin=IF(VALUES(origin)='manual', 'manual',origin),status=IF(status='cancelled','queued',status)");
    $stale=$refreshDays===null?"status='failed'":"(status='failed' AND (completed_at IS NULL OR completed_at<DATE_SUB(NOW(),INTERVAL 1 DAY))) OR (status='completed' AND completed_at<DATE_SUB(NOW(),INTERVAL ".max(1,min(365,$refreshDays))." DAY))";
    $retry=$pdo->prepare("UPDATE municipal_search_jobs SET status='queued',attempts=0,last_error=NULL,claimed_at=NULL,completed_at=NULL,queued_at=NOW() WHERE tenant_id=? AND hotel_id=? AND city_id=? AND target_year=? AND ($stale)");
    foreach($cities as $city) { $insert->execute([$tenant,$hotelId,(int)$city['id'],$city['name'],$city['state'],$year,$origin]); $retry->execute([$tenant,$hotelId,(int)$city['id'],$year]); }
    $pending=$pdo->prepare("SELECT COUNT(*) FROM municipal_search_jobs WHERE tenant_id=? AND hotel_id=? AND target_year=? AND status IN ('queued','processing')"); $pending->execute([$tenant,$hotelId,$year]); return (int)$pending->fetchColumn();
}
function run_municipal_search_worker(int $limit=1): array {
    $limit=max(1,min(10,$limit)); $pdo=db(); $pdo->exec("UPDATE municipal_search_jobs SET status='queued',claimed_at=NULL WHERE status='processing' AND claimed_at<DATE_SUB(NOW(),INTERVAL 20 MINUTE)");
    $pdo->exec("UPDATE municipal_search_jobs j LEFT JOIN opportunity_automation a ON a.tenant_id=j.tenant_id SET j.status='cancelled' WHERE j.status='queued' AND j.origin='automation' AND COALESCE(a.enabled,0)=0");
    $q=$pdo->query("SELECT id,tenant_id,hotel_id,city_id,city_name,state,target_year FROM municipal_search_jobs WHERE status='queued' ORDER BY queued_at,id LIMIT ".$limit); $jobs=$q->fetchAll(); $completed=0;$failed=0;$candidatesTotal=0;
    foreach($jobs as $job) {
        $claim=$pdo->prepare("UPDATE municipal_search_jobs SET status='processing',claimed_at=NOW(),attempts=attempts+1 WHERE id=? AND status='queued'"); $claim->execute([$job['id']]); if($claim->rowCount()!==1) continue;
        try {
            $apiKey=secret_decrypt(setting_get((int)$job['tenant_id'],'brave_api_key')); $candidates=search_municipal_holidays($apiKey,(string)$job['city_name'],(string)$job['state'],(int)$job['target_year']);
            $check=$pdo->prepare('SELECT id FROM events WHERE tenant_id=? AND hotel_id=? AND city_name=? AND event_date=? AND source_url=?');
            $insert=$pdo->prepare("INSERT INTO events(tenant_id,hotel_id,city_name,state,event_date,name,category,source_url,verification,source_snippet,discovery_query) VALUES(?,?,?,?,?,?,'municipal',?,'needs_review',?,?)"); $added=0;
            foreach($candidates as $candidate) { $check->execute([$job['tenant_id'],$job['hotel_id'],$job['city_name'],$candidate['date'],$candidate['url']]); if($check->fetchColumn()) continue; $insert->execute([$job['tenant_id'],$job['hotel_id'],$job['city_name'],$job['state'],$candidate['date'],$candidate['name'],$candidate['url'],$candidate['snippet'],'feriados municipais '.$job['city_name'].' '.$job['state'].' '.$job['target_year']]); $added++; }
            $done=$pdo->prepare("UPDATE municipal_search_jobs SET status='completed',last_error=NULL,claimed_at=NULL,completed_at=NOW() WHERE id=? AND tenant_id=?"); $done->execute([$job['id'],$job['tenant_id']]); if($added>0) mark_opportunities_dirty((int)$job['tenant_id']); $completed++;$candidatesTotal+=$added;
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
function split_city_origin(string $origin): array {
    $origin=trim($origin);
    if(preg_match('/^\s*(.+?)\s*(?:\/|,|\s-\s)\s*([a-z]{2})\s*$/iu',$origin,$match)) {
        $state=brazil_state_code($match[2]);
        if($state!==null) return [trim($match[1]),$state];
    }
    return [$origin,null];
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
function opportunity_occasion(array $event,array $hotel): ?array {
    $signal=$event['signal']??null;
    if($signal) return ['scope'=>$signal['scope'],'city'=>$signal['city_name'],'state'=>$signal['state'],'category'=>'signal_'.$signal['kind']];
    $category=(string)$event['category'];
    if($category==='municipal') return ['scope'=>'origin','city'=>$event['city']??null,'state'=>$event['state']??null,'category'=>$category];
    if($category==='hotel') {
        if(!empty($event['manual'])) {
            if(normalized_city_key((string)($event['city']??''))!==normalized_city_key((string)$hotel['city']) ||
                strtoupper((string)($event['state']??''))!==strtoupper((string)$hotel['state'])) return null;
            return ['scope'=>'destination','city'=>$hotel['city'],'state'=>$hotel['state'],'category'=>$category];
        }
        return ['scope'=>'seasonal','city'=>null,'state'=>null,'category'=>$category];
    }
    if(($event['scope']??'')==='state') return ['scope'=>'state','city'=>null,'state'=>$event['state']??$hotel['state'],'category'=>$category];
    return ['scope'=>'national','city'=>null,'state'=>null,'category'=>$category];
}
function opportunity_occasion_label(array $opportunity): string {
    $scope=(string)($opportunity['occasion_scope']??'unknown');
    $place=trim((string)($opportunity['occasion_city']??''));
    $state=trim((string)($opportunity['occasion_state']??''));
    $location=$place!==''?$place.($state!==''?' / '.$state:''):'';
    return match($scope) {
        'origin'=>'Sinal na origem'.($location!==''?' · '.$location:''),
        'destination'=>'Sinal no destino'.($location!==''?' · '.$location:''),
        'state'=>'Calendário estadual'.($state!==''?' · '.$state:''),
        'national'=>'Calendário nacional',
        'seasonal'=>'Data de interesse hoteleiro',
        default=>'Local da ocasião não identificado'
    };
}
function generate_opportunities(int $tenant, int $hotelId, ?int $maxCities=null, ?callable $calendarProvider=null): int {
    $pdo=db(); $q=$pdo->prepare('SELECT * FROM hotels WHERE tenant_id=? AND id=?'); $q->execute([$tenant,$hotelId]); $hotel=$q->fetch(); if(!$hotel) return 0;
    $cities=$pdo->prepare('SELECT * FROM cities WHERE tenant_id=? AND hotel_id=? ORDER BY distance_km'); $cities->execute([$tenant,$hotelId]); $cityRows=$cities->fetchAll();
    if(!$cityRows) $cityRows=[['name'=>$hotel['city'],'state'=>$hotel['state'],'distance_km'=>0,'population'=>null]];
    $cityRows=attach_census_population($cityRows);
    $bookingHistory=booking_origin_counts($tenant);
    $cityRows=prioritize_cities($cityRows,$bookingHistory,$maxCities);
    $from=new DateTimeImmutable('today'); $to=$from->modify('+15 months'); $events=[]; $observedMedian=observed_booking_median($tenant);
    $calendarProvider??='national_calendar_events';
    for($y=(int)$from->format('Y');$y<=(int)$to->format('Y');$y++) foreach($calendarProvider($y,(string)$hotel['state']) as $event) {
        $d=new DateTimeImmutable($event['date']); if($d >= $from && $d <= $to) $events[]=$event;
    }
    $q=$pdo->prepare("SELECT id,city_name,state,event_date,name,category,verification FROM events WHERE tenant_id=? AND hotel_id=? AND event_date BETWEEN ? AND ?");
    $q->execute([$tenant,$hotelId,$from->format('Y-m-d'),$to->format('Y-m-d')]);
    foreach($q->fetchAll() as $ev) $events[]=['id'=>(int)$ev['id'],'city'=>$ev['city_name'] ?: $hotel['city'],'state'=>$ev['state'] ?: $hotel['state'],'name'=>$ev['name'],'date'=>$ev['event_date'],'category'=>$ev['category'],'verification'=>$ev['verification'],'manual'=>true];
    $q=$pdo->prepare("SELECT * FROM radar_signals WHERE tenant_id=? AND hotel_id=? AND review_status='approved'
        AND starts_on IS NOT NULL AND ends_on>=? AND starts_on<=?");
    $q->execute([$tenant,$hotelId,$from->format('Y-m-d'),$to->format('Y-m-d')]);
    foreach($q->fetchAll() as $signal) $events[]=['name'=>$signal['title'],'date'=>max($from->format('Y-m-d'),$signal['starts_on']),
        'category'=>'signal_'.$signal['kind'],'verification'=>'verified','signal'=>$signal];
    $ownTransaction=!$pdo->inTransaction(); if($ownTransaction) $pdo->beginTransaction();
    try {
    $del=$pdo->prepare("DELETE FROM opportunities WHERE tenant_id=? AND hotel_id=? AND status='suggested'"); $del->execute([$tenant,$hotelId]);
    $insert=$pdo->prepare('INSERT INTO opportunities(tenant_id,hotel_id,event_id,city_name,state,event_name,event_date,distance_km,score,campaign_start,lead_days,rationale,radar_signal_id,occasion_scope,occasion_city,occasion_state,occasion_category) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'); $count=0;
    foreach($events as $event) foreach($cityRows as $city) {
        $occasion=opportunity_occasion($event,$hotel); if($occasion===null) continue;
        $signal=$event['signal']??null;
        if($signal && $signal['scope']==='origin' && (normalized_city_key($signal['city_name'])!==normalized_city_key($city['name']) || $signal['state']!==$city['state'])) continue;
        if($occasion['scope']==='state' && strtoupper((string)($city['state']??''))!==strtoupper((string)$occasion['state'])) continue;
        if($event['category']==='municipal' && isset($event['city']) && (normalized_city_key($event['city'])!==normalized_city_key($city['name']) || strtoupper((string)$event['state'])!==strtoupper((string)$city['state']))) continue;
        $distance=(float)$city['distance_km']; if($distance>(int)$hotel['radius_km']) continue;
        $verification=$event['verification'] ?? 'national';
        $days=$signal?radar_signal_lead_days($signal['kind'],$signal['topic'],$distance):calibrated_lead_days($event['category'],$distance,$observedMedian);
        $start=(new DateTimeImmutable($event['date']))->modify('-'.$days.' days');
        if($signal && $start<$from) $start=$from;
        $originBookings=booking_count_for_city($bookingHistory,(string)$city['name'],(string)$city['state']);
        $weekendContext=$signal?null:weekend_window_context((string)$event['date'],(string)$event['category']); $weekendPoints=$signal?0:weekend_opportunity_points((string)$event['date'],(string)$event['category']);
        $score=score_opportunity($event['category'],$distance,$verification,isset($city['population'])?(int)$city['population']:null,$originBookings,$weekendPoints);
        $history=$observedMedian!==null?'; mediana recente entre reserva e check-in de '.$observedMedian.' dias':' ; ainda sem histórico suficiente de reservas para calibrar a antecedência';
        $historyPoints=origin_booking_points($originBookings);
        $cityHistory=$originBookings===null?'histórico de reserva por origem indisponível (0 de 15 pontos)':$originBookings.' reservas atribuídas com origem nesta cidade nos últimos 24 meses ('.$historyPoints.' de 15 pontos de histórico)';
        $weekendWhy=$weekendContext!==null?'; '.$weekendContext.' ('.$weekendPoints.' de 5 pontos de janela)':'';
        $sourceWhy=$verification==='national'?'calendário nacional':($verification==='verified'?'fonte do evento verificada':'confirme a fonte e a disponibilidade antes de investir');
        $reason=sprintf('Público em %s/%s, a %.1f km do hotel em %s/%s. Preparação recomendada de %d dias%s%s; %s; %s.',
            $city['name'],$city['state'],$distance,$hotel['city'],$hotel['state'],$days,$history,$weekendWhy,$cityHistory,$sourceWhy);
        if($signal) {
            $score=max(0,min(100,$score+((int)$signal['impact_level']-3)*3));
            $reason=sprintf('Sinal de %s em %s/%s, impacto %d/5. %s. Fonte: %s. Antecedência sugerida de %d dias; %s.',
                $signal['kind']==='news'?'notícia':'evento',$signal['city_name'],$signal['state'],(int)$signal['impact_level'],
                $signal['impact_reason'],$signal['source_url'],$days,$cityHistory);
        }
        $insert->execute([$tenant,$hotelId,$event['id']??null,$city['name'],$city['state'],$event['name'],$event['date'],$distance,$score,$start->format('Y-m-d'),$days,$reason,$signal['id']??null,
            $occasion['scope'],$occasion['city'],$occasion['state'],$occasion['category']]); $count++;
    }
    if($ownTransaction) $pdo->commit();
    return $count;
    } catch(Throwable $e) { if($ownTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function municipality_reference(): array {
    static $rows=null; if($rows!==null) return $rows;
    $file=fopen(ROOT.'/data/municipalities.csv','rb');
    if(!$file) throw new RuntimeException('Cadastro municipal local indisponível.');
    try {
        $header=fgetcsv($file,0,',','"', '');
        if($header!==['ibge_code','name','state','latitude','longitude','population_2022']) throw new RuntimeException('Cadastro municipal local inválido.');
        $result=[]; $codes=[];
        while(($row=fgetcsv($file,0,',','"', ''))!==false) {
            if(count($row)!==6 || !preg_match('/^\\d{7}$/',$row[0]) || isset($codes[$row[0]]) || brazil_state_code($row[2])!==$row[2] || !is_numeric($row[3]) || !is_numeric($row[4]) || ($row[5]!==''&&!ctype_digit($row[5]))) throw new RuntimeException('Cadastro municipal local inválido.');
            [$code,$name,$state,$lat,$lon,$population]=$row; $lat=(float)$lat; $lon=(float)$lon;
            if($name==='' || $lat < -34 || $lat > 6 || $lon < -74 || $lon > -32) throw new RuntimeException('Coordenadas municipais inválidas.');
            $codes[$code]=true; $result[]=['ibge_code'=>$code,'name'=>$name,'state'=>$state,'latitude'=>$lat,'longitude'=>$lon,'population'=>$population===''?null:(int)$population];
        }
        if(count($result)<5500) throw new RuntimeException('Cadastro municipal local incompleto.');
        return $rows=$result;
    } finally { fclose($file); }
}
function attach_census_population(array $cities): array {
    static $index=null;
    if($index===null) {
        $index=[];
        foreach(municipality_reference() as $row) $index[normalized_city_key($row['name']).'|'.$row['state']]=$row;
    }
    foreach($cities as &$city) {
        $key=normalized_city_key((string)$city['name']).'|'.strtoupper((string)($city['state']??''));
        $reference=$index[$key]??null;
        $city['ibge_code']=$reference['ibge_code']??null;
        $city['census_population']=$reference['population']??null;
        if($city['census_population']!==null) $city['population']=$city['census_population'];
    }
    unset($city); return $cities;
}
function city_census_summary(array $cities,int $radius): array {
    $cities=attach_census_population($cities); $seen=[]; $total=0; $known=0; $within=0; $radiusTotal=0; $radiusKnown=0;
    foreach($cities as $city) {
        $key=normalized_city_key((string)$city['name']).'|'.strtoupper((string)($city['state']??''));
        if(isset($seen[$key])) continue;
        $seen[$key]=true;
        if((float)$city['distance_km']<=$radius) {
            $within++;
            if($city['census_population']!==null) { $radiusTotal+=(int)$city['census_population']; $radiusKnown++; }
        }
        if($city['census_population']!==null) { $total+=(int)$city['census_population']; $known++; }
    }
    return ['cities'=>$cities,'count'=>count($seen),'within_radius'=>$within,'known'=>$known,'missing'=>count($seen)-$known,
        'population_total'=>$known>0?$total:null,'radius_population_total'=>$radiusKnown>0?$radiusTotal:null,'radius_known'=>$radiusKnown];
}
function discover_cities(int $tenant, int $hotelId): int {
    $q=db()->prepare('SELECT * FROM hotels WHERE tenant_id=? AND id=?'); $q->execute([$tenant,$hotelId]); $hotel=$q->fetch();
    if(!$hotel || $hotel['latitude']===null || $hotel['longitude']===null) throw new RuntimeException('Informe latitude e longitude do hotel antes de buscar cidades.');
    $lat=(float)$hotel['latitude']; $lon=(float)$hotel['longitude']; $radius=(int)$hotel['radius_km'];
    $nearby=[];
    foreach(municipality_reference() as $city) {
        $distance=distance_km($lat,$lon,$city['latitude'],$city['longitude']);
        if($distance<=$radius) { $city['distance']=$distance; $nearby[]=$city; }
    }
    $pdo=db(); $ownTransaction=!$pdo->inTransaction(); if($ownTransaction) $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE cities SET source='municipal_stale' WHERE tenant_id=? AND hotel_id=? AND source IN ('overpass','municipal_ref')")->execute([$tenant,$hotelId]);
        $save=$pdo->prepare("INSERT INTO cities(tenant_id,hotel_id,name,state,latitude,longitude,distance_km,population,source) VALUES(?,?,?,?,?,?,?,?,'municipal_ref') ON DUPLICATE KEY UPDATE latitude=IF(source IN ('hotel','manual'),latitude,VALUES(latitude)),longitude=IF(source IN ('hotel','manual'),longitude,VALUES(longitude)),distance_km=IF(source IN ('hotel','manual'),distance_km,VALUES(distance_km)),population=IF(source IN ('hotel','manual'),population,VALUES(population)),source=IF(source IN ('hotel','manual'),source,'municipal_ref')");
        foreach($nearby as $city) $save->execute([$tenant,$hotelId,$city['name'],$city['state'],$city['latitude'],$city['longitude'],$city['distance'],$city['population']]);
        $pdo->prepare("DELETE FROM cities WHERE tenant_id=? AND hotel_id=? AND source='municipal_stale'")->execute([$tenant,$hotelId]);
        $base=$pdo->prepare("INSERT INTO cities(tenant_id,hotel_id,name,state,latitude,longitude,distance_km,source) VALUES(?,?,?,?,?,?,0,'hotel') ON DUPLICATE KEY UPDATE latitude=VALUES(latitude),longitude=VALUES(longitude),distance_km=0,source='hotel'");
        $base->execute([$tenant,$hotelId,$hotel['city'],$hotel['state'],$lat,$lon]);
        if($ownTransaction) $pdo->commit();
        return count($nearby);
    } catch(Throwable $e) { if($ownTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function configure_opportunity_automation(int $tenant,bool $enabled,int $maxCities): void {
    if($maxCities<1||$maxCities>500) throw new RuntimeException('Informe um limite entre 1 e 500 cidades.');
    $pdo=db();
    if($enabled) {
        $q=$pdo->prepare('SELECT latitude,longitude FROM hotels WHERE tenant_id=?'); $q->execute([$tenant]); $hotel=$q->fetch();
        if(!$hotel||$hotel['latitude']===null||$hotel['longitude']===null) throw new RuntimeException('Configure as coordenadas do hotel antes de ativar o robô.');
        if(secret_decrypt(setting_get($tenant,'brave_api_key'))==='') throw new RuntimeException('Configure a chave Brave Search antes de ativar as buscas municipais.');
    }
    $q=$pdo->prepare("INSERT INTO opportunity_automation(tenant_id,enabled,max_cities,next_run_at,needs_generation) VALUES(?,?,?,IF(?=1,NOW(),NULL),1) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),max_cities=VALUES(max_cities),next_run_at=IF(VALUES(enabled)=1,NOW(),NULL),needs_generation=1,last_error=NULL");
    $q->execute([$tenant,$enabled?1:0,$maxCities,$enabled?1:0]);
    $pdo->prepare("UPDATE municipal_search_jobs SET status='cancelled',claimed_at=NULL WHERE tenant_id=? AND origin='automation' AND status='queued'")->execute([$tenant]);
}
function mark_opportunities_dirty(int $tenant,bool $rediscover=false): void {
    $sql=$rediscover
        ? "UPDATE opportunity_automation SET needs_generation=1,last_city_discovery_at=NULL,next_run_at=NOW() WHERE tenant_id=? AND enabled=1"
        : "UPDATE opportunity_automation SET needs_generation=1 WHERE tenant_id=? AND enabled=1";
    $q=db()->prepare($sql); $q->execute([$tenant]);
}
function run_opportunity_automation_worker(int $limit=1,array $services=[],?int $onlyTenant=null): array {
    $pdo=db(); $limit=max(1,min(10,$limit));
    $due="enabled=1 AND (next_run_at IS NULL OR next_run_at<=NOW() OR (needs_generation=1 AND (last_generated_at IS NULL OR last_generated_at<=DATE_SUB(NOW(),INTERVAL 1 HOUR)))) AND (claimed_at IS NULL OR claimed_at<DATE_SUB(NOW(),INTERVAL 30 MINUTE))";
    if($onlyTenant!==null) $due.=' AND tenant_id='.(int)$onlyTenant;
    $discover=$services['discover']??'discover_cities'; $enqueue=$services['enqueue']??'enqueue_municipal_searches'; $generate=$services['generate']??'generate_opportunities';
    $rows=$pdo->query("SELECT tenant_id FROM opportunity_automation WHERE $due ORDER BY COALESCE(next_run_at,'1970-01-01'),tenant_id LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
    $completed=0; $failed=0; $claimed=0;
    foreach($rows as $tenantValue) {
        $tenant=(int)$tenantValue;
        $claim=$pdo->prepare("UPDATE opportunity_automation SET claimed_at=NOW(),last_started_at=NOW(),last_error=NULL,needs_generation=0 WHERE tenant_id=? AND $due");
        $claim->execute([$tenant]); if($claim->rowCount()!==1) continue; $claimed++;
        $errors=[]; $generated=false;
        try {
            $q=$pdo->prepare("SELECT a.max_cities,a.last_city_discovery_at,(a.last_city_discovery_at IS NULL OR a.last_city_discovery_at<DATE_SUB(NOW(),INTERVAL 30 DAY)) refresh_cities,h.id hotel_id FROM opportunity_automation a JOIN hotels h ON h.tenant_id=a.tenant_id WHERE a.tenant_id=? AND a.enabled=1");
            $q->execute([$tenant]); $config=$q->fetch();
            if(!$config) { $pdo->prepare('UPDATE opportunity_automation SET claimed_at=NULL WHERE tenant_id=?')->execute([$tenant]); continue; }
            $hotel=(int)$config['hotel_id']; $maxCities=(int)$config['max_cities']; $citiesReady=$config['last_city_discovery_at']!==null;
            $enabled=static function() use($pdo,$tenant): bool { $q=$pdo->prepare('SELECT enabled FROM opportunity_automation WHERE tenant_id=?'); $q->execute([$tenant]); return (bool)$q->fetchColumn(); };
            if((bool)$config['refresh_cities'] && $enabled()) {
                try {
                    $discover($tenant,$hotel);
                    $pdo->prepare('UPDATE opportunity_automation SET last_city_discovery_at=NOW() WHERE tenant_id=?')->execute([$tenant]); $citiesReady=true;
                } catch(Throwable $e) { $errors[]='Cidades: '.$e->getMessage(); }
            }
            if($enabled() && $citiesReady) {
                try {
                    if(secret_decrypt(setting_get($tenant,'brave_api_key'))==='') throw new RuntimeException('Configure a chave Brave Search.');
                    $lastYear=(int)(new DateTimeImmutable('today'))->modify('+15 months')->format('Y');
                    for($year=(int)date('Y');$year<=$lastYear;$year++) $enqueue($tenant,$hotel,$year,$maxCities,30);
                } catch(Throwable $e) { $errors[]='Feriados: '.$e->getMessage(); }
            }
            if($enabled() && $citiesReady) {
                try { $generate($tenant,$hotel,$maxCities); $generated=true; }
                catch(Throwable $e) { $errors[]='Radar: '.$e->getMessage(); }
            }
        } catch(Throwable $e) { $errors[]='Agendamento: '.$e->getMessage(); }
        $message=mb_substr(implode(' · ',$errors),0,500);
        $interval=$errors?'INTERVAL 1 HOUR':'INTERVAL 1 DAY';
        $finish=$pdo->prepare("UPDATE opportunity_automation SET claimed_at=NULL,last_error=?,next_run_at=DATE_ADD(NOW(),$interval),last_generated_at=IF(?=1,NOW(),last_generated_at),last_completed_at=IF(?=1,NOW(),last_completed_at) WHERE tenant_id=? AND enabled=1");
        $finish->execute([$message?:null,$generated?1:0,$errors?0:1,$tenant]);
        if($errors) $failed++; else $completed++;
    }
    return ['claimed'=>$claimed,'completed'=>$completed,'failed'=>$failed];
}
