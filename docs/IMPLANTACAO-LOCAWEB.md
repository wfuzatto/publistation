# Implantação na Locaweb

## Requisitos

- Hospedagem Locaweb com PHP 8.1 ou superior, Apache com `.htaccess`, PDO MySQL, cURL, OpenSSL, mbstring e iconv.
- Banco MariaDB/MySQL criado no painel da Locaweb, com usuário próprio e permissão nesse banco.
- SSL ativo no domínio.
- Acesso FTP restrito à pasta desta aplicação.
- Cron disponível para processar a fila de campanhas.

## Publicação pelo GitHub Actions

O workflow `Publish PubliStation to Locaweb by FTP` publica automaticamente depois de cada push em `main` e também pode ser iniciado manualmente. Os testes automatizados são uma barreira antes do deploy. Ele conecta em FTP simples na porta 21, envia somente a lista permitida de arquivos, salva uma cópia dos arquivos substituídos em `storage/deploy-backups` e confere o SHA-256 do conteúdo lido de volta pelo FTP. O publicador não apaga arquivos fora dessa lista.

Configure a conexão FTP, a URL pública e a conexão ao banco em GitHub Actions. O workflow aceita Actions Variables ou Secrets para host, usuário, diretório, URL e identificadores do banco. Guarde obrigatoriamente senhas e a chave de aplicação em Actions Secrets. Nenhum valor secreto deve ser colocado no código ou nos arquivos versionados.

- `FTP_HOST` ou `FTP_SERVER`
- `FTP_USERNAME`
- `FTP_PASSWORD`
- `FTP_PATH` opcional, por exemplo `/public_html/publistation`
- `APP_URL` ou `SITE_URL`, com o domínio e caminho público da aplicação
- `APP_KEY` opcional. Se informado, deve ser uma chave estável com ao menos 32 caracteres
- `LOCAWEB_DB_HOST` ou `DB_HOST`
- `LOCAWEB_DB_DATABASE`, `DB_DATABASE` ou `DB_NAME`
- `LOCAWEB_DB_USERNAME`, `DB_USERNAME` ou `DB_USER`
- `LOCAWEB_DB_PASSWORD` ou `DB_PASSWORD`
- `LOCAWEB_DB_PORT` ou `DB_PORT` opcional, padrão 3306
- `CAMPAIGN_DELIVERY_ENABLED` opcional, padrão 0

O `FTP_PATH` deve corresponder ao caminho presente em `APP_URL`. Por exemplo, se o destino FTP for `/public_html/publistation`, a URL deve incluir `/publistation`. O caminho padrão é `/public_html/publistation`. Se o projeto for publicado na raiz do domínio, defina `FTP_PATH=/public_html` e use a URL raiz correspondente.

O banco precisa existir antes do primeiro deploy. A primeira chamada HTTP aplica migrações idempotentes. O workflow executa `/?health=1` depois do upload e falha se a aplicação não conseguir acessar o banco.

O workflow aceita aliases com prefixo `LOCAWEB_DB_` e nomes simples `DB_`. As Actions Variables são apropriadas para endereço, URL, caminho e nomes de usuário ou banco. `FTP_PASSWORD` e `LOCAWEB_DB_PASSWORD` devem ser Actions Secrets. O workflow normaliza `APP_URL` para HTTPS. `APP_KEY` pode ser configurada como Secret. Se ficar vazia, o publicador gera uma chave aleatória na primeira publicação e reutiliza a chave que está no `.env` protegido da Locaweb nos deploys seguintes.

O `.env` de produção é gerado temporariamente no runner a partir da configuração do Actions, fica fora do checkout e é enviado para o diretório de destino. O repositório mantém somente `.env.example`. A chave de aplicação permanece no `.env` protegido e é preservada entre publicações. `APP_DEBUG` permanece desligado. Campanhas começam desabilitadas, a menos que `CAMPAIGN_DELIVERY_ENABLED` esteja explicitamente configurado como `1`.

## Segurança do transporte

Por solicitação do projeto, a conexão usa FTP simples e não negocia FTPS. Esse protocolo transmite arquivos e credenciais sem criptografia. Use conta dedicada com permissões limitadas, evite redes públicas e rotacione a senha FTP depois da publicação. O site público continua configurado para HTTPS.

## Operação das campanhas

Mantenha envios desligados até configurar e testar o SMTP de cada hotel e o token ZapAPI. A plataforma requer consentimento válido, respeita descadastro e usa modelos aprovados no WhatsApp. `submitted` indica que a ZapAPI aceitou um trabalho assíncrono, sem representar confirmação de entrega da Meta.

Configure o cron para chamar o worker por PHP CLI, por exemplo a cada minuto.

```text
php /home/USUARIO/public_html/publistation/worker.php --limit=25 --municipal-limit=1
```

O worker processa no máximo 100 entregas por execução, com 25 como padrão, e uma pesquisa municipal por ciclo. Pesquisas municipais usam cota da Brave Search API. Configure uma chave válida antes de enfileirar cidades. A execução pela web é recusada.

## Verificação e recuperação

Antes de publicar, faça backup do banco. O deploy guarda cópias dos arquivos que substitui. O script não remove outros arquivos e não reverte migrações. Para voltar uma versão, restaure os arquivos do backup e avalie o estado do banco antes de reverter código.
