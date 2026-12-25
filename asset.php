<?php
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
$id=(int)($_GET['id']??0); $pdo=db(); $asset=false;
if($id>0) {
    $tenant=tenant_id();
    if($tenant) { $q=$pdo->prepare('SELECT mime,bytes FROM ai_assets WHERE id=? AND tenant_id=?'); $q->execute([$id,$tenant]); $asset=$q->fetch(); }
    if(!$asset) {
        $q=$pdo->prepare('SELECT a.mime,a.bytes FROM ai_assets a JOIN landing_pages p ON p.tenant_id=a.tenant_id AND p.hero_asset_id=a.id WHERE a.id=? AND a.approved=1 AND p.active=1 LIMIT 1');
        $q->execute([$id]); $asset=$q->fetch();
    }
}
if(!$asset || !in_array($asset['mime'],['image/png','image/jpeg','image/webp','image/svg+xml'],true)) { http_response_code(404); exit; }
header('Content-Type: '.$asset['mime']); header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src data:; sandbox");
if(isset($_GET['download']) && tenant_id()>0) {
    $q=$pdo->prepare('SELECT variant FROM ai_assets WHERE id=? AND tenant_id=?'); $q->execute([$id,tenant_id()]); $variant=$q->fetchColumn();
    if($variant) {
        $ext=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp','image/svg+xml'=>'svg'][$asset['mime']];
        header('Content-Disposition: attachment; filename="campanha-'.(int)$id.'.'.$ext.'"');
    }
}
header('Cache-Control: private, max-age=300'); echo $asset['bytes'];
