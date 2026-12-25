# Motor de oportunidades

## Origem do público e destino da hospedagem

A oferta sempre se refere ao hotel cadastrado e à sua cidade. A origem do público identifica o município onde o hotel pode prospectar hóspedes. A ocasião pode ocorrer na origem, no destino ou ter abrangência estadual, nacional ou sazonal. Réveillon, por exemplo, é um gatilho sazonal e não indica um evento na cidade de origem.

A área de prospecção mostra a quantidade de municípios cadastrados, quantos estão no raio e a população residente de cada município e do conjunto com dados disponíveis. A referência é o [Censo 2022 do IBGE](https://servicodados.ibge.gov.br/api/v3/agregados/4709/periodos/2022/variaveis/93?localidades=N6%5Ball%5D). O total não estima a quantidade de hóspedes ou de contatos consentidos. Municípios sem correspondência no Censo são sinalizados e ficam fora da soma.

O radar exibe separadamente o local ou a abrangência da ocasião e a origem do público. Recomendações antigas sem metadados suficientes podem aparecer como abrangência não identificada até o próximo recálculo.

## Responsabilidade no PubliStation

O motor de oportunidades é um módulo nativo do PubliStation, plataforma web multitenant. Cada cálculo é executado no contexto do tenant do hotel e usa dados restritos a ele. Sua unidade de análise é **tenant/hotel × cidade de origem × ocasião × datas da estadia**. A recomendação precisa explicar por que esse mercado, essas noites e esse prazo foram escolhidos.

O motor identifica uma oportunidade. O hotel confirma preço, oferta, estoque e condições, e aprova a campanha. Uma oportunidade promissora não significa que toda pessoa daquela cidade terá folga ou interesse.

## Fluxo operacional

1. Atualizar o catálogo de municípios e os pontos de referência geográficos.
2. Obter os municípios que caem no raio configurado a partir da localização do hotel. O recorte inicial usa distância Haversine em linha reta. Distância por estrada e tempo de viagem ficam como dimensões complementares.
3. Pesquisar calendários, leis e eventos em fontes oficiais registradas por município.
4. Extrair candidatos, classificar evidência e detectar alterações. Encaminhar conflitos para revisão.
5. Identificar cidades e públicos afetados por cada sinal.
6. Construir estadias candidatas em torno das folgas ou eventos.
7. Cruzar demanda, histórico de reservas, alcance, estoque, margem e custos.
8. Recomendar uma combinação com explicação, confiança da fonte e antecedência.
9. Registrar aceite, edição ou rejeição do hotel.
10. Acompanhar cotação, reserva, cancelamento, estadia, receita e margem.

## Busca de feriados municipais

### Fontes

- Usar geocódigos e referências territoriais municipais do [IBGE](https://www.ibge.gov.br/geociencias/todos-os-produtos-geociencias/15774-malhas.html).
- Registrar domínios municipais de legislação, diário oficial e turismo.
- Pesquisar domínios oficiais com município, UF, ano e termos como “feriados”, “calendário”, “lei” e “diário oficial”.
- Ler páginas HTML e PDFs. Aplicar OCR a documentos públicos digitalizados.
- Utilizar agendas comerciais, notícias e redes como pistas. Uma pista secundária, por si só, não confirma feriado.
- Guardar URL, página/artigo, autoridade/publicador, data da consulta, ano da validade, arquivo ou captura e histórico de alterações.

Os materiais oficiais consultados incluem calendário federal e portais municipais, sem comprovar uma base pública única que garanta a cobertura atualizada de todos os municípios. A busca precisa lidar com lacunas e revisão local. A lei federal reconhece feriados declarados localmente dentro dos limites legais. Calendários municipais também podem distinguir feriados e pontos facultativos. [Lei nº 9.093/1995](https://www.planalto.gov.br/ccivil_03/leis/l9093.htm) · [Exemplo oficial municipal](https://www.sjp.pr.gov.br/feriados/)

### Estados de evidência

| Estado | Uso |
| --- | --- |
| Confirmado | Fonte primária, município, tipo e vigência verificados. Pode entrar em oportunidade para aprovação do hotel. |
| Em revisão | Há documento ou página, mas existe conflito, atualização ou abrangência a confirmar. Não autorizar alegação categórica. |
| Não confirmado | Só há pista secundária ou não foi localizada fonte suficiente. Criar trabalho de cobertura. |
| Revogado ou expirado | A fonte anterior foi substituída ou não vale mais. Retirar ou recalcular recomendações afetadas. |

A falta de resultado numa pesquisa não deve ser interpretada como prova de que não existe feriado.

### Tipos de sinal e abrangência

- Feriado municipal na origem. Aplicar apenas a contatos com origem declarada ou validada naquele município.
- Feriado estadual na origem. Aplicar às cidades do estado abrangido.
- Feriado nacional. Avaliar as origens brasileiras alcançáveis.
- Ponto facultativo. Descrever o público ou setor da norma e indicar a possibilidade de folga. Não inferir folga geral.
- Feriado municipal no destino. Usar como contexto para conferir serviços e atrações locais, sem transferir a folga às cidades de origem.
- Evento no destino. Confirmar a edição, datas, local, realização e capacidade em fonte recente.
- Data comemorativa. Pode orientar conteúdo, mas não deve ser apresentada como feriado sem evidência legal.

Datas móveis são recalculadas a partir da regra legal e do ano aplicável. O registro conserva a norma de origem para permitir revisão.

## Seleção de cidades

A lista inicial aplica o raio de cada hotel e permite incluir ou excluir cidades manualmente, com justificativa. Município e CEP são dados diferentes. CEP ausente ou ambíguo não comprova município de origem.

Antes de ordenar, passar por filtros:

1. Cidade dentro do raio ou incluída explicitamente.
2. Sinal válido e aplicável à origem ou ao destino.
3. Estadia compatível com o perfil do hotel.
4. Estoque disponível nas noites candidatas.
5. Preço e margem dentro dos limites aprovados.
6. Público alcançável por canal autorizado ou investimento de aquisição disponível.

A oportunidade representa cidade × sinal × check-in/check-out. Consolidar sinais que apontem para as mesmas noites, preservando suas fontes. Examinar estoque e objetivo noite a noite. Uma única noite indisponível pode invalidar o pacote.

## Modelo-alvo de prioridade

Depois dos filtros, o modelo-alvo do hotel pode ordenar candidatos por índice. Os pesos abaixo são **hipóteses a validar no piloto** e ainda dependem de dados de estoque, margem e público alcançável:

| Dimensão | Peso de teste |
| --- | ---: |
| Histórico de reservas por cidade de origem | 25% |
| Necessidade de estoque | 25% |
| Margem potencial depois de custos | 20% |
| Força e encaixe da ocasião | 15% |
| Público alcançável | 10% |
| Acesso ao destino | 5% |

A soma dos fatores normalizados em 0–100 produz o índice. Exibir componentes e fontes. Separar confiança documental de potencial comercial. Contatos autorizados e alcance pago estimado aparecem em campos diferentes. Não preencher informação ausente com zero presumido.

A pontuação só ordena opções elegíveis. O objetivo comercial final é avaliar margem incremental provável depois do custo de campanhas e canais, sem contar duas vezes receita atribuída.

### Índice inicial implementado

O primeiro índice do PubliStation prioriza distância até o destino (até 35 pontos), tipo de ocasião (até 28), confiança da evidência (até 20), população aproximada (até 5), reservas atribuídas àquela cidade de origem nos últimos 24 meses (até 15) e conexão com fim de semana (até 5). O resultado é limitado a 100. A parcela de histórico cresce de forma logarítmica para evitar que poucas cidades dominem a lista só por volume. Feriados na terça ou quinta recebem sinal de possível emenda, condicionado ao calendário de trabalho das cidades de origem. O sistema não presume folga nem trata um gatilho hoteleiro como feriado. A origem pode vir do CRM ou ser informada opcionalmente na landing page. A comparação de cidade ignora diferença entre maiúsculas, minúsculas e acentos. Cada recomendação mostra a distância, evidência, quantidade observada de reservas atribuídas e pontos de histórico, ou informa quando esse histórico ainda não existe.

Este índice é uma triagem inicial e não estima receita incremental, margem ou disponibilidade. O piloto deve validar os pesos. Estoque, tarifa, custo de mídia, alcance e cancelamentos ainda precisam ser informados pelo hotel ou integrados antes de o índice representar uma decisão de investimento.

### Da recomendação à campanha

Em cada oportunidade, **Criar campanha para esta cidade** abre um rascunho com cidade, UF, ocasião e início sugerido às 09h. O operador pode alterar a data antes de salvar e precisa executar o rascunho para colocá-lo na fila. O horário segue o fuso configurado na aplicação. A campanha guarda uma cópia do público e da recomendação usada na criação.

O público exige cidade e UF de origem correspondentes e autorização explícita de marketing. Informe a origem como `Campinas / SP` na captura ou atualize-a no CRM. A comparação ignora acentos e caixa. Contatos sem UF não entram na segmentação, evitando confundir municípios homônimos. O processador ignora contatos que revogaram a autorização ou mudaram de cidade após o enfileiramento. Uma campanha criada diretamente em Campanhas é geral.

## Antecedência da campanha

### Dados

Preferencialmente analisar por hotel, tipo de estadia, cidade de origem, canal, ocasião e duração:

- data da criação e confirmação da reserva;
- check-in e check-out;
- origem conhecida ou desconhecida;
- status, cancelamento e alteração;
- receita realizada;
- campanha e oferta associadas;
- disponibilidade e ritmo de reservas por noite.

A integração com motor de reservas ou PMS é gradual. O piloto pode receber arquivo ou usar registros confirmados pelo hotel.

### Fórmulas

Para cada reserva comparável, calcular os dias entre confirmação e check-in. Escolher um quantil da distribuição histórica, apresentando o período, a amostra e a categoria de comparação.

- Início da campanha = check-in candidato − quantil escolhido do booking window.
- Data de prontidão = início da campanha − prazo total de preparação, considerando dependências entre estoque, preço, conteúdo, aprovação e testes.
- A cadência de revisão acompanha ritmo de reservas e estoque. Interromper quando a meta for alcançada, acabar a disponibilidade ou a margem cair abaixo do limite.

No exemplo, o percentil 75 de antecedência é 28 dias. Para check-in em 23/01/2027, o início calculado é 26/12/2026. Com sete dias para preparar a oferta, ela ficaria pronta até 19/12/2026. Isso usa uma distribuição hipotética do hotel, não uma regra universal. O percentil orienta quando publicar com base no comportamento passado. Ele não prova que todas as pessoas alcançadas reservariam por causa da campanha.

### Pouco histórico

Usar, nesta ordem, ocasião comparável do hotel, tipo de estadia do hotel, histórico agregado do hotel e faixa configurada pelo gestor. Identificar a fonte da estimativa e mostrar “dados insuficientes” abaixo do mínimo definido para o recorte. Prazos genéricos permanecem provisórios.

Separar booking window de tempo entre primeiro contato e reserva. Esse segundo intervalo mede o ciclo de atendimento e pode orientar tarefas de acompanhamento. Evitar somá-lo de novo à antecedência de reservas.

## Operação e controles

- Atualizar oportunidades e fontes em tarefas independentes da fila de campanhas.
- Guardar último sucesso, alterações, falhas, tentativas e versão dos dados.
- Evitar recomendações duplicadas e registrar sua origem.
- Suspender promessa de disponibilidade quando estoque estiver desatualizado.
- Fazer revisão humana de fonte, oferta, tarifa e estoque.
- Respeitar consentimentos, descadastros, frequência e regras vigentes dos canais.
- Confirmar os recursos de agendamento do plano Locaweb antes de escolher frequência e horário. [Agendador de tarefas da Locaweb](https://www.locaweb.com.br/ajuda/wiki/como-usar-o-agendador-de-tarefas-hospedagem-de-sites/)
- Manter dados e decisões de cada oportunidade dentro do tenant do hotel.

## Testes do piloto

- Cidade fora do raio não entra automaticamente. Inclusão manual exige justificativa.
- Feriado sem lei ou fonte oficial fica em revisão.
- Ponto facultativo apresenta escopo do público.
- Origem desconhecida permanece desconhecida.
- Datas sobrepostas geram uma oportunidade consolidada com múltiplas fontes.
- Mudança de estoque, evento ou tarifa recalcula ou suspende a oferta.
- Amostra insuficiente pede referência mais ampla ou decisão humana.
- Verificar a cidade considerada útil, precisão das fontes, prazo recomendado versus histórico, ocupação das noites-alvo, margem e esforço de revisão.
