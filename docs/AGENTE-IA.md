# Agente de IA e Estúdio de Campanhas

O estúdio prepara campanhas a partir de pedidos manuais ou de oportunidades do radar. Cada execução pertence a um hotel. O agente produz rascunhos e recomendações. A publicação e a ativação do fluxo exigem ações explícitas da equipe.

## Como usar

1. Em **Configurações**, informe a chave OpenAI e configure o remetente SMTP e a ZapAPI quando necessário.
2. Em **Agente de IA**, escolha o provedor de texto e o modo de arte. Configure limites mensais, custos estimados por chamada, cores, tom, foto e logotipo.
3. Solicite uma campanha com a necessidade e as cidades de origem, ou use **Criar com IA** no radar.
4. Aguarde o processador gerar o briefing, os e-mails, a direção visual, a landing page e os formatos de arte. Revise os textos, substitua a arte ou peça ajustes.
5. Revise a lista de contatos e os motivos de seleção. Atualize a lista se o CRM mudar.
6. Aprove os materiais e a data de início. A aprovação publica a landing page e cria os passos do fluxo. Ative o fluxo separadamente para autorizar os envios.
7. Acompanhe métricas, variantes, tarefas comerciais e análises no detalhe da campanha.

O primeiro passo usa e-mail. O acompanhamento usa e-mail após quatro dias sem interação registrada. Um passo adicional de WhatsApp é opcional e exige um modelo aprovado pela Meta, parâmetros compatíveis e token ZapAPI. O parâmetro `{campaign_link}` é obrigatório para atribuição. O texto sugerido pela IA pode ser colocado em um parâmetro permitido do modelo com `{whatsapp_copy}`, após revisão.

## Seleção e execução

A lista usa cidade e UF declaradas, autorização de marketing, estágio comercial, interações recentes, interesse registrado e reservas anteriores. Contatos sem cidade compatível, descadastrados, sem e-mail válido, com reserva futura ou já marcados como reservados ficam de fora. A pontuação mínima é 45. Endereços e telefones duplicados são agrupados na seleção. A equipe pode remover contatos antes de aprovar.

O worker revalida autorização, cidade, reserva, participação no fluxo e canal antes do envio. A frequência mínima entre contatos promocionais é de três dias. Cliques na oferta interrompem o acompanhamento e geram uma tarefa comercial. Verificadores automáticos de links podem gerar tarefas e a equipe deve conferi-las.

O teste A/B opcional distribui o primeiro e-mail por uma função estável do identificador do contato e da campanha. A comparação mostra volumes e resultados de cada variante. A decisão de adotar uma variante cabe à equipe.

## Artes e identidade

O modo de template cria formatos quadrado, vertical e horizontal usando cores, logo e fotos cadastradas. Os formatos vertical e horizontal são fornecidos em SVG. O modo OpenAI gera uma imagem principal e prepara variações de formato com a identidade do hotel. O hotel pode enviar uma arte própria em PNG, JPEG ou WebP de até 4 MB.

Imagens raster aprovadas podem aparecer no e-mail HTML. O e-mail também inclui uma versão em texto simples e link de descadastro. Artes SVG são exibidas na landing page e podem ser baixadas no estúdio. Fotos de instalações devem representar o hotel real.

## Provedores e infraestrutura

O texto usa OpenAI ou Ollama. A geração de imagem usa OpenAI. Também é possível usar Ollama para texto e OpenAI para imagem. O modelo precisa aceitar saída estruturada compatível com o esquema solicitado.

Para XAMPP, configure `OLLAMA_BASE_URL=http://127.0.0.1:11434` e `OLLAMA_ALLOW_LOOPBACK=1` no ambiente local. O processo PHP precisa alcançar o servidor Ollama.

Em produção, configure a variável GitHub Actions `OLLAMA_BASE_URL` com a origem HTTPS de um gateway controlado pelo operador e o segredo `OLLAMA_GATEWAY_TOKEN` com pelo menos 32 caracteres. O gateway deve autenticar o cabeçalho Bearer e encaminhar somente a API necessária ao Ollama. O deploy grava esses valores na configuração privada de execução. Não exponha a porta do Ollama diretamente à internet. O endereço é definido pelo operador, sem edição pelo hotel. O gateway remoto deve resolver para um endereço público e não aceitar redirecionamentos. Um servidor Ollama local no computador do hotel não é acessível automaticamente pela Locaweb.

As chaves OpenAI ficam cifradas por tenant usando `APP_KEY`. Prompts usam o pedido, informações do hotel e agregados históricos. Evite inserir dados pessoais nos pedidos e orientações de marca.

## Custos e segurança

Os limites mensais reservam uma estimativa por chamada antes de consultar o provedor. Falhas também consomem a reserva, pois o provedor pode cobrar a tentativa. O limite interno não garante o valor da fatura. Configure preços estimados coerentes com o modelo e monitore o painel do provedor. Para Ollama local, o custo estimado por texto pode ser zero, mantendo o limite de chamadas.

O modo proativo é opcional e cria até uma proposta por hotel por dia, respeitando a pontuação mínima e evitando duplicatas. A análise automática por IA também é opcional e limitada a uma por semana por campanha. Métricas são atualizadas em registros diários após o primeiro envio. Uma análise com falha exige nova solicitação manual.

O agente não executa comandos, não escolhe destinatários por texto livre e não envia campanhas sem aprovação e ativação. Os resultados do modelo são validados antes de persistir. O histórico de tarefas e consumo fica separado por hotel. Fontes externas são tratadas como dados e podem conter informações que exigem revisão.

## Atribuição e limites

O painel registra visitas, cliques, capturas, entregas e reservas atribuídas aos leads capturados por links da campanha. Cliques podem incluir verificadores automáticos. A atribuição não comprova causalidade e não mede abertura de e-mail. O retorno financeiro usa custos e margem informados pelo hotel. Sem esses valores, os indicadores correspondentes ficam indisponíveis.

## Testes

`tests/ai_campaign_smoke.php` usa respostas simuladas de OpenAI e Ollama e SMTP local. Valida geração, formatos, revisão, orçamento, isolamento, segmentação, A/B, consentimento, execução e análise. Execute somente em banco isolado com nome terminado em `_ci` ou `_qa_<hex>`. O smoke de produção cria dados temporários em transação e desfaz as alterações sem chamar provedores ou enviar mensagens.
