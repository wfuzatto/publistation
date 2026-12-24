<?php
declare(strict_types=1);

// Search topics are deliberately open to results outside these examples through "geral".
function radar_topics(): array {
    return [
        'general'=>['Geral','eventos programação agenda cidade'],
        'culture'=>['Cultura e artes','festival cultura teatro exposição museu cinema'],
        'music'=>['Música e entretenimento','show concerto música festa festival'],
        'sport'=>['Esporte','campeonato corrida torneio competição esporte'],
        'religion'=>['Religião e peregrinação','romaria festa religiosa peregrinação santuário'],
        'business'=>['Negócios e congressos','congresso feira negócios convenção seminário'],
        'education'=>['Educação e ciência','encontro acadêmico congresso ciência universidade'],
        'food'=>['Gastronomia','festival gastronômico feira gastronomia vinho'],
        'nature'=>['Natureza e turismo','trilha ecoturismo aventura festival turismo'],
        'community'=>['Comunidade e governo','evento público encontro municipal celebração'],
        'infrastructure'=>['Infraestrutura e serviços','obra inauguração hospital aeroporto transporte'],
        'health'=>['Saúde e assistência','congresso saúde atendimento hospital campanha saúde'],
        'other'=>['Outros','']
    ];
}
function radar_valid_date(?string $value): ?string {
    if(!$value || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/D',$value)) return null;
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    return $d && $d->format('Y-m-d')===$value ? $value : null;
}
function radar_source_url(string $url): ?string {
    if(strlen($url)>500 || !filter_var($url,FILTER_VALIDATE_URL)) return null;
    $p=parse_url($url);
    if(!$p || !in_array(strtolower($p['scheme']??''),['http','https'],true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return null;
    parse_str($p['query']??'',$query);
    foreach(array_keys($query) as $key) if(str_starts_with(strtolower((string)$key),'utm_') || in_array(strtolower((string)$key),['fbclid','gclid'],true)) unset($query[$key]);
    ksort($query);
    return strtolower($p['scheme']).'://'.strtolower($p['host']).(isset($p['port'])?':'.$p['port']:'').($p['path']??'/').($query?'?'.http_build_query($query):'');
}
function radar_classify_topic(string $text,string $fallback='other'): string {
    $text=normalized_city_key($text);
    $patterns=[
        'sport'=>'corrida|campeonato|torneio|maratona|esport|futebol',
        'religion'=>'romaria|religios|peregrina|santuario|padroeir',
        'food'=>'gastronom|vinicola|vinho|culinaria',
        'music'=>'show|concerto|musica|cantor',
        'culture'=>'cultura|teatro|exposicao|museu|cinema|artes',
        'business'=>'congresso|convenção|convencao|negocios|feira|seminario',
        'education'=>'universidade|academico|ciencia|educacao',
        'nature'=>'ecoturismo|trilha|aventura|turismo',
        'infrastructure'=>'inauguracao|infraestrutura|aeroporto|transporte|obra',
        'health'=>'hospital|saude|assistencia',
        'community'=>'prefeitura|comunidade|municipal'
    ];
    foreach($patterns as $topic=>$pattern) if(preg_match('/'.$pattern.'/u',$text)) return $topic;
    return isset(radar_topics()[$fallback])?$fallback:'other';
}
function radar_search_query(string $city,string $state,string $kind,int $index): string {
    $topics=radar_topics(); $keys=array_keys($topics);
    // "other" is a manual classification, while "general" covers unlisted subjects.
    $keys=array_values(array_filter($keys,static fn($k)=>$k!=='other'));
    $topic=$keys[$index%count($keys)];
    $location=$city.' '.$state;
    if($kind==='news') {
        $terms=$topic==='general'?'notícias locais visitantes turistas delegações movimento hospedagem':radar_topics()[$topic][1].' notícias visitantes';
        return $location.' '.$terms;
    }
    return $location.' '.radar_topics()[$topic][1].' programação datas '.date('Y').' '.((int)date('Y')+1);
}
function radar_event_window(string $text): array {
    $text=mb_strtolower($text,'UTF-8'); $months=['janeiro'=>1,'fevereiro'=>2,'março'=>3,'marco'=>3,'abril'=>4,'maio'=>5,'junho'=>6,
        'julho'=>7,'agosto'=>8,'setembro'=>9,'outubro'=>10,'novembro'=>11,'dezembro'=>12];
    if(preg_match('/\b(\d{1,2})\s*(?:a|até|e|[-–])\s*(\d{1,2})\s+de\s+('.implode('|',array_keys($months)).')\s+de\s+(\d{4})\b/u',$text,$m)) {
        $y=(int)$m[4]; $month=$months[$m[3]]; $a=(int)$m[1]; $b=(int)$m[2];
        if(checkdate($month,$a,$y)&&checkdate($month,$b,$y)&&$b>=$a)
            return [sprintf('%04d-%02d-%02d',$y,$month,$a),sprintf('%04d-%02d-%02d',$y,$month,$b)];
    }
    $dates=[];
    if(preg_match_all('/\b(\d{4})-(\d{2})-(\d{2})\b|\b(\d{1,2})\/(\d{1,2})\/(\d{4})\b|\b(\d{1,2})\s+de\s+('.implode('|',array_keys($months)).')\s+de\s+(\d{4})\b/u',$text,$matches,PREG_SET_ORDER)) {
        foreach($matches as $m) {
            if(!empty($m[1])) [$y,$month,$day]=[(int)$m[1],(int)$m[2],(int)$m[3]];
            elseif(!empty($m[4])) [$y,$month,$day]=[(int)$m[6],(int)$m[5],(int)$m[4]];
            else [$y,$month,$day]=[(int)$m[9],$months[$m[8]],(int)$m[7]];
            if(checkdate($month,$day,$y)) $dates[]=sprintf('%04d-%02d-%02d',$y,$month,$day);
        }
    }
    $dates=array_values(array_unique($dates));
    return count($dates)===1?[$dates[0],$dates[0]]:[null,null];
}
function radar_search_results(string $key,string $city,string $state,string $kind,int $index): array {
    if($key==='' || !function_exists('curl_init')) throw new RuntimeException('Configure a chave Brave Search e a extensão cURL.');
    $base=$kind==='news'?envv('BRAVE_NEWS_SEARCH_URL','https://api.search.brave.com/res/v1/news/search'):envv('BRAVE_SEARCH_URL','https://api.search.brave.com/res/v1/web/search');
    $params=['q'=>radar_search_query($city,$state,$kind,$index),'country'=>'BR','search_lang'=>'pt-br','count'=>10,'safesearch'=>'moderate'];
    if($kind==='news') $params['freshness']='pm';
    $ch=curl_init($base.'?'.http_build_query($params));
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>5,
        CURLOPT_HTTPHEADER=>['Accept: application/json','X-Subscription-Token: '.$key,'User-Agent: PubliStation/1.0']]);
    $raw=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
    $data=is_string($raw)?json_decode($raw,true):null;
    if($code!==200 || !is_array($data)) throw new RuntimeException('Pesquisa de radar falhou. HTTP '.$code.'.');
    $results=$kind==='news'?($data['results']??[]):($data['web']['results']??[]);
    return is_array($results)?$results:[];
}
function radar_candidates(array $results,string $city,string $kind,int $index): array {
    $cityKey=normalized_city_key($city); $out=[];
    $keys=array_values(array_filter(array_keys(radar_topics()),static fn($k)=>$k!=='other'));
    $fallback=$keys[$index%count($keys)];
    foreach($results as $row) {
        if(!is_array($row)) continue;
        $title=trim(strip_tags((string)($row['title']??'')));
        $snippet=trim(strip_tags((string)($row['description']??'')));
        $url=radar_source_url((string)($row['url']??''));
        $text=$title.' '.$snippet;
        if($title==='' || !$url || $cityKey==='' || !str_contains(' '.normalized_city_key($text).' ',' '.$cityKey.' ')) continue;
        $published=null;
        if($kind==='news' && preg_match('/\A(\d{4}-\d{2}-\d{2})/',(string)($row['page_age']??''),$m)) $published=radar_valid_date($m[1]);
        if($published && $published>date('Y-m-d')) $published=null;
        [$start,$end]=$kind==='event'?radar_event_window($text):[null,null];
        $out[$url]=['title'=>mb_substr($title,0,180),'url'=>$url,'snippet'=>mb_substr($snippet,0,1000),
            'published_on'=>$published,'starts_on'=>$start,'ends_on'=>$end,'topic'=>radar_classify_topic($text,$fallback)];
    }
    return array_values($out);
}
function radar_source_hash(string $url,string $city,string $state,string $scope,string $kind): string {
    return hash('sha256',implode('|',[$url,normalized_city_key($city),$state,$scope,$kind]));
}
function plan_radar_discovery(int $tenant,int $maxCities=10,bool $requestNow=false): int {
    $pdo=db(); $q=$pdo->prepare('SELECT id,city,state FROM hotels WHERE tenant_id=? ORDER BY id LIMIT 1'); $q->execute([$tenant]); $hotel=$q->fetch();
    if(!$hotel || !brazil_state_code((string)$hotel['state'])) throw new RuntimeException('Cadastre o hotel e a UF antes de pesquisar.');
    $maxCities=max(1,min(100,$maxCities));
    $q=$pdo->prepare('SELECT c.name,c.state,c.distance_km,c.population FROM cities c JOIN hotels h ON h.id=c.hotel_id AND h.tenant_id=c.tenant_id
        WHERE c.tenant_id=? AND c.hotel_id=? AND c.distance_km<=h.radius_km ORDER BY c.distance_km');
    $q->execute([$tenant,$hotel['id']]);
    $cities=prioritize_cities($q->fetchAll(),booking_origin_counts($tenant),$maxCities);
    $places=[[(string)$hotel['city'],(string)$hotel['state'],'destination']];
    foreach($cities as $city) if(brazil_state_code((string)$city['state']) && !(normalized_city_key($city['name'])===normalized_city_key($hotel['city']) && $city['state']===$hotel['state']))
        $places[]=[(string)$city['name'],(string)$city['state'],'origin'];
    $own=!$pdo->inTransaction(); if($own) $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE radar_discovery_jobs SET enabled=0,manual_requested=0 WHERE tenant_id=? AND hotel_id=?')->execute([$tenant,$hotel['id']]);
        $q=$pdo->prepare("INSERT INTO radar_discovery_jobs(tenant_id,hotel_id,city_name,state,scope,kind,next_run_at,manual_requested)
            VALUES(?,?,?,?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE enabled=1,
            next_run_at=IF(VALUES(manual_requested)=1,NOW(),next_run_at),manual_requested=VALUES(manual_requested)");
        $count=0;
        foreach($places as [$city,$state,$scope]) foreach(['event','news'] as $kind) {
            $q->execute([$tenant,$hotel['id'],$city,$state,$scope,$kind,$requestNow?1:0]); $count++;
        }
        $pdo->prepare('UPDATE radar_discovery_settings SET planned_at=NOW(),last_error=NULL WHERE tenant_id=?')->execute([$tenant]);
        if($own) $pdo->commit();
        return $count;
    } catch(Throwable $e) { if($own && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function run_radar_discovery_worker(int $limit=1,?callable $search=null,?int $onlyTenant=null): array {
    $pdo=db(); $limit=max(1,min(5,$limit)); $search??='radar_search_results';
    $filter=$onlyTenant!==null?' AND tenant_id='.(int)$onlyTenant:'';
    $q=$pdo->query("SELECT tenant_id,max_cities FROM radar_discovery_settings WHERE enabled=1 AND (planned_at IS NULL OR planned_at<DATE_SUB(NOW(),INTERVAL 1 DAY))".$filter." ORDER BY COALESCE(planned_at,'1970-01-01') LIMIT 10");
    foreach($q->fetchAll() as $setting) {
        try { plan_radar_discovery((int)$setting['tenant_id'],(int)$setting['max_cities']); }
        catch(Throwable) {
            $pdo->prepare('UPDATE radar_discovery_settings SET planned_at=NOW(),last_error=? WHERE tenant_id=?')
                ->execute(['Não foi possível planejar buscas. Confira o cadastro do hotel.', $setting['tenant_id']]);
        }
    }
    $filter=$onlyTenant!==null?' AND j.tenant_id='.(int)$onlyTenant:'';
    $q=$pdo->query("SELECT j.* FROM radar_discovery_jobs j LEFT JOIN radar_discovery_settings s ON s.tenant_id=j.tenant_id
        WHERE j.enabled=1 AND (s.enabled=1 OR j.manual_requested=1) AND j.next_run_at<=NOW()
        AND (j.claimed_at IS NULL OR j.claimed_at<DATE_SUB(NOW(),INTERVAL 20 MINUTE))".$filter." ORDER BY j.next_run_at,j.id LIMIT ".$limit);
    $done=0; $failed=0; $added=0;
    foreach($q->fetchAll() as $job) {
        $claim=$pdo->prepare("UPDATE radar_discovery_jobs SET claimed_at=NOW(),attempts=attempts+1 WHERE id=? AND tenant_id=? AND (claimed_at IS NULL OR claimed_at<DATE_SUB(NOW(),INTERVAL 20 MINUTE))");
        $claim->execute([$job['id'],$job['tenant_id']]); if($claim->rowCount()!==1) continue;
        try {
            $tenant=(int)$job['tenant_id']; $key=secret_decrypt(setting_get($tenant,'brave_api_key'));
            $results=$search($key,$job['city_name'],$job['state'],$job['kind'],(int)$job['topic_index']);
            $candidates=radar_candidates($results,$job['city_name'],$job['kind'],(int)$job['topic_index']);
            $pdo->beginTransaction();
            $insert=$pdo->prepare("INSERT INTO radar_signals(tenant_id,hotel_id,city_name,state,scope,kind,topic,title,source_url,source_hash,source_fingerprint,source_snippet,published_on,starts_on,ends_on,last_seen_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE last_seen_at=NOW()");
            $existing=$pdo->prepare('SELECT id,source_fingerprint FROM radar_signals WHERE tenant_id=? AND hotel_id=? AND source_hash=? FOR UPDATE');
            $change=$pdo->prepare("UPDATE radar_signals SET source_fingerprint=?,title=?,source_snippet=?,published_on=?,starts_on=?,ends_on=?,
                review_status='needs_review',source_changed_at=NOW() WHERE tenant_id=? AND id=?");
            foreach($candidates as $item) {
                $hash=radar_source_hash($item['url'],$job['city_name'],$job['state'],$job['scope'],$job['kind']);
                $fingerprint=hash('sha256',json_encode([$item['title'],$item['published_on'],$item['starts_on'],$item['ends_on']],JSON_THROW_ON_ERROR));
                $insert->execute([$tenant,$job['hotel_id'],$job['city_name'],$job['state'],$job['scope'],$job['kind'],$item['topic'],$item['title'],$item['url'],
                    $hash,$fingerprint,$item['snippet'],$item['published_on'],$item['starts_on'],$item['ends_on']]);
                if($insert->rowCount()===1) { $added++; continue; }
                $existing->execute([$tenant,$job['hotel_id'],$hash]); $old=$existing->fetch();
                if($old && $old['source_fingerprint']!==null && !hash_equals($old['source_fingerprint'],$fingerprint)) {
                    $change->execute([$fingerprint,$item['title'],$item['snippet'],$item['published_on'],$item['starts_on'],$item['ends_on'],$tenant,$old['id']]);
                    $pdo->prepare("DELETE FROM opportunities WHERE tenant_id=? AND radar_signal_id=? AND status='suggested'")->execute([$tenant,$old['id']]);
                    mark_opportunities_dirty($tenant);
                }
            }
            $pdo->prepare("UPDATE radar_discovery_jobs SET topic_index=topic_index+1,claimed_at=NULL,manual_requested=0,last_success_at=NOW(),last_error=NULL,
                next_run_at=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE id=? AND tenant_id=?")->execute([$job['id'],$tenant]);
            $pdo->commit(); $done++;
        } catch(Throwable $e) {
            if($pdo->inTransaction()) $pdo->rollBack();
            $pdo->prepare("UPDATE radar_discovery_jobs SET claimed_at=NULL,manual_requested=0,last_error=?,next_run_at=DATE_ADD(NOW(),INTERVAL 1 HOUR) WHERE id=? AND tenant_id=?")
                ->execute([mb_substr($e->getMessage(),0,300),$job['id'],$job['tenant_id']]); $failed++;
        }
    }
    return ['completed'=>$done,'failed'=>$failed,'candidates'=>$added];
}
function radar_signal_lead_days(string $kind,string $topic,float $distance): int {
    if($kind==='news') return $distance>150?10:5;
    $base=match($topic) {'business','education'=>45,'sport','religion','music'=>35,default=>28};
    return min(90,$base+($distance>250?14:($distance>100?7:0)));
}
function save_radar_signal_review(int $tenant,int $id,array $input): void {
    $pdo=db(); $q=$pdo->prepare('SELECT id FROM radar_signals WHERE tenant_id=? AND id=?'); $q->execute([$tenant,$id]);
    if(!$q->fetchColumn()) throw new RuntimeException('Sinal não encontrado neste espaço.');
    $status=(string)($input['review_status']??''); $topic=(string)($input['topic']??'other');
    if(!in_array($status,['needs_review','approved','dismissed'],true) || !isset(radar_topics()[$topic])) throw new RuntimeException('Revisão inválida.');
    $start=radar_valid_date((string)($input['starts_on']??'')); $end=radar_valid_date((string)($input['ends_on']??''));
    $impact=(int)($input['impact_level']??0); $reason=trim((string)($input['impact_reason']??''));
    if(mb_strlen($reason)>500 || $impact<0 || $impact>5) throw new RuntimeException('Confira impacto e justificativa.');
    if($status==='approved' && (!$start || !$end || $end<$start || $end<date('Y-m-d') || $impact<1 || $reason===''))
        throw new RuntimeException('Para aprovar, informe período vigente, impacto de 1 a 5 e justificativa.');
    $q=$pdo->prepare('UPDATE radar_signals SET topic=?,starts_on=?,ends_on=?,impact_level=?,impact_reason=?,review_status=?,reviewed_at=NOW() WHERE tenant_id=? AND id=?');
    $q->execute([$topic,$start,$end,$impact,$reason?:null,$status,$tenant,$id]);
    $pdo->prepare("DELETE FROM opportunities WHERE tenant_id=? AND radar_signal_id=? AND status='suggested'")->execute([$tenant,$id]);
    mark_opportunities_dirty($tenant);
}
function configure_radar_discovery(int $tenant,bool $enabled,int $maxCities,bool $now=false): int {
    $maxCities=max(1,min(100,$maxCities));
    if(($enabled || $now) && secret_decrypt(setting_get($tenant,'brave_api_key'))==='')
        throw new RuntimeException('Configure a chave Brave em Integrações antes de pesquisar.');
    $pdo=db();
    $q=$pdo->prepare('INSERT INTO radar_discovery_settings(tenant_id,enabled,max_cities) VALUES(?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),max_cities=VALUES(max_cities)');
    $q->execute([$tenant,$enabled?1:0,$maxCities]);
    if(!$enabled && !$now) {
        $pdo->prepare('UPDATE radar_discovery_jobs SET manual_requested=0 WHERE tenant_id=?')->execute([$tenant]);
        return 0;
    }
    return plan_radar_discovery($tenant,$maxCities,$now);
}
function add_manual_radar_signal(int $tenant,array $input): int {
    $pdo=db(); $q=$pdo->prepare('SELECT id,city,state FROM hotels WHERE tenant_id=? ORDER BY id LIMIT 1'); $q->execute([$tenant]); $hotel=$q->fetch();
    if(!$hotel) throw new RuntimeException('Hotel não encontrado.');
    $city=trim((string)($input['city_name']??'')); $state=brazil_state_code((string)($input['state']??''));
    $scope=(string)($input['scope']??''); $kind=(string)($input['kind']??''); $topic=(string)($input['topic']??'other');
    $title=trim((string)($input['title']??'')); $url=radar_source_url(trim((string)($input['source_url']??'')));
    if(!$state || !$city || mb_strlen($city)>120 || !$title || mb_strlen($title)>180 || !$url ||
       !in_array($scope,['origin','destination'],true) || !in_array($kind,['event','news'],true) || !isset(radar_topics()[$topic]))
        throw new RuntimeException('Confira cidade, tipo, categoria, título e URL da fonte.');
    if($scope==='destination' && (normalized_city_key($city)!==normalized_city_key($hotel['city']) || $state!==$hotel['state']))
        throw new RuntimeException('O destino deve corresponder à cidade do hotel.');
    if($scope==='origin') {
        $q=$pdo->prepare('SELECT name FROM cities WHERE tenant_id=? AND hotel_id=? AND state=?'); $q->execute([$tenant,$hotel['id'],$state]);
        $matches=array_filter($q->fetchAll(PDO::FETCH_COLUMN),static fn($name)=>normalized_city_key($name)===normalized_city_key($city));
        if(!$matches) throw new RuntimeException('Cadastre a cidade de origem no radar primeiro.');
    }
    $hash=radar_source_hash($url,$city,$state,$scope,$kind);
    $q=$pdo->prepare('INSERT INTO radar_signals(tenant_id,hotel_id,city_name,state,scope,kind,topic,title,source_url,source_hash,last_seen_at) VALUES(?,?,?,?,?,?,?,?,?,?,NOW())');
    try { $q->execute([$tenant,$hotel['id'],$city,$state,$scope,$kind,$topic,$title,$url,$hash]); }
    catch(PDOException $e) { if((int)($e->errorInfo[1]??0)===1062) throw new RuntimeException('Esta fonte já está cadastrada para a cidade.'); throw $e; }
    return (int)$pdo->lastInsertId();
}
