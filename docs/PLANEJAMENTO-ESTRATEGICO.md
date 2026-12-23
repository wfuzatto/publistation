# Planejamento estratégico do PubliStation

## Objetivo do programa

Construir e entregar o PubliStation, uma plataforma web nativamente multitenant para marketing e vendas de hotelaria, até que esteja pronta e funcional para uso real. O sistema deverá operar na Locaweb e funcionar localmente em ambiente XAMPP.

Cada hotel será um tenant desde o início. A separação de dados e permissões precisa fazer parte da arquitetura, cobrindo usuários, contatos, oportunidades, campanhas, páginas, reservas, relatórios, integrações e arquivos. Nenhum hotel deverá acessar os dados de outro.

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

### 1. Descoberta

Mapear hotel-alvo, cidade de origem, temporadas, noites ociosas, canais de reserva, qualidade dos dados, limites de preço e ciclo de atendimento. Especificar entidades, permissões e fronteiras de tenant antes de escolher a implementação.

### 2. Piloto regional

Validar a operação de calendário e fontes, raio configurável, estoque e margem, antecedência, páginas, captação, funil e registro de reservas. Concluir o ciclo até uma estadia realizada em um conjunto delimitado de hotéis e municípios.

### 3. Repetição e integrações

Aprender com a distribuição de reservas por origem e canal, testar mensagens e ofertas, recuperar cotações e integrar o motor de reservas prioritário. Medir custo de operação, resultado e repetibilidade.

### 4. Operação funcional

Concluir testes ponta a ponta, segurança e isolamento entre tenants. Validar implantação Locaweb, ambiente local XAMPP, monitoramento, logs, backup, restauração, recuperação de falhas e documentação operacional.

## Critérios de conclusão

O PubliStation poderá ser considerado funcional quando:

- Um hotel puder configurar sua unidade, localização, raio, usuários, estoque e limites comerciais.
- O motor apresentar oportunidades, fontes, cidade, estadia possível e antecedência recomendada.
- A equipe puder revisar, aprovar, alterar ou recusar oportunidades e ofertas.
- Uma landing page puder ser preparada e publicada, gerar um lead identificável e preservar a origem e consentimento.
- Campanhas autorizadas puderem ser operadas nos canais integrados, com histórico de envio e descadastro.
- Reservas e estadias puderem ser registradas ou conciliadas, permitindo analisar o resultado da campanha.
- Testes comprovarem separação de dados entre tenants, incluindo tentativas de acesso cruzado.
- O sistema estiver instalado e validado na Locaweb e em ambiente XAMPP.
- Operação, falhas, backups e recuperação estiverem documentados e testados.

## Limites iniciais

O foco é descobrir demanda, captar contatos, atender interessados e medir reservas e estadias. Recepção, processamento de pagamentos, motor de reserva próprio, tarifas de agências e compra automática de mídia ficam fora da primeira entrega.

## Repositório de trabalho

O repositório [wfuzatto/publistation](https://github.com/wfuzatto/publistation) é a fonte central do projeto até o produto estar pronto e funcional. Planejamento, decisões, requisitos, código, testes, documentação, integrações e preparação de implantação devem permanecer versionados nele. Este documento registra o planejamento, sem iniciar a implementação.
