<?php
declare(strict_types=1);
$census=city_census_summary($cities,(int)$hotel['radius_km']);
?>
<div class="city-census-summary">
    <div><strong><?=number_format($census['count'],0,',','.')?></strong><span>Municípios cadastrados</span></div>
    <div><strong><?=number_format($census['within_radius'],0,',','.')?></strong><span>No raio do hotel</span></div>
    <div><strong><?=$census['population_total']===null?'Sem dados':number_format($census['population_total'],0,',','.')?></strong><span>Habitantes no conjunto cadastrado</span></div>
    <?php if($census['within_radius']!==$census['count']): ?><div><strong><?=$census['radius_population_total']===null?'Sem dados':number_format($census['radius_population_total'],0,',','.')?></strong><span>Habitantes no raio · <?=$census['radius_known']?> com dado</span></div><?php endif; ?>
</div>
<p class="fine">População residente do <a href="https://www.ibge.gov.br/estatisticas/sociais/populacao/22827-censo-demografico/22827-censo-demografico-2022.html" target="_blank" rel="noopener noreferrer">Censo 2022 do IBGE</a>.
Cobertura <?=number_format($census['known'],0,',','.')?> de <?=number_format($census['count'],0,',','.')?> municípios.
<?php if($census['missing']): ?>O total soma apenas os municípios com dado disponível.<?php endif; ?></p>
<div class="table-wrap city-table"><table>
    <thead><tr><th>Cidade</th><th>UF</th><th>Distância</th><th>Habitantes · 2022</th><th>Cadastro</th></tr></thead>
    <tbody><?php foreach($census['cities'] as $c): ?>
        <tr><td><?=h($c['name'])?></td><td><?=h($c['state']==='??'?'UF não identificada':$c['state'])?></td>
        <td><?=number_format((float)$c['distance_km'],1,',','.')?> km</td>
        <td><?=$c['census_population']===null?'Sem dado no Censo':number_format($c['census_population'],0,',','.')?></td>
        <td><?=h(['hotel'=>'Cidade do hotel','municipal_ref'=>'IBGE / referência','manual'=>'Manual'][$c['source']]??$c['source'])?></td></tr>
    <?php endforeach; ?></tbody>
    <tfoot><tr><th colspan="3">Total de habitantes com dado</th><th><?=$census['population_total']===null?'Sem dados':number_format($census['population_total'],0,',','.')?></th><th></th></tr></tfoot>
</table></div>
