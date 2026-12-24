<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/opportunity.php';
$web=envv('BRAVE_SEARCH_URL');
if(!preg_match('~\Ahttp://127\.0\.0\.1:[0-9]+/res/v1/web/search\z~D',$web)) throw new RuntimeException('Use o mock local.');
putenv('BRAVE_NEWS_SEARCH_URL='.str_replace('/web/search','/news/search',$web));
foreach(['event','news'] as $kind) {
    $rows=radar_search_results('qa-token','Passa Quatro','MG',$kind,0);
    $candidates=radar_candidates($rows,'Passa Quatro',$kind,0);
    if(count($candidates)!==1 || ($kind==='event' && !$candidates[0]['starts_on']) ||
       ($kind==='news' && (!$candidates[0]['published_on'] || $candidates[0]['starts_on']!==null)))
        throw new RuntimeException('Falha na busca HTTP de '.$kind);
}
echo "PASS Brave web/news via HTTP local".PHP_EOL;
