<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['method'=>$_SERVER['REQUEST_METHOD']??'','get'=>$_GET,'post'=>$_POST],JSON_UNESCAPED_SLASHES);
