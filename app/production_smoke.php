<?php
declare(strict_types=1);

// Called only by authenticated worker endpoints. All test records are rolled back.
function production_smoke(): array {
    require_once __DIR__.'/campaigns.php';
    require_once __DIR__.'/landing_ai.php';
    require_once __DIR__.'/ai_campaigns.php';
    $pdo=db(); $checks=[]; $step='transaction';
    $previous=getenv('CAMPAIGN_DELIVERY_ENABLED');
    putenv('CAMPAIGN_DELIVERY_ENABLED=0');
    try {
        $pdo->beginTransaction();
        $step='tenant_isolation';
        $suffix=bin2hex(random_bytes(8));
        $q=$pdo->prepare('INSERT INTO tenants(name,slug) VALUES(?,?)');
        $q->execute(['Smoke A','smoke-a-'.$suffix]); $a=(int)$pdo->lastInsertId();
        $q->execute(['Smoke B','smoke-b-'.$suffix]); $b=(int)$pdo->lastInsertId();
        $q=$pdo->prepare('INSERT INTO hotels(tenant_id,name,city,state,latitude,longitude,radius_km) VALUES(?,?,?,?,?,?,?)');
        $q->execute([$a,'Smoke A','São Paulo','SP',-23.5505,-46.6333,10]); $hotel=(int)$pdo->lastInsertId();
        $q=$pdo->prepare("INSERT INTO leads(tenant_id,hotel_id,name,email,source,marketing_consent_at,unsubscribe_token) VALUES(?,?,?,?,'smoke',NOW(),?)");
        $q->execute([$a,$hotel,'Smoke lead','smoke@example.test',bin2hex(random_bytes(32))]); $lead=(int)$pdo->lastInsertId();
        $q=$pdo->prepare('SELECT COUNT(*) FROM leads WHERE tenant_id=? AND id=?'); $q->execute([$b,$lead]);
        if((int)$q->fetchColumn()!==0) throw new RuntimeException();
        $checks[]=$step;
        $step='opportunity_engine';
        $localCalendar=static fn(int $year,string $state): array => annual_events($year);
        if(discover_cities($a,$hotel)<1 || generate_opportunities($a,$hotel,3,$localCalendar)<1) throw new RuntimeException();
        $checks[]=$step;
        $step='city_market';
        $summary=city_census_summary([['name'=>'São Lourenço','state'=>'MG','distance_km'=>0]],10);
        $q=$pdo->prepare("SELECT COUNT(*) FROM opportunities WHERE tenant_id=? AND hotel_id=? AND occasion_scope IN ('seasonal','national','state','origin','destination')");
        $q->execute([$a,$hotel]);
        if($summary['population_total']!==44798 || (int)$q->fetchColumn()<1) throw new RuntimeException();
        $checks[]=$step;
        $step='ai_campaign_studio';
        $pdo->prepare("UPDATE leads SET origin_city='São Paulo / SP',stage='qualified' WHERE tenant_id=? AND id=?")->execute([$a,$lead]);
        $cities=ai_cities('São Paulo / SP');
        $q=$pdo->prepare("INSERT INTO ai_plans(tenant_id,request_key,brief,cities_json,status) VALUES(?,?,?,?,'review')");
        $q->execute([$a,hash('sha256',$suffix),'Smoke test',ai_json($cities)]); $planId=(int)$pdo->lastInsertId();
        $candidates=iterator_to_array(ai_lead_candidates($a,$cities)); $other=iterator_to_array(ai_lead_candidates($b,$cities));
        if(count($candidates)!==1 || $candidates[0]['id']!==$lead || count($other)!==0) throw new RuntimeException();
        $art=ai_brand_art($a,['art_title'=>'Smoke','art_subtitle'=>'Teste']);
        $asset=ai_asset_store($a,$planId,'Smoke','image/svg+xml',$art);
        if($asset<1 || ai_metrics($a,$planId)['attributed_bookings']!==0) throw new RuntimeException();
        $checks[]=$step;
        $step='radar_events_news';
        $signals=[];
        foreach(['event','news'] as $kind) {
            $id=add_manual_radar_signal($a,['city_name'=>'São Paulo','state'=>'SP','scope'=>'destination',
                'kind'=>$kind,'topic'=>'business','title'=>'Smoke '.$kind,'source_url'=>'https://example.test/smoke/'.$kind]);
            save_radar_signal_review($a,$id,['review_status'=>'approved','topic'=>'business',
                'starts_on'=>date('Y-m-d',strtotime('+30 days')),'ends_on'=>date('Y-m-d',strtotime('+32 days')),
                'impact_level'=>4,'impact_reason'=>'Smoke test de demanda']);
            $signals[]=$id;
        }
        generate_opportunities($a,$hotel,3,$localCalendar);
        $q=$pdo->prepare('SELECT COUNT(*) FROM opportunities WHERE tenant_id=? AND radar_signal_id=?');
        foreach($signals as $id) {
            $q->execute([$a,$id]); if((int)$q->fetchColumn()!==1) throw new RuntimeException();
            $q->execute([$b,$id]); if((int)$q->fetchColumn()!==0) throw new RuntimeException();
        }
        $checks[]=$step;
        $step='landing_draft';
        $draft=generate_landing_draft('Oferta de teste','','');
        $q=$pdo->prepare('INSERT INTO landing_pages(tenant_id,title,slug,headline,body,offer) VALUES(?,?,?,?,?,?)');
        $q->execute([$a,$draft['title'],$draft['slug'],$draft['headline'],$draft['body'],$draft['offer']]); $landing=(int)$pdo->lastInsertId();
        $checks[]=$step;
        $step='campaign_preview';
        $q=$pdo->prepare("INSERT INTO campaigns(tenant_id,name,channel,body,landing_page_id) VALUES(?,?,'email',?,?)");
        $q->execute([$a,'Smoke campaign','Smoke body',$landing]); $campaign=(int)$pdo->lastInsertId();
        $queued=queue_campaign($a,$campaign);
        if($queued['status']!=='preview'||$queued['count']!==1) throw new RuntimeException();
        $checks[]=$step;
        $step='attribution';
        $pdo->prepare("UPDATE deliveries SET status='submitted' WHERE tenant_id=? AND campaign_id=? AND lead_id=?")->execute([$a,$campaign,$lead]);
        $link=campaign_tracking_link(['tenant_id'=>$a,'campaign_id'=>$campaign,'landing_page_id'=>$landing],['lead_id'=>$lead]);
        parse_str((string)parse_url($link,PHP_URL_QUERY),$params);
        $reference=campaign_tracking_reference((string)($params['campaign_link']??''));
        if(!$reference||(int)$reference['lead_id']!==$lead) throw new RuntimeException();
        track_event($a,$draft['slug'],'campaign_click',$lead,$campaign);
        $pdo->prepare('INSERT INTO bookings(tenant_id,lead_id,reference_code,amount,source) VALUES(?,?,?,?,?)')->execute([$a,$lead,'smoke',1,'smoke']);
        $q=$pdo->prepare('SELECT COUNT(*) FROM bookings b JOIN leads l ON l.id=b.lead_id AND l.tenant_id=b.tenant_id WHERE b.tenant_id=? AND l.campaign_id=?');
        // A preview does not assign the lead to the campaign until it is captured through a link.
        $pdo->prepare('UPDATE leads SET campaign_id=? WHERE tenant_id=? AND id=?')->execute([$campaign,$a,$lead]);
        $q->execute([$a,$campaign]); if((int)$q->fetchColumn()!==1) throw new RuntimeException();
        $checks[]=$step;
        $pdo->rollBack();
        return ['ok'=>true,'checks'=>$checks,'rolled_back'=>true];
    } catch(Throwable) {
        if($pdo->inTransaction()) $pdo->rollBack();
        return ['ok'=>false,'failed_check'=>$step,'rolled_back'=>true];
    } finally {
        if($previous===false) putenv('CAMPAIGN_DELIVERY_ENABLED');
        else putenv('CAMPAIGN_DELIVERY_ENABLED='.$previous);
    }
}
