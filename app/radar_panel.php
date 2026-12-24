<?php
// Included from the opportunities page with $pdo, $tid, $hotel and $user.
$canRadar=in_array($user['role'],['owner','manager','marketer'],true);
$q=$pdo->prepare('SELECT * FROM radar_discovery_settings WHERE tenant_id=?'); $q->execute([$tid]);
$radarConfig=$q->fetch()?:['enabled'=>0,'max_cities'=>10];
$q=$pdo->prepare('SELECT COUNT(*) FROM radar_discovery_jobs j LEFT JOIN radar_discovery_settings s ON s.tenant_id=j.tenant_id WHERE j.tenant_id=? AND j.enabled=1 AND (j.manual_requested=1 OR (s.enabled=1 AND j.next_run_at<=NOW()))');
$q->execute([$tid]); $radarPending=(int)$q->fetchColumn();
$q=$pdo->prepare('SELECT city_name,kind,last_error FROM radar_discovery_jobs WHERE tenant_id=? AND last_error IS NOT NULL ORDER BY next_run_at DESC LIMIT 5');
$q->execute([$tid]); $radarErrors=$q->fetchAll();
$kindFilter=in_array($_GET['radar_kind']??'',['event','news'],true)?$_GET['radar_kind']:'';
$statusFilter=in_array($_GET['radar_status']??'',['needs_review','approved','dismissed'],true)?$_GET['radar_status']:'';
$where='tenant_id=?'; $args=[$tid];
if($kindFilter!=='') { $where.=' AND kind=?'; $args[]=$kindFilter; }
if($statusFilter!=='') { $where.=' AND review_status=?'; $args[]=$statusFilter; }
$q=$pdo->prepare("SELECT COUNT(*) FROM radar_signals WHERE $where"); $q->execute($args); $total=(int)$q->fetchColumn();
$pageNo=max(1,min(max(1,(int)ceil($total/25)),(int)($_GET['radar_page']??1))); $offset=($pageNo-1)*25;
$q=$pdo->prepare("SELECT * FROM radar_signals WHERE $where ORDER BY (review_status='needs_review') DESC,last_seen_at DESC,id DESC LIMIT 25 OFFSET $offset");
$q->execute($args); $signals=$q->fetchAll();
?>
<section class="panel">
<div class="panel-head"><div><h2>Eventos e notícias locais</h2><p>Fontes públicas da cidade do hotel e das cidades de origem no raio. Revise o efeito esperado sobre a demanda antes de aprovar.</p></div></div>
<p class="fine">Busca por categorias culturais, esportivas, religiosas, negócios, educação, gastronomia, turismo, saúde, infraestrutura, comunidade e assuntos gerais. Notícias usam a data de publicação como referência, quando disponível.</p>
<?php if($canRadar): ?>
<form method="post" class="inline-action">
<input type="hidden" name="_csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="save_radar_discovery">
<label class="check"><input type="checkbox" name="enabled" value="1" <?=$radarConfig['enabled']?'checked':''?>> Atualizar automaticamente</label>
<label>Máximo de cidades de origem<input type="number" name="max_cities" min="1" max="100" value="<?=h((string)$radarConfig['max_cities'])?>"></label>
<button class="button outline">Salvar buscas</button>
</form>
<form method="post" class="inline-action"><input type="hidden" name="_csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="request_radar_discovery"><button class="button outline">Enfileirar busca agora</button></form>
<p class="fine">Requer chave Brave em Integrações e processador ativo. Cada cidade recebe buscas de eventos e notícias com temas alternados diariamente. As consultas consomem a cota da chave.</p>
<details><summary>Adicionar fonte manualmente</summary>
<form method="post" class="form-grid">
<input type="hidden" name="_csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="add_radar_signal">
<?php field('Título','title'); field('Cidade','city_name',$hotel['city']); field('UF','state',$hotel['state']); ?>
<label>Tipo<select name="kind"><option value="event">Evento</option><option value="news">Notícia</option></select></label>
<label>Abrangência<select name="scope"><option value="destination">Destino do hotel</option><option value="origin">Cidade de origem cadastrada</option></select></label>
<label>Categoria<select name="topic"><?php foreach(radar_topics() as $key=>$topic): ?><option value="<?=h($key)?>"><?=h($topic[0])?></option><?php endforeach; ?></select></label>
<?php field('URL da fonte','source_url','','url','https://'); ?>
<button class="button primary">Adicionar para revisão</button></form></details>
<?php endif; ?>
<p class="fine">Automação <?=$radarConfig['enabled']?'ativa':'desativada'?> · <?=h((string)$radarPending)?> buscas pendentes ou vencidas · <?=h((string)$total)?> fontes no filtro.</p>
<?php if(!empty($radarConfig['last_error'])): ?><p class="alert error"><?=h($radarConfig['last_error'])?></p><?php endif; ?>
<?php foreach($radarErrors as $error): ?><p class="alert error"><?=h($error['city_name'])?> · <?=h($error['kind'])?> · <?=h($error['last_error'])?></p><?php endforeach; ?>
<form method="get" class="inline-action"><input type="hidden" name="page" value="opportunities">
<label>Tipo<select name="radar_kind"><option value="">Todos</option><option value="event" <?=$kindFilter==='event'?'selected':''?>>Eventos</option><option value="news" <?=$kindFilter==='news'?'selected':''?>>Notícias</option></select></label>
<label>Revisão<select name="radar_status"><option value="">Todas</option><?php foreach(['needs_review'=>'A revisar','approved'=>'Aprovadas','dismissed'=>'Descartadas'] as $key=>$label): ?><option value="<?=h($key)?>" <?=$statusFilter===$key?'selected':''?>><?=h($label)?></option><?php endforeach; ?></select></label>
<button class="button outline">Filtrar</button></form>
<?php if(!$signals): ?><div class="empty compact"><strong>Nenhuma fonte encontrada</strong><p>Enfileire uma busca ou adicione uma fonte manualmente.</p></div><?php endif; ?>
<?php foreach($signals as $signal): ?>
<article class="source-note"><div><strong><?=h($signal['title'])?></strong>
<p class="fine"><?=$signal['kind']==='news'?'Notícia':'Evento'?> · <?=h($signal['city_name'])?>/<?=h($signal['state'])?> · <?=$signal['scope']==='destination'?'Destino':'Origem'?> · <?=h(['needs_review'=>'A revisar','approved'=>'Aprovada','dismissed'=>'Descartada'][$signal['review_status']]??$signal['review_status'])?></p>
<?php if($signal['source_changed_at']): ?><p class="fine">Fonte alterada em <?=h($signal['source_changed_at'])?>.</p><?php endif; ?>
<?php if($signal['published_on']): ?><p class="fine">Publicação ou atualização <?=h($signal['published_on'])?></p><?php endif; ?>
<?php if($signal['source_snippet']): ?><p><?=h($signal['source_snippet'])?></p><?php endif; ?>
<a class="text-link" href="<?=h($signal['source_url'])?>" target="_blank" rel="noopener noreferrer">Consultar fonte ↗</a>
<?php if($canRadar): ?><details><summary>Revisar período e impacto</summary>
<form method="post" class="form-grid"><input type="hidden" name="_csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="review_radar_signal"><input type="hidden" name="signal_id" value="<?=h((string)$signal['id'])?>">
<label>Categoria<select name="topic"><?php foreach(radar_topics() as $key=>$topic): ?><option value="<?=h($key)?>" <?=$signal['topic']===$key?'selected':''?>><?=h($topic[0])?></option><?php endforeach; ?></select></label>
<label>Início do período de demanda<input type="date" name="starts_on" value="<?=h($signal['starts_on']??'')?>"></label>
<label>Fim do período de demanda<input type="date" name="ends_on" value="<?=h($signal['ends_on']??'')?>"></label>
<label>Impacto esperado<select name="impact_level"><option value="0">Não avaliado</option><?php for($i=1;$i<=5;$i++): ?><option value="<?=$i?>" <?=(int)$signal['impact_level']===$i?'selected':''?>><?=$i?> de 5</option><?php endfor; ?></select></label>
<label>Por que pode gerar estadias?<textarea name="impact_reason" maxlength="500" rows="3"><?=h($signal['impact_reason']??'')?></textarea></label>
<div class="campaign-foot"><button class="button primary" name="review_status" value="approved">Aprovar</button><button class="button outline" name="review_status" value="needs_review">Manter em revisão</button><button class="button outline" name="review_status" value="dismissed">Descartar</button></div>
</form></details><?php endif; ?></div></article>
<?php endforeach; ?>
<?php if($total>25): ?><div class="campaign-foot"><?php foreach(array_filter([$pageNo>1?$pageNo-1:0,$pageNo+1<=ceil($total/25)?$pageNo+1:0]) as $n): ?><a class="button outline" href="?<?=h(http_build_query(['page'=>'opportunities','radar_kind'=>$kindFilter,'radar_status'=>$statusFilter,'radar_page'=>$n]))?>">Página <?=$n?></a><?php endforeach; ?></div><?php endif; ?>
<p class="fine">Somente fontes aprovadas com período e impacto entram nas oportunidades. Notícias podem indicar queda de demanda ou restrições de acesso. Descarte esses casos.</p>
</section>
