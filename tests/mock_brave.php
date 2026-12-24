<?php
declare(strict_types=1);
if(($_SERVER['HTTP_X_SUBSCRIPTION_TOKEN']??'')==='') { http_response_code(401); echo '{"error":"missing test token"}'; exit; }
$query=(string)($_GET['q']??'');
$path=parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH);
if(str_contains($query,'programação datas') || str_ends_with((string)$path,'/news/search')) {
    header('Content-Type: application/json; charset=utf-8');
    $date=date('Y-m-d',strtotime('+30 days'));
    $row=['title'=>'Passa Quatro recebe congresso','url'=>'https://example.test/congresso',
        'description'=>'Congresso em '.$date,'page_age'=>date('Y-m-d')];
    echo json_encode(str_ends_with((string)$path,'/news/search')?['results'=>[$row]]:['web'=>['results'=>[$row]]],JSON_UNESCAPED_UNICODE);
    exit;
}
if(!preg_match('/(20\d{2})\b/',$query,$match)) { http_response_code(400); echo '{"error":"missing year"}'; exit; }
$year=(int)$match[1];
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['web'=>['results'=>[['title'=>'Calendário oficial de feriados municipais','url'=>'https://prefeitura.example.test/calendario','description'=>'Feriado municipal em 31 de dezembro de '.$year.'. Consulte o calendário oficial.']]]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
