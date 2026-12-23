# PubliStation

## Estado atual

O projeto está em fase de planejamento estratégico. Este repositório começou com documentação de produto. Nenhum código de aplicação foi criado nesta etapa.

## Objetivo do programa

Construir e entregar o **PubliStation**, uma plataforma web nativamente multitenant para marketing e vendas de hotelaria, até que esteja pronta e funcional para uso real. A plataforma será hospedada na Locaweb e deverá funcionar localmente em ambiente XAMPP.

Cada hotel será um tenant desde a arquitetura inicial. Usuários, contatos, campanhas, configurações, oportunidades, resultados, integrações e dados analíticos deverão permanecer isolados por tenant, com controles explícitos de acesso.

## Escopo estratégico

- Motor de oportunidades para feriados, possíveis emendas, eventos e ocasiões de viagem.
- Cidades de origem em raio configurável, sinais geográficos explicáveis e prazo recomendado de campanha.
- Landing pages editáveis com apoio de IA.
- Captação de leads e CRM hoteleiro.
- Campanhas por e-mail e WhatsApp com controles de autorização, frequência e descadastro.
- Funil comercial de interesse, cotação, reserva e estadia.
- Rastreamento de origem e resultados até a reserva realizada.
- Indicadores de custo, receita e margem para avaliar campanhas.
- Integrações progressivas com motores de reserva e sistemas de gestão hoteleira.

## Documentos estratégicos

- [Planejamento estratégico do PubliStation](docs/PLANEJAMENTO-ESTRATEGICO.md)
- [Planejamento do motor de oportunidades](docs/MOTOR-DE-OPORTUNIDADES.md)

## Critérios para considerar o produto funcional

1. Um hotel consegue configurar seus dados, mercados, raio, estoque e limites comerciais.
2. O motor identifica oportunidades, apresenta evidências e recomenda datas e cidades com explicação.
3. As tarefas do hotel podem ser aprovadas, revisadas, recusadas e acompanhadas.
4. O hotel consegue preparar e publicar uma página, captar um lead e atendê-lo nos canais integrados.
5. A equipe consegue acompanhar o funil até uma reserva e registrar ou conciliar a estadia.
6. Os dados e permissões de tenants diferentes permanecem isolados, com testes para tentativas de acesso cruzado.
7. A implantação Locaweb e o ambiente local XAMPP são validados.
8. Monitoramento, logs, backup, restauração, tratamento de falhas e documentação operacional estão disponíveis.

## Repositório único do projeto

Este repositório é a fonte central do PubliStation até o produto estar pronto e funcional. Planejamento, decisões de arquitetura, especificações, código, testes, documentação, dados de apoio, integrações, preparação de implantação e manutenção devem ser versionados aqui. Não criar uma implementação paralela fora deste repositório.

A organização, convenções de contribuição, arquitetura e escolhas tecnológicas serão registradas e revisadas aqui antes de cada fase de implementação. O escopo permanece em planejamento até o início explícito do desenvolvimento.
