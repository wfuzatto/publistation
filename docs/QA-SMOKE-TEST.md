# Roteiro de smoke test e QA

## Verificações automáticas

No PowerShell com XAMPP instalado:

```powershell
Get-ChildItem -Path . -Filter *.php -Recurse | ForEach-Object { C:\xampp\php\php.exe -l $_.FullName }
C:\xampp\php\php.exe tests\unit.php
C:\xampp\php\php.exe tests\qa.php
# Com servidor local em http://127.0.0.1:8080 e banco vazio
python tests\http_smoke.py
```

`unit.php` verifica calendário, datas municipais, estados, distância, antecedência, emendas prováveis, score com histórico por cidade, permissões, cifra, e-mail e componentes de template WhatsApp. `qa.php` verifica schema e isolamento entre tenants sem manter fixtures. `http_smoke.py` valida cadastro de mais de um tenant, páginas, landing page, consentimentos separados, captura de cidade de origem, prévia de campanha, link rastreado, clique, conversão, descadastro, reserva, receita atribuída, ranking por cidade e bloqueio de vínculo entre tenants. `provider_smoke.php` envia uma campanha de e-mail e outra de WhatsApp para mocks locais, incluindo variáveis de template.

`php tests/migration_smoke.php` verifica a atualização do schema 10 para 11 em um banco temporário isolado. Requer permissão para criar e excluir bancos de teste.

## Fluxo web manual

1. Configure `.env`, crie o banco e abra `/?health=1`. A resposta deve incluir `"ok":true`.
2. Crie o primeiro tenant, hotel e proprietário. Copie o slug do espaço mostrado após a instalação.
3. Entre novamente e abra Visão geral, Radar, Leads, Campanhas, Landing pages, Funil, Configurações e Rastreabilidade. Nenhuma página deve exibir erro de PHP.
4. Crie um acesso de equipe, entre com a senha inicial, confirme a troca obrigatória e valide as permissões do novo perfil.
5. Configure coordenadas e raio. Descubra municípios no cadastro local ou adicione uma cidade manualmente. Ative a automação com uma chave Brave e confira a última execução do processador.
6. Gere oportunidades e confirme as datas, cidades, score, antecedência e justificativa.
7. Pesquise feriados municipais. Confira que os resultados começam pendentes, abrem a fonte e só entram como validados após revisão.
8. Enfileire as cidades para busca municipal. Confirme o estado da fila e que o cron converte respostas em candidatos pendentes.
9. Na landing page, aceite o retorno do hotel sem marcar marketing e confirme que a campanha não inclui esse contato. Repita com o opt-in marcado e confirme a elegibilidade. Revogue a autorização pelo CRM.
10. Publique uma landing page. Abra a URL pública com `utm_source=qa&utm_campaign=smoke`, envie o formulário com autorização e confirme o lead no CRM.
11. Crie campanha e use Executar com `CAMPAIGN_DELIVERY_ENABLED=0`. Confirme prévia sem mensagem real.
12. Registre uma reserva ligada ao lead e confira o estágio e a receita no Funil.
13. Consulte Rastreabilidade e veja eventos de visita, captura, alterações e campanhas.
14. No Radar, abra uma campanha para uma cidade. Confira a data sugerida e valide que a prévia inclui apenas contatos com cidade, UF e opt-in correspondentes. Atualize a origem ou revogue o opt-in antes do processamento e confirme que a entrega é ignorada.

## Teste isolado de WhatsApp

Para QA local, os mocks `tests/mock_brave.php`, `tests/mock_zapapi.php` e `tests/mock_smtp.php` não alcançam provedores reais. O teste de provedor usa um token fictício, valida `Idempotency-Key`, substitui o link rastreado nos componentes JSON do modelo WhatsApp e confirma `submitted` para a aceitação assíncrona da ZapAPI. O e-mail usa o servidor SMTP local de teste. Não use esses mocks em produção.

`php tests/zapapi_sync_smoke.php` simula jobs e eventos do gateway, incluindo entrega, leitura fora de ordem, saída, repetição de cursor, falha de consulta e isolamento entre tenants.

## Critérios de aceite de publicação

- Lint e testes locais sem falha.
- HTTP smoke local com migração aplicada.
- Login, tenant e formulários funcionais.
- Prévia de campanha não aciona provedor.
- Fila de teste confirma autenticação e idempotência contra mock.
- Dois tenants com contatos diferentes veem somente os próprios registros.
- Arquivos `.env`, credenciais, banco e artefatos locais ausentes do commit.
- Workflow GitHub Actions publica por FTP simples na porta 21 e verifica a resposta HTTP após o upload.

## Smoke transacional em produção

Após o deploy, o workflow chama a rota autenticada de smoke. Ela cria dois espaços temporários em uma transação, verifica isolamento, descoberta de cidades, geração de oportunidades, rascunho de landing page, prévia de campanha, link rastreado e atribuição de reserva. A transação é revertida ao final. O teste usa o rascunho local, desliga os envios apenas naquela requisição e não chama provedores externos.

O resultado informa os passos concluídos sem retornar dados de hóspedes ou credenciais. Uma falha impede a conclusão do workflow de publicação.
