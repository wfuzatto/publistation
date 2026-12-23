# Planejamento estratégico do PubliStation

## Objetivo do programa

Construir o PubliStation como plataforma web nativamente multitenant para marketing e vendas de hotelaria. A primeira versão deve funcionar no XAMPP, estar pronta para smoke test e QA e ser publicada na Locaweb por FTP simples.

Cada hotel será um tenant desde o início. A separação de dados e permissões precisa fazer parte da arquitetura, cobrindo usuários, contatos, oportunidades, campanhas, páginas, reservas, relatórios, integrações e arquivos. Nenhum hotel deverá acessar os dados de outro.

## Decisões de implementação do primeiro produto

A primeira versão funcional usa um monólito modular em PHP 8.1+, MariaDB/MySQL, HTML e CSS. Essa base roda no XAMPP e na hospedagem compartilhada. O isolamento multitenant é feito por `tenant_id` em todas as áreas de negócio, com permissões por perfil e segredos cifrados por chave de ambiente. O deploy usa GitHub Actions e FTP simples na porta 21, conforme a exigência operacional do projeto.

A entrega inicial inclui radar geográfico e calendário, revisão humana de feriados municipais, CRM com consentimento e descadastro, landing pages com apoio de IA, campanhas de e-mail e WhatsApp, registro de reservas, atribuição, equipe e trilha de atividade. O calendário municipal depende de uma chave Brave por tenant. A IA real depende de uma chave OpenAI. O modo de campanha inicia em prévia e exige configuração explícita antes de enviar.

## Problema e proposta

Hotéis independentes precisam identificar períodos de baixa demanda, descobrir cidades de origem promissoras, oferecer estadias adequadas e converter interesse em reservas diretas. O PubliStation integra essas etapas e relaciona campanhas com cotações, reservas e estadias realizadas.

A hipótese inicial de mercado são hotéis e pousadas independentes de lazer, com viajantes regionais e estoque disponível em períodos específicos. Hotéis urbanos, de eventos e redes podem entrar em fases posteriores.

## Escopo do produto

1. Cadastro de hotel, unidade, localização, raio de cidades, usuários, permissões e objetivos comerciais.
2. Catálogo regional de feriados, possíveis emendas, eventos e ocasiões hoteleiras, com fontes e revisão.
3. Motor de oportunidades que cruza cidade de origem, ocasião, período de estadia, estoque, histórico e margem.
4. Sugestão de cidades, campanhas e antecedência com explicação dos dados usados.
5. CRM de leads e hóspedes, deduplicação, origem, consentimentos, histórico e tarefas.
6. Criador de landing pages editáveis com apoio de IA, controle de versões, aprovação e publicação.
7. Campanhas de e-mail e WhatsApp, templates, segmentação, agendamento, frequência e descadastro.
8. Funil de vendas compartilhado entre marketing e reservas, desde o contato até cotação, reserva e estadia.
9. Rastreamento de campanhas e conciliação de reservas por motor, integração, código de oferta ou registro manual.
10. Análise de ocupação, custo, reservas adicionais, receita líquida e margem.
11. Integrações progressivas com motores de reserva e sistemas hoteleiros.

## Princípios de produto

- Manter uma identidade e experiência integradas entre oportunidades, marketing, CRM e reservas.
- Fazer o sistema funcionar com integração manual ou importação inicial, oferecendo integrações progressivas.
- Dar preferência a recomendações explicáveis, com fontes, premissas, validade e dados ausentes visíveis.
- Pedir aprovação humana para oferta, estoque, tarifa, conteúdo e envio.
- Guardar o motivo quando a equipe altera ou rejeita uma recomendação.
- Tratar histórico de reservas como sinal operacional e respeitar limites de atribuição ao estimar efeito incremental.
- Projetar privacidade, preferências de canal e isolamento entre tenants desde o princípio.

## Fases de evolução

### 1. Descoberta e fundação técnica

O escopo inicial, o modelo multitenant, as permissões, o radar de oportunidades e a base PHP/MariaDB foram definidos no repositório. As regras comerciais, fontes de dados e integrações devem continuar sendo validadas no piloto.

### 2. Piloto regional

Validar a operação de calendário e fontes, raio configurável, estoque e margem, antecedência, páginas, captação, funil e registro de reservas. Concluir o ciclo até uma estadia realizada em um conjunto delimitado de hotéis e municípios.

### 3. Repetição e integrações

Aprender com a distribuição de reservas por origem e canal, testar mensagens e ofertas, recuperar cotações e integrar o motor de reservas prioritário. Medir custo de operação, resultado e repetibilidade.

### 4. Operação funcional

Concluir testes ponta a ponta, segurança e isolamento entre tenants. Validar implantação Locaweb, ambiente local XAMPP, monitoramento, logs, backup, restauração, recuperação de falhas e documentação operacional.

## Critérios da primeira versão funcional

A primeira versão está pronta para smoke test e QA quando:

- Hotéis puderem criar espaços separados, configurar localização, raio e equipe.
- O motor apresentar cidades, fontes, feriados candidatos, prioridades e antecedência explicável.
- A equipe puder validar feriados municipais antes de usá-los no radar.
- Landing pages capturarem leads e UTMs, com autorização de retorno separada do opt-in de marketing.
- Campanhas puderem ser pré-visualizadas e testadas contra mocks, com consentimento, fila e descadastro.
- Reservas puderem ser registradas manualmente e atribuídas a leads.
- Testes comprovarem separação de dados entre tenants, incluindo tentativas de acesso cruzado.
- A suíte de unit, tenant isolation, HTTP smoke e mocks passar, seguida por health check após deploy na Locaweb.
- Operação, falhas, backups e recuperação estiverem documentados e testados.

## Limites iniciais

O foco é descobrir demanda, captar contatos, atender interessados e medir reservas e estadias. Recepção, processamento de pagamentos, motor de reserva próprio, tarifas de agências e compra automática de mídia ficam fora da primeira entrega.

## Repositório de trabalho

O repositório [wfuzatto/publistation](https://github.com/wfuzatto/publistation) é a fonte central do projeto até o produto estar pronto e funcional. Planejamento, decisões, requisitos, código, testes, documentação, integrações e preparação de implantação devem permanecer versionados nele. Este documento mantém a estratégia e o plano de evolução. Código, testes e implantação em andamento ficam versionados no mesmo repositório.
