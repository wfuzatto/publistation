<?php
declare(strict_types=1);
if(($_SERVER['HTTP_X_SUBSCRIPTION_TOKEN']??'')==='') { http_response_code(401); echo '{"error":"missing test token"}'; exit; }
$query=(string)($_GET['q']??'');
if(!preg_match('/(20\d{2})\b/',$query,$match)) { http_response_code(400); echo '{"error":"missing year"}'; exit; }
$year=(int)$match[1];
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['web'=>['results'=>[['title'=>'Calendário oficial de feriados municipais','url'=>'https://prefeitura.example.test/calendario','description'=>'Feriado municipal em 31 de dezembro de '.$year.'. Consulte o calendário oficial.']]]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
