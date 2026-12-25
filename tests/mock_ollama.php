<?php
declare(strict_types=1);
header('Content-Type: application/json');
$body=json_decode((string)file_get_contents('php://input'),true);
if($_SERVER['REQUEST_METHOD']!=='POST' || parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)!=='/api/chat' ||
    !is_array($body['format']['properties']??null) || ($body['stream']??true)!==false) {
    http_response_code(400); echo '{"error":"invalid request"}'; exit;
}
$content=[];
foreach(array_keys($body['format']['properties']) as $field) $content[$field]='Texto de teste '.$field;
echo json_encode(['done'=>true,'done_reason'=>'stop','message'=>['role'=>'assistant','content'=>json_encode($content)],'prompt_eval_count'=>12,'eval_count'=>20]);
