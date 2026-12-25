<?php
declare(strict_types=1);
require_once __DIR__.'/ai_campaigns.php';
$canEdit=role_allows_action((string)$user['role'],'ai_create');
$canSettings=role_allows_action((string)$user['role'],'ai_settings');
$planId=(int)($_GET['plan_id']??0); $plan=null; $content=[]; $cities=[];
if($planId) {
    try { $plan=ai_plan($tid,$planId); $content=ai_decode($plan['content_json']); $cities=ai_decode($plan['cities_json']); }
    catch(RuntimeException $e) { $planId=0; }
}
function ai_form(string $action,int $id=0,bool $upload=false): void {
    echo '<form method="post" class="form-grid"'.($upload?' enctype="multipart/form-data"':'').'><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="action" value="'.h($action).'"><input type="hidden" name="plan_id" value="'.$id.'">';
}
function ai_city_text(array $cities): string {
    return implode("\n",array_map(static fn($c)=>$c['city'].' / '.$c['state'],$cities));
}
$labels=['name'=>'Nome da campanha','objective'=>'Objetivo','strategy'=>'Estratégia e justificativa','offer'=>'Oferta a confirmar',
    'subject'=>'Assunto inicial','email'=>'E-mail inicial','subject_alt'=>'Assunto alternativo A/B','email_alt'=>'E-mail alternativo A/B','follow_subject'=>'Assunto de acompanhamento','follow_email'=>'E-mail de acompanhamento',
    'whatsapp_copy'=>'Sugestão de WhatsApp','landing_headline'=>'Título da landing page','landing_body'=>'Descrição da landing page',
    'landing_cta'=>'Botão da landing page','art_prompt'=>'Direção da arte','art_title'=>'Título da arte','art_subtitle'=>'Subtítulo da arte'];
$statusLabels=['queued'=>'Na fila','art_pending'=>'Preparando arte','refining'=>'Ajustando conteúdo','review'=>'Em revisão','failed'=>'Falha',
    'approved'=>'Aprovada','active'=>'Ativa','paused'=>'Pausada','completed'=>'Concluída'];
?>
<div class="toolbar"><a class="button outline" href="?page=ai">Todas as campanhas de IA</a><span class="muted">Produção com revisão humana e público por cidade.</span></div>
<?php if($plan): ?>
<section class="panel"><div class="panel-head"><div><h2><?=h($content['name']??'Campanha #'.$planId)?></h2><p><?=h($statusLabels[$plan['status']]??$plan['status'])?> · revisão <?= (int)$plan['revision']?> · <?=h($plan['origin']==='proactive'?'Radar proativo':'Solicitação manual')?></p></div></div>
<p><strong>Pedido</strong> <?=nl2br(h($plan['brief']))?></p>
<?php if($plan['last_error']): ?><div class="alert error"><?=h($plan['last_error'])?></div><?php endif; ?>
<?php if($plan['asset_id']): ?><img class="ai-preview" src="asset.php?id=<?=(int)$plan['asset_id']?>" alt="Prévia da arte"><?php endif; ?>
<?php if($plan['asset_id']):
$q=$pdo->prepare('SELECT id,variant FROM ai_assets WHERE tenant_id=? AND plan_id=? AND parent_id=? ORDER BY variant'); $q->execute([$tid,$planId,$plan['asset_id']]); ?>
<div class="ai-variants"><?php foreach($q->fetchAll() as $variant): ?><div><img src="asset.php?id=<?=(int)$variant['id']?>" alt="Arte <?=h($variant['variant'])?>"><a class="text-link" href="asset.php?id=<?=(int)$variant['id']?>&amp;download=1"><?=h($variant['variant'])?> · baixar</a></div><?php endforeach; ?></div>
<a class="text-link" href="asset.php?id=<?=(int)$plan['asset_id']?>&amp;download=1">Baixar arte principal</a><?php endif; ?>
<?php if($plan['status']==='failed' && $canEdit): ai_form('ai_retry',$planId); ?><label class="check"><input type="checkbox" required> Conferi o consumo antes de repetir a tarefa.</label><button class="button outline">Tentar novamente</button></form><?php endif; ?>
<?php if($plan['status']==='review' && $canEdit): ?>
<h3>Editar estratégia e materiais</h3>
<?php ai_form('ai_save',$planId); ?>
<label>Cidades de origem do público, uma por linha<textarea name="cities" rows="4" required><?=h(ai_city_text($cities))?></textarea></label>
<?php foreach($labels as $key=>$label): ?><label><?=h($label)?><textarea name="content[<?=h($key)?>]" rows="<?=in_array($key,['email','follow_email','landing_body','strategy'],true)?5:2?>" required><?=h($content[$key]??'')?></textarea></label><?php endforeach; ?>
<button class="button primary">Salvar e recalcular público</button></form>
<details><summary>Pedir ajustes ao agente</summary><?php ai_form('ai_refine',$planId); ?><label>O que deve mudar?<textarea name="request" maxlength="2000" required></textarea></label><button class="button outline">Solicitar nova versão</button></form></details>
<details><summary>Atualizar arte</summary><?php ai_form('ai_art',$planId); ?><p>O modo de arte configurado pode consumir créditos da OpenAI.</p><button class="button outline">Gerar novamente</button></form>
<?php ai_form('ai_art_upload',$planId,true); ?><label>Ou enviar arte PNG, JPEG ou WebP até 4 MB<input type="file" name="image" accept="image/png,image/jpeg,image/webp" required></label><button class="button outline">Usar esta arte</button></form></details>
<?php endif; ?>
</section>
<section class="panel"><h2>Público selecionado</h2><p>Contatos consentidos, com cidade e UF compatíveis e pontuação mínima de 45. A elegibilidade é conferida novamente antes do envio.</p>
<?php if($plan['status']==='review' && $canEdit): ai_form('ai_refresh',$planId); ?><button class="button outline">Atualizar lista</button></form><?php endif; ?>
<?php
$limit=50; $pageNo=max(1,(int)($_GET['p']??1)); $offset=($pageNo-1)*$limit;
$q=$pdo->prepare('SELECT COUNT(*) total,COALESCE(SUM(included),0) included FROM ai_audience WHERE tenant_id=? AND plan_id=?'); $q->execute([$tid,$planId]); $count=$q->fetch();
$q=$pdo->prepare("SELECT a.*,l.name,l.origin_city,l.email,l.phone FROM ai_audience a JOIN leads l ON l.tenant_id=a.tenant_id AND l.id=a.lead_id WHERE a.tenant_id=? AND a.plan_id=? ORDER BY a.score DESC,a.lead_id LIMIT $limit OFFSET $offset");
$q->execute([$tid,$planId]); $audience=$q->fetchAll();
?>
<p><strong><?= (int)$count['included']?></strong> incluídos de <?= (int)$count['total']?> candidatos.</p>
<div class="table-wrap"><table><thead><tr><th>Contato</th><th>Cidade</th><th>Motivo</th><th>Seleção</th></tr></thead><tbody>
<?php foreach($audience as $lead): ?><tr><td><?=h($lead['name'])?><small class="cell-sub"><?=h($lead['email']?:$lead['phone'])?></small></td><td><?=h($lead['origin_city'])?></td><td><?= (int)$lead['score']?>/100 · <?=h($lead['reason'])?></td><td>
<?php if($plan['status']==='review' && $canEdit): ai_form('ai_include',$planId); ?><input type="hidden" name="lead_id" value="<?=(int)$lead['lead_id']?>"><?php if(!$lead['included']): ?><input type="hidden" name="included" value="1"><?php endif; ?><button class="button small outline"><?=$lead['included']?'Remover':'Incluir'?></button></form>
<?php else: ?><?=$lead['included']?'Incluído':'Excluído'?><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php if($pageNo>1): ?><a class="text-link" href="?page=ai&amp;plan_id=<?=$planId?>&amp;p=<?=$pageNo-1?>">Anterior</a><?php endif; ?>
<?php if($offset+$limit<(int)$count['total']): ?><a class="text-link" href="?page=ai&amp;plan_id=<?=$planId?>&amp;p=<?=$pageNo+1?>">Próxima</a><?php endif; ?>
</section>
<?php if($plan['status']==='review' && $canEdit): ?>
<section class="panel"><h2>Aprovar campanha</h2><p>A aprovação publica a landing page e prepara os canais. A ativação do envio é uma ação separada.</p>
<?php ai_form('ai_approve',$planId); ?>
<label class="check"><input type="checkbox" name="experiment"> Testar as duas versões do primeiro e-mail em grupos distribuídos pelo sistema.</label>
<label>Início do fluxo<input type="datetime-local" name="start_at" value="<?=h(date('Y-m-d\TH:i',max(time(),!empty($plan['start_at'])?strtotime($plan['start_at']):time())))?>" required></label>
<details><summary>WhatsApp opcional</summary><label>Nome do modelo aprovado pela Meta<input name="wa_name" maxlength="180" placeholder="nome_do_modelo"></label>
<label>Idioma<input name="wa_language" value="pt_BR"></label><label>Componentes JSON com {campaign_link} e, se permitido, {whatsapp_copy}<textarea name="wa_components" rows="3" placeholder='[{"type":"body","parameters":[{"type":"text","text":"{campaign_link}"}]}]'></textarea></label>
<label class="check"><input type="checkbox" name="wa_approved"> Confirmei que o modelo e os parâmetros correspondem ao aprovado pela Meta.</label></details>
<label class="check"><input type="checkbox" name="confirmed" required> Revisei conteúdo, oferta, arte e público.</label><button class="button primary">Aprovar materiais</button></form></section>
<?php endif; ?>
<?php if(in_array($plan['status'],['approved','active','paused','completed'],true)): ?>
<section class="panel"><h2>Execução</h2><p>Estado atual <?=h($statusLabels[$plan['status']])?>. O fluxo envia até duas mensagens de e-mail e, se configurado, um modelo WhatsApp, com intervalos de quatro dias.</p>
<?php if($canEdit && in_array($plan['status'],['approved','paused'],true)): ai_form('ai_activate',$planId); ?><label class="check"><input type="checkbox" name="confirmed" required> Autorizo a ativação do fluxo para o público aprovado.</label><button class="button primary">Ativar fluxo</button></form>
<?php elseif($canEdit && $plan['status']==='active'): ai_form('ai_pause',$planId); ?><button class="button outline">Pausar fluxo</button></form><?php endif; ?>
</section>
<?php $metrics=ai_metrics($tid,$planId); $q=$pdo->prepare('SELECT * FROM ai_insights WHERE tenant_id=? AND plan_id=? ORDER BY id DESC LIMIT 1'); $q->execute([$tid,$planId]); $insight=$q->fetch(); ?>
<section class="panel"><h2>Resultados e análises</h2><div class="metric-grid">
<?php foreach(['attributed_leads'=>'Leads atribuídos','attributed_bookings'=>'Reservas atribuídas','attributed_revenue'=>'Receita atribuída'] as $key=>$label): ?><article class="metric"><span><?=h($label)?></span><strong><?= $key==='attributed_revenue'?'R$ '.number_format($metrics[$key],2,',','.'):(int)$metrics[$key]?></strong></article><?php endforeach; ?></div>
<p><?=h($metrics['attribution_note'])?></p>
<div class="table-wrap"><table><thead><tr><th>Variante inicial</th><th>Enviados ou submetidos</th><th>Cliques únicos</th><th>Leads</th><th>Reservas</th><th>Receita</th></tr></thead><tbody>
<?php foreach($metrics['first_step_variants'] as $variant=>$v): ?><tr><td><?=h($variant)?></td><td><?=$v['sent_or_submitted']?></td><td><?=$v['unique_clicks']?></td><td><?=$v['leads']?></td><td><?=$v['bookings']?></td><td>R$ <?=number_format($v['revenue'],2,',','.')?></td></tr><?php endforeach; ?></tbody></table></div>
<p>Conversão da página <?= $metrics['landing_conversion_rate']===null?'sem dados':number_format($metrics['landing_conversion_rate']*100,1,',','.').'%'?> · Leads com reserva <?= $metrics['lead_to_booking_rate']===null?'sem dados':number_format($metrics['lead_to_booking_rate']*100,1,',','.').'%'?></p>
<details><summary>Dados e indicadores completos</summary><pre class="ai-data"><?=h(json_encode($metrics,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))?></pre></details>
<?php if($canEdit): ai_form('ai_costs',$planId); ?>
<?php foreach(['cost'=>'Custo total (R$)','media'=>'Custo de mídia incluído no total (R$)','contribution'=>'Margem de contribuição antes do marketing (R$)'] as $key=>$label): ?><label><?=h($label)?><input name="<?=$key?>" type="number" step="0.01" value="<?=h($plan[$key.'_cents']===null?'':number_format($plan[$key.'_cents']/100,2,'.',''))?>"></label><?php endforeach; ?>
<button class="button outline">Salvar custos</button></form>
<?php ai_form('ai_analysis',$planId); ?><button class="button primary">Gerar análise com IA</button></form><?php endif; ?>
<?php if($insight && $insight['analysis_json']): foreach(ai_decode($insight['analysis_json']) as $key=>$value): ?><h3><?=h(['observations'=>'Observações','hypotheses'=>'Hipóteses','recommendations'=>'Recomendações','limitations'=>'Limitações'][$key]??$key)?></h3><p><?=nl2br(h($value))?></p><?php endforeach; endif; ?>
<?php if($insight && !$insight['analysis_json']): ?><p>Este registro contém métricas. Consulte as tarefas para verificar a geração de análise por IA.</p><?php endif; ?>
</section>
<?php $q=$pdo->prepare("SELECT t.id,t.reason,t.status,l.name,l.origin_city FROM ai_tasks t JOIN leads l ON l.tenant_id=t.tenant_id AND l.id=t.lead_id WHERE t.tenant_id=? AND t.plan_id=? ORDER BY t.id DESC LIMIT 100"); $q->execute([$tid,$planId]); $tasks=$q->fetchAll(); ?>
<section class="panel"><h2>Tarefas comerciais</h2><p>Cliques na oferta interrompem o acompanhamento automático e criam uma tarefa para revisão da equipe. Verificadores de links também podem gerar cliques.</p>
<?php if(!$tasks): ?><p>Nenhuma tarefa registrada.</p><?php endif; ?>
<?php foreach($tasks as $task): ?><div class="inline-action"><span><strong><?=h($task['name'])?></strong> · <?=h($task['origin_city'])?> · <?=h($task['reason'])?> · <?=h($task['status'])?></span>
<?php if($canEdit && $task['status']==='open'): ai_form('ai_task_done',$planId); ?><input type="hidden" name="task_id" value="<?=(int)$task['id']?>"><button class="button small outline">Concluir</button></form><?php endif; ?></div><?php endforeach; ?></section>
<?php endif; ?>
<?php $q=$pdo->prepare('SELECT kind,status,last_error FROM ai_jobs WHERE tenant_id=? AND plan_id=? ORDER BY id'); $q->execute([$tid,$planId]); ?>
<section class="panel"><h2>Tarefas de IA</h2><?php foreach($q->fetchAll() as $job): ?><p><?=h($job['kind'])?> · <?=h($job['status'])?> <?=h($job['last_error'])?></p><?php endforeach; ?></section>
<?php else: ?>
<?php if($canEdit): ?>
<?php $oppId=(int)($_GET['opportunity_id']??0); $opp=null; if($oppId) { $q=$pdo->prepare('SELECT o.*,h.city hotel_city,h.state hotel_state FROM opportunities o JOIN hotels h ON h.id=o.hotel_id AND h.tenant_id=o.tenant_id WHERE o.tenant_id=? AND o.id=?'); $q->execute([$tid,$oppId]); $opp=$q->fetch(); } ?>
<section class="panel"><h2>Nova campanha</h2><p>Descreva a necessidade e indique as cidades de origem que deseja atingir.</p>
<?php ai_form('ai_create'); ?>
<input type="hidden" name="opportunity_id" value="<?= $opp?(int)$opp['id']:0 ?>">
<label>Necessidade ou briefing<textarea name="brief" rows="4" maxlength="3000" required><?=h($opp?'Divulgar a hospedagem em '.$opp['hotel_city'].' / '.$opp['hotel_state'].' para o público de '.$opp['city_name'].' / '.$opp['state'].' durante '.$opp['event_name'].' em '.$opp['event_date']:'')?></textarea></label>
<label>Cidades de origem, uma por linha<textarea name="cities" rows="3" placeholder="Campinas / SP" required><?=h($opp?$opp['city_name'].' / '.$opp['state']:'')?></textarea></label>
<button class="button primary">Solicitar campanha ao agente</button></form></section>
<?php endif; ?>
<section class="panel"><h2>Campanhas do agente</h2>
<?php $q=$pdo->prepare('SELECT id,content_json,status,origin,created_at FROM ai_plans WHERE tenant_id=? ORDER BY id DESC LIMIT 100'); $q->execute([$tid]); $plans=$q->fetchAll(); ?>
<?php if(!$plans): ?><p>Nenhuma campanha criada.</p><?php endif; ?>
<?php foreach($plans as $item): ?><p><a class="text-link" href="?page=ai&amp;plan_id=<?=(int)$item['id']?>"><?=h(ai_decode($item['content_json'])['name']??'Campanha #'.$item['id'])?></a> · <?=h($statusLabels[$item['status']]??$item['status'])?> · <?=h($item['created_at'])?></p><?php endforeach; ?>
</section>
<?php if($canSettings): ?>
<section class="panel"><h2>Configuração do agente</h2><p>A chave OpenAI é configurada em Configurações. O gateway Ollama é definido pelo operador da hospedagem.</p>
<?php ai_form('ai_settings'); ?>
<label>Provedor de texto<select name="provider"><?php foreach(['openai'=>'OpenAI','ollama'=>'Ollama'] as $v=>$label): ?><option value="<?=$v?>" <?=setting_get($tid,'ai_text_provider','openai')===$v?'selected':''?>><?=$label?></option><?php endforeach; ?></select></label>
<?php foreach(['ai_agent_openai_model'=>'Modelo OpenAI','ai_ollama_model'=>'Modelo Ollama','ai_image_model'=>'Modelo de imagem OpenAI'] as $key=>$label): ?><label><?=h($label)?><input name="<?=$key?>" value="<?=h(setting_get($tid,$key,$key==='ai_agent_openai_model'?'gpt-4o-mini':($key==='ai_image_model'?'gpt-image-1':'')))?>"></label><?php endforeach; ?>
<label>Arte<select name="art_mode"><option value="template" <?=setting_get($tid,'ai_art_mode','template')==='template'?'selected':''?>>Template com identidade do hotel</option><option value="openai" <?=setting_get($tid,'ai_art_mode')==='openai'?'selected':''?>>Gerar imagem com OpenAI</option></select></label>
<?php foreach(['ai_monthly_cents'=>['Limite mensal estimado em centavos','2000'],'ai_monthly_calls'=>['Máximo de chamadas por mês','50'],'ai_text_estimate_cents'=>['Reserva estimada por texto em centavos','25'],'ai_image_estimate_cents'=>['Reserva estimada por imagem em centavos','200'],'ai_min_score'=>['Pontuação mínima do radar','65']] as $key=>[$label,$default]): ?><label><?=h($label)?><input type="number" min="0" name="<?=$key?>" value="<?=h(setting_get($tid,$key,$default))?>" required></label><?php endforeach; ?>
<label>Cor da marca<input type="color" name="color" value="<?=h(setting_get($tid,'ai_brand_color','#164e63'))?>"></label>
<label>Tom da marca<textarea name="voice" maxlength="1000"><?=h(setting_get($tid,'ai_brand_voice','Comunicação acolhedora e objetiva.'))?></textarea></label>
<label class="check"><input type="checkbox" name="proactive" <?=setting_get($tid,'ai_proactive')==='1'?'checked':''?>> Criar propostas automaticamente a partir do radar, até uma por dia.</label>
<label class="check"><input type="checkbox" name="auto_analysis" <?=setting_get($tid,'ai_auto_analysis')==='1'?'checked':''?>> Gerar análises com IA até uma vez por semana por campanha, dentro do limite mensal.</label>
<button class="button primary">Salvar configuração</button></form>
<p>Os valores são reservas de controle interno. A cobrança real depende do provedor.</p>
<?php foreach(['photo'=>'Foto real do hotel até 4 MB','logo'=>'Logotipo até 4 MB'] as $kind=>$label): ai_form('ai_brand_upload',0,true); ?>
<input type="hidden" name="kind" value="<?=$kind?>"><label><?=h($label)?><input type="file" name="image" accept="image/png,image/jpeg,image/webp" required></label><button class="button outline">Salvar material</button></form><?php endforeach; ?>
</section>
<?php endif; ?>
<?php endif; ?>
