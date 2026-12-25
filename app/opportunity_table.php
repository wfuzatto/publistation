<?php
declare(strict_types=1);
?>
<div class="panel">
<div class="panel-head"><div><h2>Oportunidades recomendadas</h2>
<p>Hospedagem em <strong><?=h($hotel['city'])?> / <?=h($hotel['state'])?></strong>. A origem indica onde estão os potenciais hóspedes.</p></div></div>
<p class="fine">As 150 recomendações mais próximas do início de campanha aparecem abaixo. O local da ocasião pode ser diferente da origem do público.</p>
<?php if(!$rows): ?><div class="empty"><strong>Nenhuma oportunidade calculada ainda</strong><p>Recalcule o radar para gerar as recomendações.</p></div>
<?php else: ?><div class="table-wrap"><table><thead><tr><th>Ocasião e data</th><th>Local ou abrangência</th><th>Origem do público</th><th>Distância</th><th>Início da campanha</th><th>Antecedência</th><th>Potencial</th></tr></thead><tbody>
<?php foreach($rows as $o): ?><tr>
<td><strong><?=h($o['event_name'])?></strong><small class="cell-sub"><?=date('d/m/Y',strtotime($o['event_date']))?></small></td>
<td><?=h(opportunity_occasion_label($o))?></td>
<td><?=h($o['city_name'])?> / <?=h($o['state']==='??'?'UF não identificada':$o['state'])?></td>
<td><?=number_format((float)$o['distance_km'],1,',','.')?> km</td>
<td><strong><?=date('d/m/Y',strtotime($o['campaign_start']))?></strong></td>
<td><?=(int)$o['lead_days']?> dias</td><td><span class="score"><?=(int)$o['score']?></span></td></tr>
<tr class="detail-row"><td colspan="7"><?=h($o['rationale'])?>
<?php if(role_allows_action($user['role'],'save_campaign') && brazil_state_code((string)$o['state'])!==null): ?>
<a class="text-link" href="?page=campaigns&amp;opportunity_id=<?=(int)$o['id']?>">Criar campanha para este público →</a> ·
<a class="text-link" href="?page=ai&amp;opportunity_id=<?=(int)$o['id']?>">Criar com IA →</a><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
