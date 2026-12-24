# Arquitetura e operação

## Estrutura

PubliStation começa como monólito modular em PHP, HTML e CSS, com PDO e MariaDB/MySQL. A escolha reduz dependências de instalação e atende ao XAMPP e à hospedagem PHP compartilhada. `index.php` trata ações autenticadas e páginas públicas. `app/bootstrap.php` carrega configuração, sessão, conexão e migrações. `app/opportunity.php` concentra o radar. `app/campaigns.php` controla filas e entrega. `worker.php` executa lotes por CLI/cron.

```mermaid
flowchart LR
  Hotel[Equipe do hotel] --> Web[PubliStation PHP]
  Hospede[Landing page pública] --> Web
  Web --> DB[(MariaDB ou MySQL)]
  Web --> Search[Brave Search]
  Web --> Geo[Cadastro municipal local]
  Web --> Calendar[BrasilAPI]
  Web --> AI[OpenAI opcional]
  Cron[GitHub Actions agendado ou cron CLI] --> Worker[Processador de filas]
  Worker --> SearchJobs[Fila de feriados municipais]
  Worker --> Email[SMTP do hotel]
  Worker --> WhatsApp[ZapAPI]
  Worker --> DB
```

## Isolamento por tenant

Cada hotel tem um tenant e um hotel principal. Leads, campanhas, oportunidades, eventos, páginas, reservas, configurações, tracking, usuários e log de atividade carregam `tenant_id`. Consultas e alterações do painel recebem o tenant da sessão autenticada. O identificador de tenant não é aceito como autorização enviada pelo navegador.

O login pede o slug do espaço e o e-mail. E-mails podem existir em mais de um tenant. A tela de entrada permite cadastro de novo espaço e hotel, além do proprietário inicial. Proprietário cria usuários com perfis de gestor, marketing, reservas ou leitura. A inscrição do tenant ainda não valida o e-mail. Senhas iniciais exigem troca no primeiro login. Landing pages usam slug público do tenant e da página. Tokens de descadastro são aleatórios e únicos. O endpoint público de saúde mostra apenas disponibilidade e versão do schema.

## Pipeline de oportunidades

1. O hotel define cidade, UF, coordenadas e raio de busca.
2. O cadastro municipal local fornece código IBGE, UF, coordenadas e população do Censo 2022 quando disponível. O motor calcula a distância Haversine e salva os municípios no raio.
3. O calendário nacional consulta BrasilAPI por ano. Se a conexão falhar, usa o calendário local de feriados nacionais e datas hoteleiras.
4. O proprietário, gestor ou marketing pode enfileirar todas as cidades com UF conhecida para determinado ano. O job fica isolado por tenant, cidade e ano.
5. O processador usa a Brave Search API para uma pesquisa municipal por execução. A automação opcional atualiza o catálogo a cada 30 dias, prioriza cidades por distância, população e histórico e agenda o cálculo diariamente. A busca individual também pode ser executada imediatamente.
6. Datas reconhecidas em título e resumo viram candidatas com URL e trecho de origem. Todas começam como `needs_review`. Falhas ficam registradas para consulta e nova tentativa.
7. Uma pessoa confere a fonte e altera a revisão. O motor somente considera eventos da cidade correspondente.
8. O radar calcula data de início, score e justificativa por cidade e evento. O score publicado é uma regra explicável, não uma previsão estatística.

### Regra de antecedência

O baseline atual é 28 dias para evento municipal, 35 dias para nacional e 45 dias para gatilho hoteleiro. Cidades acima de 100 km adicionam 7 dias e acima de 250 km adicionam mais 14. O resultado é limitado a 21–90 dias. Com pelo menos três reservas registradas e check-in futuro no histórico, usa-se também a mediana de antecedência de reserva para check-in. O motor recomenda o maior valor entre o baseline e `ceil(mediana × 1,25 + 7)`, limitado a 120 dias.

O fator 1,25 cria uma janela de preparação anterior ao padrão observado de compra. O fator pode ser calibrado depois com resultados de campanha por hotel. Menos de três reservas mantém o baseline e a justificativa mostra que o histórico ainda é insuficiente.

O score soma proximidade até 250 km, peso por tipo de evento, confiança da fonte, população, histórico de reservas por origem e possibilidade de emenda. Fonte municipal aprovada recebe confiança maior. Candidatos sem validação recebem pontuação menor. A interface expõe a justificativa em cada linha.

## Integrações e limites

### Geografia

O cadastro incluído reúne municípios e população do IBGE com coordenadas de uma fonte MIT identificada em `data/README.md`. A distância é em linha reta. O cadastro manual continua disponível. Coordenadas ausentes impedem a busca automática.

### Calendário

BrasilAPI fornece calendário nacional quando disponível. O fallback local não pretende substituir portaria ou legislação publicada. A plataforma guarda eventos municipais informados pelo hotel ou encontrados em busca. Resultados de busca são sinais para revisão, não certificação legal.

### WhatsApp

O adaptador usa ZapAPI V2 e nunca expõe o token Meta. Chaves são guardadas cifradas por tenant. Campanhas usam nome e idioma de modelo aprovado, com componentes JSON opcionais para variáveis `header`, `body` e `button` em texto. O worker envia `Idempotency-Key` determinístico por campanha/lead. HTTP 202 indica que o gateway colocou o envio na fila. O estado `submitted` sozinho não confirma entrega.

Com token de consulta do mesmo número e escopos `events:read` e `jobs:read`, o processador lê jobs e eventos antes dos envios. O cursor é salvo por tenant. Estados de entrega e leitura são conciliados pelo identificador da mensagem e não regridem com eventos atrasados. Pedidos explícitos de saída bloqueiam o contato no CRM. Falhas ou histórico ainda pendente suspendem novos envios de WhatsApp do tenant monitorado. Eventos de status sem vínculo são mantidos por até 30 dias para conciliação. O template deve apresentar instrução de saída.

### E-mail

Cada tenant pode configurar remetente e SMTP com TLS. As chaves são cifradas com `APP_KEY`. Se SMTP não estiver definido, a plataforma tenta `mail()` do PHP. O ambiente da hospedagem precisa estar autorizado a enviar pelo domínio do hotel.

### IA

O assistente usa a chave OpenAI configurada por tenant. Sem chave, oferece texto-base local. A IA retorna copy textual para edição. Não publica uma página sem ação explícita do usuário. O aviso padrão de privacidade é informativo. O hotel deve revisar ou apontar para sua política completa e validar o texto com sua assessoria.

## Fila e execução

Campanhas começam como rascunho. O modo de prévia cria registros sem fazer chamadas de saída. O modo real é uma escolha de ambiente e exige `CAMPAIGN_DELIVERY_ENABLED=1`. O worker processa até 100 entregas por execução, por padrão 25, e uma pesquisa municipal por ciclo. O cron deve rodar periodicamente. Pesquisas municipais consomem cota da Brave Search API. Configure a chave antes de enfileirar e use um limite que caiba na cota contratada. Erros ficam no registro de entrega, e uma campanha pode ser enfileirada novamente para tentar entregas que falharam.

## Rastreamento

As landing pages registram visualização, origem UTM, host de referência e conversão. Não armazenam IP. O consentimento para responder a um pedido é registrado separadamente do opt-in de marketing. Só `marketing_consent_at` elegibiliza campanhas. A inscrição pode ser revogada pelo link público de preferências ou por ação auditada da equipe no CRM. Leads mantêm origem e UTMs. Campanhas mantêm estado por lead. Reservas podem ser associadas a um lead e a uma origem manual.

O sistema registra cliques individuais nas campanhas e acompanha os estados de entrega e leitura do WhatsApp quando a sincronização está configurada. Abertura de e-mail, cancelamento de reserva e receita líquida por custo de mídia ainda não são medidos. A integração de reservas com PMS e motor de reservas depende de conectores futuros.

## Operação

- Configure HTTPS e `APP_URL` público para links de descadastro.
- Mantenha `APP_KEY` estável e protegida. Rotacionar sem migrar os valores invalida tokens cifrados existentes.
- Configure backup frequente de MariaDB e uma cópia privada de `.env`.
- O projeto não inclui `.env`, banco de produção, log bruto ou tokens no Git.
- A implantação FTP usa a biblioteca padrão `ftplib` e a porta 21, sem FTPS. O protocolo transmite autenticação e dados sem criptografia.

## Referências de integração

- [BrasilAPI — feriados nacionais por ano e UF](https://brasilapi.com.br/docs#tag/Feriados-Nacionais)
- [Brave Search API — endpoint Web Search](https://api-dashboard.search.brave.com/api-reference/web/search/get)
- [IBGE — API de localidades](https://servicodados.ibge.gov.br/api/docs/localidades)
- [ZapAPI V2 — contrato do repositório whatsapp_gateway](https://github.com/wfuzatto/whatsapp_gateway/blob/main/docs/whatsapp_API.md)
