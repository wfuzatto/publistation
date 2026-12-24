<?php
declare(strict_types=1);
if($_SERVER['REQUEST_METHOD']==='GET') {
    header('Content-Type: application/json');
    if(!str_starts_with((string)($_SERVER['HTTP_AUTHORIZATION']??''),'Bearer ')) { http_response_code(401); echo '{"error":"missing_token"}'; exit; }
    $path=parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH);
    if($path==='/v1/events') { echo '{"data":[],"next_after_id":"0","has_more":false}'; exit; }
    if($path==='/v1/jobs/123') { echo '{"id":"123","status":"done","response":"{\"messages\":[{\"id\":\"wamid.mock\"}]}"}'; exit; }
    http_response_code(404); echo '{"error":"not_found"}'; exit;
}
if($_SERVER['REQUEST_METHOD']!=='POST'||($_SERVER['REQUEST_URI']??'')!=='/v1/messages') { http_response_code(404); exit; }
$auth=(string)($_SERVER['HTTP_AUTHORIZATION']??''); $key=(string)($_SERVER['HTTP_IDEMPOTENCY_KEY']??''); $payload=json_decode((string)file_get_contents('php://input'),true);
file_put_contents(sys_get_temp_dir().'/publistation-mock-requests.jsonl',json_encode(['auth'=>str_starts_with($auth,'Bearer '),'idempotency'=>$key!=='','type'=>$payload['type']??null,'template'=>$payload['template']['name']??null,'component_count'=>count($payload['template']['components']??[])],JSON_UNESCAPED_SLASHES).PHP_EOL,FILE_APPEND|LOCK_EX);
if(!str_starts_with($auth,'Bearer ')||$key===''||($payload['type']??'')!=='template') { http_response_code(422); header('Content-Type: application/json'); echo '{"error":"mock_validation_failed"}'; exit; }
if(($payload['template']['name']??'')==='qa_tracking') {
    $text=(string)($payload['template']['components'][0]['parameters'][0]['text']??'');
    if(!str_contains($text,'campaign_link=') || str_contains($text,'{campaign_link}')) { http_response_code(422); header('Content-Type: application/json'); echo '{"error":"missing_tracking_link"}'; exit; }
}
http_response_code(202); header('Content-Type: application/json'); echo json_encode(['job_id'=>'mock-'.substr(hash('sha256',$key),0,12),'status'=>'queued']);
