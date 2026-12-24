# Radar de eventos e notícias

O radar pesquisa sinais públicos na cidade do hotel e nas cidades de origem cadastradas dentro do raio. Uma festa em Passa Quatro, um congresso, uma romaria ou uma notícia sobre a chegada de uma delegação podem gerar candidatos. O efeito comercial precisa ser conferido pela equipe.

## Cobertura e fontes

- A busca geral aceita assuntos fora das categorias previstas. A rotação também pesquisa cultura, música, esportes, religião, negócios, educação, gastronomia, natureza, comunidade, infraestrutura e saúde.
- Eventos usam a busca web da Brave. Notícias usam a busca de notícias com janela de 31 dias. Consulte a documentação de [Web Search](https://api-dashboard.search.brave.com/documentation/services/web-search) e [News Search](https://api-dashboard.search.brave.com/documentation/services/news-search).
- A cidade deve aparecer no título ou resumo. Homônimos e resultados incompletos exigem conferência. A busca não garante cobertura exaustiva de todas as fontes.
- O sistema guarda URL, resumo, cidade, abrangência, categoria e data de publicação quando fornecida. Uma data explícita de evento pode ser sugerida. A data da notícia nunca é usada automaticamente como período de demanda.
- A mesma URL é deduplicada por hotel, cidade, abrangência e tipo. Mudanças no título, data publicada ou período extraído devolvem o sinal pesquisado à revisão e removem sugestões antigas. A fonte pode ser cadastrada manualmente.

## Operação

1. Configure coordenadas, raio e chave Brave em Configurações. Descubra as cidades no radar.
2. Em **Oportunidades → Eventos e notícias locais**, escolha o limite de cidades e salve a automação ou enfileire uma busca manual.
3. O processador executa uma busca por ciclo. Cada par cidade/tipo alterna temas diariamente, conforme a disponibilidade da fila. A primeira rodada pode levar vários ciclos. As consultas consomem a cota do provedor.
4. Abra a fonte, confira local e datas e informe o período em que visitantes podem precisar de hospedagem. Avalie o impacto de 1 a 5 e registre a justificativa. Descarte notícias sem efeito positivo plausível, inclusive quando houver restrições de acesso.
5. Ao aprovar, o radar recalcula sugestões para as origens elegíveis. Sinais do destino afetam as origens no raio. Sinais de origem se limitam à cidade e UF correspondentes.

## Prioridade e antecedência

Notícias usam uma janela inicial de 5 dias, ou 10 dias para origens acima de 150 km. Eventos usam 28 dias como base, 35 para esporte, religião e música e 45 para negócios e educação. Distâncias acima de 100 km adicionam 7 dias, e acima de 250 km adicionam 14. O início sugerido não precede o dia atual. A justificativa registra a fonte, o impacto revisado e a cidade elegível.

Esses prazos são hipóteses operacionais. A equipe deve revisar disponibilidade, tarifa, público autorizado e potencial de estadia antes de executar uma campanha. A aprovação do sinal não envia mensagens.
