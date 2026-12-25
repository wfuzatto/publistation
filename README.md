# PubliStation

Plataforma web nativamente multitenant para marketing e vendas de hotelaria. A aplicação utiliza PHP 8.1+ e MariaDB/MySQL para rodar no XAMPP e em hospedagem compartilhada da Locaweb.

## Funcionalidades implementadas

- Cadastro inicial e autoatendimento para criar novos espaços de hotel, gestão de equipe com perfis e separação de registros por tenant. Senhas de equipe obrigam troca no primeiro login.
- Hotel, coordenadas, raio configurável e descoberta local de municípios com códigos IBGE, coordenadas de referência e população do Censo 2022.
- Radar de oportunidades com feriados nacionais consultados na BrasilAPI e calendário local de contingência, datas de interesse hoteleiro, eventos municipais e sinal explicável de possível emenda de terça ou quinta-feira.
- Automação optativa para pesquisar feriados municipais das cidades priorizadas no raio, com limite configurável. O cron processa as pesquisas e guarda URL/trecho como candidatos pendentes de revisão. A busca individual continua disponível.
- Radar de eventos e notícias locais, com busca geral e por categoria, fontes revisáveis, impacto sobre a demanda e antecedência específica para notícias.
- Antecedência de campanha calculada por categoria, distância e histórico disponível, com score e justificativa para cada oportunidade. O radar abre uma campanha direcionada à cidade e à UF, com data sugerida editável.
- CRM com cidade de origem opcional, UTMs, autorização de contato, descadastro e etapas do funil. Reservas atribuídas alimentam o sinal de cidades com histórico conhecido.
- Landing pages públicas de captura com consentimento separado para responder ao pedido e para receber marketing, aviso de privacidade, honeypot básico e registro de visitas/conversões.
- Campanhas de e-mail e WhatsApp. Prévia segura por padrão, fila em lotes, SMTP/mail() e ZapAPI com modelo aprovado, variáveis de template e idempotência.
- Criador de rascunhos de landing page com OpenAI por tenant. O assistente preenche nome, slug, título, descrição e chamada para ação para revisão antes da publicação. Sem chave, prepara um modelo local.
- Registro de reservas e atribuição, painel e trilha de atividade do tenant.
- Agente de IA com OpenAI e Ollama, estúdio de artes, e-mails, público geográfico, fluxos, testes A/B e análises.

## Instalação local com XAMPP

1. Copie `.env.example` para `.env` e gere uma chave exclusiva com `php -r "echo bin2hex(random_bytes(32));"`.
2. Edite `APP_URL`, `APP_KEY` e os dados do MariaDB. Crie um banco vazio chamado `publistation` no phpMyAdmin.
3. Aponte o VirtualHost do Apache para a pasta do repositório ou coloque o projeto sob `htdocs`.
4. Abra a URL configurada. A aplicação aplica as migrações e mostra o cadastro inicial do tenant.
5. O primeiro cadastro cria o hotel, o usuário proprietário e o município-base. Depois da configuração inicial, a tela de entrada permite que outros hotéis criem espaços independentes.

PHP precisa das extensões `pdo_mysql`, `curl`, `mbstring`, `openssl` e `iconv`. Ative `mod_rewrite` e permita `.htaccess` no Apache. A instalação não precisa do Composer.

## Configuração por hotel

Em **Configurações**, informe coordenadas e raio. A descoberta geográfica usa o cadastro municipal incluído no projeto, sem depender de uma API em tempo real. A busca de feriados municipais requer uma chave da Brave Search API. E-mail, WhatsApp, IA, Brave Search e aviso de privacidade são configurados por tenant, e os valores são cifrados com AES-256-GCM usando `APP_KEY`.

No radar, a busca municipal apenas sugere datas. A equipe deve conferir a lei municipal ou a página oficial antes de marcar o candidato como confirmado. A BrasilAPI alimenta feriados nacionais quando está acessível. O calendário calculado localmente serve como contingência e inclui os principais feriados móveis e datas hoteleiras.

## Campanhas e worker

`CAMPAIGN_DELIVERY_ENABLED=0` mantém as campanhas em modo de prévia. A publicação Locaweb usa `1` por padrão. Configure o remetente e SMTP ou a ZapAPI por tenant, com modelos Meta aprovados. A execução exige confirmação e considera apenas contatos com autorização de marketing.

O workflow `Process PubliStation queues` está agendado para chamar o worker HTTPS autenticado a cada 15 minutos. O GitHub pode atrasar execuções agendadas. Consulte o plano de implantação para verificar os agendamentos. Para operação local ou agendamento próprio, use `php /caminho/para/publistation/worker.php --limit=25 --municipal-limit=1`. O processador limita entregas a 100 por execução e executa uma pesquisa municipal por padrão. E-mail usa SMTP autenticado quando `SMTP_HOST` estiver configurado e `mail()` como contingência. WhatsApp usa `/v1/messages`, `Idempotency-Key` estável por lead e componentes JSON opcionais para variáveis de cabeçalho, corpo e botões.

Em Configurações, informe um token ZapAPI do mesmo número com `events:read` e `jobs:read` para monitorar jobs, entregas, leituras e pedidos de saída. O processador consulta o histórico incrementalmente. Falhas de sincronização suspendem novos envios de WhatsApp daquele espaço até a consulta voltar a funcionar. Em Campanhas, **Detalhar entregas** mostra os estados por contato.

Para agendamento periódico diretamente na Locaweb, configure a tarefa HTTP autenticada descrita no [plano de implantação](docs/IMPLANTACAO-LOCAWEB.md#agendador-http-da-locaweb).

Ao selecionar uma landing page na campanha, o e-mail recebe um link individual protegido. No WhatsApp, use `{campaign_link}` em um parâmetro do modelo aprovado. A plataforma registra cliques, visitas e capturas e soma a receita das reservas ligadas aos leads atribuídos. Cliques podem incluir verificadores automáticos de links. Aberturas de e-mail não são medidas nesta versão.

As campanhas usam somente opt-in explícito de marketing. O consentimento para responder a um pedido não habilita campanhas. A inscrição pode ser cancelada pelo link público de preferências ou pela equipe no CRM. Para WhatsApp, configure um template aprovado com instrução clara de opt-out. Com o monitoramento ZapAPI ativo, respostas explícitas como `SAIR` e `STOP` bloqueiam futuras campanhas do contato. Sem monitoramento, a equipe registra a saída no CRM.

No Radar, use **Criar campanha para esta cidade** para preencher o público e a data sugerida. Confira o rascunho, escolha o canal e clique em **Executar** para enfileirar. Apenas leads com cidade e UF correspondentes e autorização de marketing entram nessa campanha. Cadastre a origem como `Campinas / SP` ou atualize-a no CRM. O processador confere novamente a autorização e a origem antes de enviar. Campanhas gerais continuam disponíveis pela tela de Campanhas.

## Verificação e smoke test

```powershell
C:\xampp\php\php.exe -l index.php
C:\xampp\php\php.exe tests\unit.php
C:\xampp\php\php.exe tests\qa.php
# Inicie um servidor PHP numa base vazia e execute o smoke HTTP
python tests\http_smoke.py
```

`tests/qa.php` usa o banco configurado no `.env`, cria duas identidades temporárias em transação e confirma o isolamento básico. `tests/http_smoke.py` deve rodar contra uma base vazia e valida cadastro de tenants, páginas autenticadas, consentimentos, landing page, captura, prévia e descadastro. `tests/provider_smoke.php` usa mocks locais de SMTP e ZapAPI para conferir campanhas de e-mail e WhatsApp com variáveis de template. O workflow CI executa todo esse conjunto automaticamente. Para conferir uma instalação ativa, acesse `/?health=1`. O endpoint retorna apenas estado e versão de schema, sem credenciais.

Os mocks `tests/mock_brave.php`, `tests/mock_zapapi.php` e `tests/mock_smtp.php` servem para validar filas sem consultar provedores reais nem enviar mensagens. Não os publique como endpoints de produção.

## Segurança e operação

- Nunca versione `.env`, tokens, senhas ou cópias de banco. O `.gitignore` exclui o arquivo.
- Use `APP_KEY` aleatória de pelo menos 32 caracteres e mantenha cópia protegida. Perder ou trocar essa chave torna segredos já salvos ilegíveis.
- Use HTTPS no site. Cookies de sessão são `HttpOnly` e `SameSite=Lax`, com flag `Secure` em HTTPS.
- Proteja o banco com usuário exclusivo e privilégio somente no banco da aplicação. Faça backup antes de atualizar.
- O deployment FTP planejado usa FTP simples na porta 21 conforme o fluxo do ZapAPI. FTP transmite arquivos e credenciais sem criptografia, então limite o acesso e prefira credenciais dedicadas e rotacionáveis.

## Planejamento do produto

- [Planejamento estratégico](docs/PLANEJAMENTO-ESTRATEGICO.md)
- [Motor de oportunidades](docs/MOTOR-DE-OPORTUNIDADES.md)
- [Radar de eventos e notícias](docs/RADAR-EVENTOS-E-NOTICIAS.md)
- [Agente de IA e Estúdio de Campanhas](docs/AGENTE-IA.md)
- [Arquitetura, fontes e operação](docs/ARQUITETURA-E-OPERACAO.md)
- [Plano de implantação Locaweb](docs/IMPLANTACAO-LOCAWEB.md)
- [Roteiro de smoke test e QA](docs/QA-SMOKE-TEST.md)
