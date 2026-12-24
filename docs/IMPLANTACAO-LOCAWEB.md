# Implantação na Locaweb

## Requisitos

- Hospedagem Locaweb com PHP 8.1 ou superior, Apache com `.htaccess`, PDO MySQL, cURL, OpenSSL, mbstring e iconv.
- Banco MariaDB/MySQL criado no painel da Locaweb, com usuário próprio e permissão nesse banco.
- SSL ativo no domínio.
- Acesso FTP restrito à pasta desta aplicação.
- GitHub Actions habilitado para o processamento agendado ou cron CLI disponível na hospedagem.

## Publicação pelo GitHub Actions

O workflow `Publish PubliStation to Locaweb by FTP` publica automaticamente depois de cada push em `main` e também pode ser iniciado manualmente. Os testes automatizados são uma barreira antes do deploy. Ele conecta em FTP simples na porta 21, envia somente a lista permitida de arquivos, salva uma cópia dos arquivos substituídos em `storage/deploy-backups` e confere o SHA-256 do conteúdo lido de volta pelo FTP. O publicador não apaga arquivos fora dessa lista.

Configure a conexão FTP, a URL pública e a conexão ao banco em GitHub Actions. O workflow aceita Actions Variables ou Secrets para host, usuário, diretório, URL e identificadores do banco. Guarde obrigatoriamente senhas e a chave de aplicação em Actions Secrets. Nenhum valor secreto deve ser colocado no código ou nos arquivos versionados.

- `FTP_HOST` ou `FTP_SERVER`
- `FTP_USERNAME`
- `FTP_PASSWORD`
- `FTP_PATH` opcional, como candidato ao diretório público
- `APP_CANONICAL_URL` opcional em Actions Variables, com a URL HTTPS definitiva. O padrão deste projeto é `https://publistation.inf.br`
- `LOCAWEB_PREVIEW_URL` opcional em Actions Variables, com o endereço SSL compartilhado informado pela Locaweb. Sem ele, o workflow usa `https://<FTP_USERNAME>.websiteseguro.com`
- `APP_KEY` opcional. Se informado, deve ser uma chave estável com ao menos 32 caracteres
- `LOCAWEB_DB_HOST` ou `DB_HOST`
- `LOCAWEB_DB_DATABASE`, `DB_DATABASE` ou `DB_NAME`
- `LOCAWEB_DB_USERNAME`, `DB_USERNAME` ou `DB_USER`
- `LOCAWEB_DB_PASSWORD` ou `DB_PASSWORD`
- `LOCAWEB_DB_PORT` ou `DB_PORT` opcional, padrão 3306
- `CAMPAIGN_DELIVERY_ENABLED` opcional, padrão 1 na publicação. Use 0 para manter somente prévias.

O publicador verifica o diretório configurado, a pasta inicial do login FTP e seu subdiretório `public_html`. Para cada candidato, cria um arquivo temporário sem dados sensíveis e confirma sua leitura pelo endereço SSL compartilhado. O arquivo é removido após a consulta. A publicação para se nenhum diretório corresponder ao endereço. Uma pasta informada ao executar o workflow manualmente é verificada sem alternativas.

Antes de enviar credenciais, o publicador confirma por HTTPS que o servidor executa um arquivo PHP de teste. A configuração de produção é gravada em `app/runtime-config.php`, protegido contra acesso direto. O deploy verifica essa proteção. Backups ficam em arquivos PHP que encerram a execução antes de emitir o conteúdo. As regras `.htaccess` são instaladas como proteção adicional.

Enquanto o DNS ou o certificado do domínio definitivo não estiver disponível, `APP_URL` usa o endereço SSL compartilhado. A cada publicação, o workflow verifica DNS e certificado do domínio definitivo e passa a usá-lo quando a conexão HTTPS é válida. Para efetivar a mudança depois da propagação, execute o workflow novamente. O teste HTTP verifica a aplicação e o banco no endereço compartilhado e no endereço selecionado.

O banco precisa existir antes do primeiro deploy. A primeira chamada HTTP aplica migrações idempotentes. O workflow executa `/?health=1` depois do upload e falha se a aplicação não conseguir acessar o banco.

Em falhas de rede do host configurado, a publicação tenta o servidor MySQL informado para esta hospedagem, `publistation.mysql.dbaas.com.br:3306`, com as mesmas credenciais. `DB_FALLBACK_HOST` e `DB_FALLBACK_PORT` permitem configurar essa alternativa em outras instalações. O diagnóstico autenticado informa somente códigos e categorias de erro.

O workflow aceita aliases com prefixo `LOCAWEB_DB_` e nomes simples `DB_`. Para endereço, usuário e nome do banco, usa Actions Variables ou os valores deste projeto informados no painel da Locaweb. Os Secrets antigos desses três campos não substituem os valores públicos. `FTP_PASSWORD` e `LOCAWEB_DB_PASSWORD` devem ser Actions Secrets. `APP_KEY` pode ser configurada como Secret. Se ficar vazia, o publicador gera uma chave aleatória na primeira publicação e reutiliza a chave da configuração protegida da Locaweb nos deploys seguintes.

A configuração de produção é gerada temporariamente no runner fora do checkout e convertida em PHP protegido antes do envio. O repositório mantém somente `.env.example`. A chave de aplicação permanece na configuração protegida e é preservada entre publicações. Um `.env` legado é removido após a migração bem-sucedida. `APP_DEBUG` permanece desligado. A publicação habilita a fila de campanhas por padrão. O envio exige confirmação na interface, contatos com consentimento e configuração do provedor. Defina `CAMPAIGN_DELIVERY_ENABLED=0` para usar apenas prévias.

## Segurança do transporte

Por solicitação do projeto, a conexão usa FTP simples e não negocia FTPS. Esse protocolo transmite arquivos e credenciais sem criptografia. Use conta dedicada com permissões limitadas, evite redes públicas e rotacione a senha FTP depois da publicação. O site público continua configurado para HTTPS.

## Operação das campanhas

Mantenha envios desligados até configurar e testar o SMTP de cada hotel e o token ZapAPI. A plataforma requer consentimento válido, respeita descadastro e usa modelos aprovados no WhatsApp. `submitted` indica que a ZapAPI aceitou um trabalho assíncrono, sem representar confirmação de entrega da Meta.

Para sincronizar estados e respostas de saída, configure em **Monitoramento ZapAPI** um token do mesmo número com `events:read` e `jobs:read`. A primeira sincronização percorre o histórico em lotes. Consulte a última sincronização em Configurações e os estados em **Detalhar entregas**. Se a consulta falhar, o processamento de novos envios WhatsApp desse espaço fica suspenso até a recuperação.

O workflow `Process PubliStation queues` está agendado para invocar `cron.php` por HTTPS autenticado a cada 15 minutos. A criação de execuções agendadas ainda precisa ser confirmada no GitHub Actions. O agendamento do GitHub pode sofrer atrasos. O token é derivado da senha FTP durante o deploy e a execução do workflow. Após rotacionar a senha, publique novamente antes de retomar o processamento. A rota rejeita requisições sem HTTPS, POST e token válido.

### Agendador HTTP da Locaweb

Para processamento durante o dia, cadastre uma tarefa em **Hospedagem → Configurações → Tarefas via HTTP**. Use `https://publistation1.websiteseguro.com/scheduler.php`, método `POST` e periodicidade de 15 minutos. Em **Parâmetros**, cole `scheduler_token=<token>`. Não coloque o token na URL. Se o painel exigir rotinas separadas, configure os minutos 00, 15, 30 e 45 de cada hora. O token autoriza somente o processamento da fila e não retorna dados de hóspedes.

O verificador SHA-256 desta instalação fica em `.github/locaweb-scheduler.sha256`. O valor original deve permanecer privado. No Windows que o criou, o utilitário a seguir copia o parâmetro para a área de transferência a partir do arquivo protegido pelo Windows. Substitua os caminhos pelos da instalação.

```powershell
& .\bin\locaweb-scheduler-token.ps1 -Mode Copy -TokenFile 'C:\caminho\privado\locaweb-scheduler-token.clixml'
```

Para criar um verificador e token novos em outra instalação, use `-Mode New` com `-TokenFile` fora do repositório e `-HashFile .github/locaweb-scheduler.sha256` em um caminho ainda inexistente. Faça o deploy do novo verificador e atualize a tarefa no painel. Não versione o arquivo `.clixml`. Para conferir a última execução da tarefa HTTP, use `-Mode Check -TokenFile <arquivo> -Url https://publistation1.websiteseguro.com/scheduler.php`. A consulta é somente leitura. Se o domínio definitivo tiver certificado válido, a URL pode ser trocada por ele.

Na hospedagem deste projeto foi cadastrada uma tarefa CLI diária às 02:01 no horário do servidor. O caminho foi verificado pelo diagnóstico autenticado. A primeira execução automática ainda precisa ser confirmada pelo horário de conclusão exibido no radar. Em outras instalações, configure o cron CLI da hospedagem para chamar o worker. A [documentação da Locaweb](https://www.locaweb.com.br/ajuda/wiki/como-usar-o-agendador-de-tarefas-hospedagem-de-sites/) informa restrição de horários para comandos cron em máquinas compartilhadas. Confira as opções do plano.

```text
php /home/<LOGIN_FTP>/public_html/worker.php --limit=25 --municipal-limit=1 --automation-limit=1
```

Links de campanha são gerados com a chave da aplicação e atribuem cliques, capturas e reservas à campanha e ao tenant. Para WhatsApp, o modelo aprovado precisa aceitar o parâmetro com `{campaign_link}`. Aberturas de e-mail e confirmações de entrega da Meta exigem integrações adicionais.

O worker processa no máximo 100 entregas por execução, com 25 como padrão, e uma pesquisa municipal por ciclo. Pesquisas municipais usam cota da Brave Search API. Configure uma chave válida antes de enfileirar cidades. O arquivo `worker.php` aceita apenas CLI. A rota HTTPS autenticada usa o mesmo bloqueio de execução simultânea. A tela do radar mostra a última conclusão do processador.

## Verificação e recuperação

Antes de publicar, faça backup do banco. O deploy guarda cópias dos arquivos que substitui. Os backups são arquivos PHP com conteúdo em base64 após `__halt_compiler()`. Para restaurar, decodifique a linha seguinte ao cabeçalho PHP em ambiente privado. O script preserva arquivos alheios e não reverte migrações. Para voltar uma versão, restaure os arquivos do backup e avalie o estado do banco antes de reverter código.
