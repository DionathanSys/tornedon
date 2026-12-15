# Boleto IntegraBancos — contrato pesquisado e plano de entrega completa

- Data do levantamento: 14/12/2026.
- Status: planejamento fundamentado em documentação pública e código; implementação e homologação ainda pendentes.
- Objetivo: entregar o ciclo operacional de boleto, do cadastro à liquidação e recuperação, utilizável sem correções manuais por SQL.
- Complementa `plans/integrabancos-prontidao-uso-geral.md`, aprofundando especificamente boleto. Em divergências de contrato, usar as evidências e ressalvas deste levantamento mais recente.

## 1. Fontes, evidências e limites

Fontes consultadas diretamente:

1. [Documentação oficial](https://app.integrabancos.com.br/docs): guia, exemplos de requisição/resposta, SDK e webhook.
2. [Schemas públicos da documentação](https://app.integrabancos.com.br/api/docs): bancos, autenticação, emissão, alteração, cancelamento, emitente, impressão e catálogo de erros.
3. Asset público utilizado pela documentação na consulta: `https://app.integrabancos.com.br/assets/index-lkx42w10.js`. Os exemplos de retornos e as regras textuais de webhook estão no frontend, não integralmente no JSON dos schemas. Esse nome pode mudar em novas publicações.
4. [Site oficial](https://integrabancos.com.br): contexto comercial e modalidades; não substitui o contrato por operação.
5. SDK instalado: `vendor/integrabancos/sdk-php/src/{Boleto,Controller,Crypto,Emitente,Services}.php` e exemplos em `examples/charge/`.
6. Implementação atual em `app/Services/Financial/Banking/`, modelos, jobs, controller, configuração e testes financeiros.

SHA-256 do corpo JSON de `/api/docs` consultado: `ad216e710c1cc2fedd02f9a44df786ce46534be17efb2843feacd37ffa88150e`.

**O que foi confirmado:** documentação publicada e comportamento estático do código. **O que não foi comprovado:** resposta real das contas contratadas, homologação por banco, disponibilidade/limites do contrato comercial, infraestrutura e dados de produção. Nenhuma chamada de emissão, configuração ou cancelamento foi feita. Nenhum segredo foi consultado.

Os exemplos abaixo são documentais e não evidência de operação real. Defaults de polling e estratégias de recuperação são propostas locais, não SLAs publicados pelo fornecedor.

## 2. Definição de feature completa

A entrega deve incluir:

- Integração/emitente/conexão configuráveis pela aplicação, com validação e homologação por banco e ambiente.
- Emissão manual por parcela e automática no faturamento; prevenção de dupla emissão concorrente.
- Valor, vencimento, pagador, conta, convênio, numeração e encargos coerentes com o título.
- Processamento assíncrono com estado compreensível, webhook e consulta de recuperação.
- PDF individual, segunda via do mesmo título, linha digitável e impressão agrupada.
- BolePix quando efetivamente suportado e homologado, como **uma única cobrança**, sem criar Pix independente concorrente.
- Alteração dos campos realmente suportados por banco, com confirmação posterior.
- Cancelamento/baixa bancária com confirmação, sem confundir com quitação da dívida.
- Liquidação financeira idempotente; parcial, juros, multa, desconto, tarifa, pagamento tardio e devolução com procedimento explícito.
- Link de compartilhamento, envio de cobrança e histórico de entregas; lembretes configuráveis e interrompidos quando o título deixa de ser cobrável.
- Central de pendências, reprocessamento seguro, alertas, permissões, auditoria e roteiro de operação.
- Migração assistida, testes de concorrência e homologação ponta a ponta antes de ativar produção.

“Completa” não significa que a API passe a suportar operações inexistentes. Em banco sem alteração/cancelamento, a limitação deve aparecer antes da emissão e haver fluxo operacional real. Se alterar e cancelar forem requisitos obrigatórios do negócio, esse banco não atende ao perfil completo e não será habilitado como tal.

## 3. Contrato de comunicação e provisionamento

### 3.1. Ambientes e autenticação

| Ambiente | Base usada pelo SDK e pelos exemplos de operação |
|---|---|
| Homologação | `https://hom-api.integrabancos.com.br/api/v1` |
| Produção | `https://api.integrabancos.com.br/api/v1` |

`POST /oauth/token`: `grant_type=password`, `client_id`, `client_secret`, `username`, `password`; renovação com `grant_type=refresh_token` e `refresh_token`.

Retorno documentado: HTTP 200, `sucesso=true`, `codigo=29`, `token_type=Bearer`, `expires_in`, `access_token`, `refresh_token`. O JSON público informa access token de 15 minutos e refresh de 43.200 minutos (30 dias). Persistir o vencimento com base no retorno; não fixar 900 segundos no domínio.

São três níveis distintos:

1. **Integração/software house por ambiente:** OAuth e chave de encriptação de 32 bytes.
2. **Emitente/empresa:** identificação cadastral e token usado no header `x-api-key`.
3. **Conexão bancária:** banco, credenciais bancárias, certificados, conta, convênio e capacidades.

Já existem `IntegraBancosIntegration`, `IntegraBancosIssuer` e vínculos em `BankAccountConnection`. Evoluir esses modelos, verificando migrations aplicadas e compatibilidade com conexões legadas; não criar outro cadastro equivalente.

### 3.2. Emitente e credenciais bancárias

| Operação | Endpoint | Resultado/conduta |
|---|---|---|
| Cadastrar emitente | `POST /emitente` | Exemplo atual retorna `codigo=10` e `token`; salvar como `x_api_key` criptografado |
| Atualizar emitente | `PUT /emitente` | `codigo=10`; requer contexto autenticado e `x-api-key` |
| Configurar webhook do emitente | `PUT /emitente/webhook` | `codigo=10`; URL validada por evento `TESTE` |
| Salvar credenciais do banco | `POST /cobranca/credenciais` | Payload criptografado; confirmar `codigo=10` antes de marcar configuração enviada |
| Autorizar Cora parceria | `POST /emitente/autorizacao` | Schema publicado para banco 403; retorno e ciclo do link precisam ser homologados caso essa modalidade seja incluída |

Cadastro do emitente: nome/razão social, CPF ou CNPJ, telefone, endereço, município/IBGE, UF e CEP, além de e-mail/logo/webhook opcionais conforme schema. O README instalado usa `response->x_api_key`, mas o exemplo atual da documentação usa `response->token`. O adapter deve aceitar somente aliases comprovados por fixtures, validar retorno não vazio e sinalizar incompatibilidade, em vez de concluir cadastro sem chave.

Conflito de emitente já cadastrado (`codigo=3`) não autoriza criar outra identidade: oferecer vínculo assistido com credencial válida; não assumir endpoint de recuperação que não foi documentado.

### 3.3. Endpoints de boleto

Os caminhos são relativos à base `/api/v1`:

| Operação | Método e rota | Corpo lógico antes da criptografia |
|---|---|---|
| Emitir | `POST /cobranca` | `codigo_banco`, `identificacao`, `numero`, `conta`, `pagamento`, `pagador`, `beneficiario` conforme banco |
| Consultar título | `GET /cobranca/{banco}/{identificacao}` | Sem corpo |
| Alterar | `PUT /cobranca` | Banco, identificação e apenas campos suportados pelo schema de alteração |
| Cancelar/baixar | `DELETE /cobranca` | Banco, identificação e motivo conforme banco |
| Consultar instrução | `GET /cobranca/{banco}/{identificacao}/{evento_id}` | Sem corpo |
| Solicitar impressão agrupada | `POST /cobranca/impressao` | Banco, identificação própria da impressão e `charges` com 1 a 12 identificações |
| Consultar impressão | `GET /cobranca/impressao/{banco}/{identificacao}` | Sem corpo; retorna `pdf` quando pronta |

O guia rápido também contém exemplos com `/charge`; a tabela de operações da própria documentação e o SDK usam `/cobranca`. **Não alternar caminhos após timeout.** Confirmar a rota suportada no sandbox, fixá-la no adapter e registrar a divergência ao fornecedor.

A criptografia de impressão deve ser confirmada na homologação do endpoint: o SDK instalado não contém esses métodos. Não inferir o envelope apenas do nome da rota.

### 3.4. Envelope, hash e valores

- Headers: `Authorization: Bearer ...`, `x-api-key`, `Content-Type: application/json`, `Accept: application/json`.
- Emissão no SDK: `{hash, payload}`; alteração/cancelamento/credenciais: `{payload}`.
- `payload`: Base64 de IV + tag + conteúdo cifrado com AES-256-GCM; chave de exatamente 32 bytes. No SDK, IV padrão do GCM e tag de 16 bytes.
- Hash de emissão: SHA-256 de `identificacao|documento_pagador|valor|vencimento`, conforme normalização do SDK. O SDK converte valor a float antes de compor o hash; vetor documental usa `150`, não `150.00`. Testar compatibilidade por vetor, inclusive decimais; não mudar hash e serialização por conveniência.
- Gerar IV aleatório em cada criptografia; nunca reutilizar o IV zerado do vetor didático.
- `identificacao`: no máximo 60 caracteres, estável entre tentativas da mesma cobrança. O hash não é prova de garantia universal de idempotência no banco.
- Valores enviados como strings decimais, sem separador de milhar. Cálculos locais em centavos/decimal exato, sem tolerância silenciosa de arredondamento.
- `numero` é número do documento, não o identificador bancário nem necessariamente o ID local. Respeitar limite e sequência por convênio; reservar número atomicamente quando exigido.
- Datas de envio `Y-m-d`; retornos exibem formatos ISO e `d/m/Y` em exemplos. Manter parser explícito e fuso de origem homologado; data inválida nunca vira `now()` para quitar título.

## 4. Matriz de bancos e diferenças de contrato

Matriz obtida de `banks[].data` e schemas `cobranca` atuais. “Sim” significa declarado no contrato, ainda sujeito à homologação da conexão. “PDF assíncrono” é a flag publicada, não promessa de prazo.

| Banco | Código | Alteração declarada / campos | Cancelamento | PDF assíncrono |
|---|---|---|---|---|
| Ailos | 85 | Sim / vencimento | Sim | Não |
| Asaas | 461 | Sim / vencimento e valor | Sim | Não |
| Banco do Brasil | 1 | Sim / vencimento | Sim | Sim |
| Banrisul | 41 | Sim / vencimento | Sim | Sim |
| Bradesco | 237 | Sim / vencimento | Sim | Sim |
| Cora | 403 | Não | Sim | Não |
| Efí | 364 | Sim / vencimento | Sim | Não |
| Inter | 77 | **Não na flag; schema contém vencimento** | Sim | Sim |
| Itaú | 341 | Sim / vencimento e valor | Sim | Sim |
| Iugu | 401 | Não | Sim | Sim |
| Mercado Pago | 323 | Não | Sim | Não |
| Santander | 33 | Não | Não | Sim |
| Sicoob | 756 | Sim / vencimento | Sim | Não |
| Sicredi | 748 | Sim / vencimento | Sim | Sim |

**Ajustes imediatos de contrato:** `config/integrabancos-contracts.php` cobre 9 bancos e permite alteração Inter. Bloquear a capacidade contraditória até confirmação, atualizar os perfis já suportados e incluir os outros 5 somente com validações/fixtures e homologação. Existir schema de alteração não se sobrepõe automaticamente à flag negativa.

### Informações para configurar cada banco

Campos abaixo pertencem a `autenticacao` na configuração remota; não são as credenciais OAuth da IntegraBancos:

| Banco | Credenciais obrigatórias no schema | Dados de conta/convênio obrigatórios para emissão |
|---|---|---|
| Ailos | `client_id`, `client_secret`; certificado condicional | `convenio`; número sequencial de até 9 dígitos; JWT do cooperado em `/bank-token` é requisito adicional descrito no schema, a detalhar se selecionado |
| Asaas | `client_secret` | Sem bloco de conta obrigatório |
| BB | `client_id`, `client_secret`, `id_aplicacao` | `convenio`, `carteira`, `variacao_carteira` |
| Banrisul | `client_id`, `client_secret` | `codigo_beneficiario` de 13 dígitos |
| Bradesco | `client_id`, `client_secret`, `certificado`, `certificado_senha` | Agência sem DV, conta sem DV |
| Cora direta | `client_id`, `certificado_chave_publica`, `certificado_chave_privada` | Sem bloco de conta obrigatório; parceria usa autorização por link |
| Efí | `client_id`, `client_secret` | Sem bloco de conta obrigatório |
| Inter | `client_id`, `client_secret`, `certificado_chave_publica`, `certificado_chave_privada` | Sem bloco de conta obrigatório |
| Itaú | `client_id`, `client_secret`, `certificado_chave_publica`, `certificado_chave_privada` | Agência, conta e carteira |
| Iugu | `client_secret` (API token) | Sem bloco de conta obrigatório |
| Mercado Pago | `client_secret` (Access Token) | Sem bloco de conta obrigatório |
| Santander | `client_id`, `client_secret`, `certificado`, `certificado_senha` | Convênio e espécie |
| Sicoob | `client_id`, `certificado_chave_publica`, `certificado_chave_privada` | Número do cliente, conta e modalidade |
| Sicredi | `client_id`, `client_secret` com significado específico no schema | Agência/cooperativa, beneficiário e posto |

Certificados/chaves são enviados em Base64 conforme schema; armazenamento, upload temporário e expiração devem ser tratados como credenciais. Para Iugu/Mercado Pago, o próprio tipo da credencial também determina ambiente; a flag local sozinha não isola testes.

### Validação de payload por perfil

Versionar um snapshot revisado de campos, formatos, limites, enumerações e capacidades; não depender do site de documentação em runtime. O JSON utiliza `required` booleano por propriedade e referências próprias, portanto não deve ser entregue a um validador JSON Schema genérico sem adaptação e teste.

- CPF/CNPJ alternativos com validação de documento; contatos e endereços da mesma empresa.
- Validar grupos opcionais somente quando fornecidos, inclusive obrigatoriedade condicional dos filhos.
- Validar limites de nome/endereço específicos; o limite genérico atual de 255 não atende todos os bancos.
- Não compartilhar o mesmo código numérico de juros/desconto/multa entre bancos: no BB, por exemplo, multa `1` é valor fixo; em outros perfis `1` é percentual. A UI oferece semântica de negócio e o adapter traduz por banco.
- Exibir dados financeiros padronizados: juros, periodicidade, multa, desconto, prazo e abatimento, somente quando suportados.
- Para Mercado Pago, validar janela publicada de vencimento de 1 a 30 dias, e-mail diferente do recebedor e eventual ajuste bancário de fim de semana. Para Iugu, schema declara mínimo de R$ 1,00 e vencimento não passado.
- Não enviar `valor` em alteração de banco cujo contrato aceita somente vencimento. Alteração de valor nesses bancos exige cancelamento confirmado e nova emissão, quando disponíveis.

## 5. Retornos da API e tratamento planejado

### 5.1. Três camadas independentes

1. HTTP/transporte: houve resposta válida? timeout? 401? 429? 5xx?
2. Envelope: `sucesso`, `codigo`, `mensagem`, `erros`, `detalhes`, `evento_id`.
3. Domínio: `dados.status.codigo` na consulta ou `status.codigo` no webhook; situação do título ou da instrução conforme endpoint.

Exemplo de aceite de emissão, **não de registro concluído**:

```json
{"sucesso":true,"codigo":4,"mensagem":"Aguarde o processamento da cobrança."}
```

Exemplo de aceite de alteração/cancelamento:

```json
{"sucesso":true,"codigo":4,"mensagem":"Aguarde o processamento da solicitação.","evento_id":"1"}
```

Persistir `evento_id` na operação e consultar a instrução. `dados.status.codigo=5` no endpoint de evento significa instrução processada; não significa boleto pago nem cancelado. Confirmar também o estado/dados do título.

Consulta documentada contém `dados.pagador_documento`, `pagador_nome`, `valor`, `valor_pago`, `data_geracao`, `data_vencimento`, `data_pagamento`, `data_cancelamento`, `pdf`, `linha_digitavel`, `nosso_numero`, `qrcode`, `pix_copia_cola`, `pix_protocolo`, `status`, `detalhes`. Muitos campos podem ser nulos. O exemplo apresenta `valor_pago` com status gerado e data de pagamento nula: **campo isolado nunca autoriza baixa**.

Rejeição pode chegar com **HTTP 200**, `sucesso=false`, `codigo=16` e `detalhes=[{codigo,mensagem}]`. Sucesso HTTP e aceitação de fila não são sucesso bancário.

### 5.2. Catálogo completo do envelope publicado e decisão local

| Código | Significado publicado | Tratamento planejado |
|---|---|---|
| 1 | JSON/campos inválidos | Exibir erros por campo; corrigir e criar nova tentativa apenas se rejeição anterior ao processamento estiver comprovada |
| 2 | HASH inválido | Falha de contrato/serialização; bloquear repetição automática e corrigir adapter |
| 3 | Recurso já existe | Para boleto, consultar a mesma identificação; não emitir outro. Para emitente, fluxo de vínculo assistido |
| 4 | Em processamento | Manter pendente mesmo se `sucesso=false`; programar consulta |
| 5 | Cliente não encontrado | Pendência de configuração/contrato; sem loop de emissão |
| 6 | Cliente inativo | Suspender novas emissões e orientar administração |
| 7 | x-api-key ausente/inválida nos exemplos | Revisar emitente/chave; não tentar corrigir renovando token OAuth do banco |
| 8 | Documento incorreto | Corrigir cadastro com validação de documento |
| 9 | Validação de webhook falhou | Manter onboarding pendente e diagnosticar URL, autenticação e resposta ao teste |
| 10 | Processado com sucesso | Aplicar conforme endpoint e status; não inferir quitação |
| 11 | Emitente não encontrado | Corrigir vínculo/chave, preservando cobranças históricas |
| 12 | Cobrança/evento/impressão não encontrados | Consulta negativa contextual; após envio incerto não libera reemissão só pelo tempo decorrido |
| 13 | Ação exige cobrança gerada | Consultar título e corrigir ação disponível; não forçar transição local |
| 14 | Banco não possui evento | Desabilitar operação na conexão e registrar divergência de capacidade |
| 15 | Retorno de integração com JSON inválido | Resultado técnico não confiável; consultar e abrir diagnóstico |
| 16 | Rejeição bancária | Interpretar detalhes e operação; rejeição de registro, alteração ou cancelamento têm efeitos distintos |
| 17 | Comunicação/timeout com banco | Mutação incerta; recuperar por consulta, sem repetir mutação cegamente |
| 18 | Erro ao recuperar/validar erro bancário | Preservar evidência e tratar como incerto se não houver prova de rejeição |
| 19 | Erro ao descriptografar | Corrigir chave/envelope; sem repetição cega |
| 20 | Cliente bloqueado | Suspender novas emissões e abrir pendência administrativa |
| 21 | Créditos insuficientes | Pendência comercial com alerta e retomada após recarga, respeitando situação da tentativa anterior |
| 22 | Autenticação no banco falhou | Corrigir credenciais/certificado bancário; diferente de token OAuth IntegraBancos |
| 23 | Não autenticado na IntegraBancos | Renovar OAuth uma vez sob lock; repetir somente após rejeição explícita anterior ao aceite |
| 24 | Falha no login | Corrigir credenciais da integração; interromper renovação repetitiva |
| 25 | Autenticação bancária não configurada | Concluir provisionamento da conexão |
| 26 | Falha ao configurar webhook no banco | Onboarding pendente; diagnosticar configuração remota |
| 27 | Webhook não processado pelo destino | Evidência de entrega falha; não é estado de pagamento; recuperar por consulta/reentrega |
| 28 | Webhook processado pelo destino | Confirmação de entrega; não é quitação |
| 29 | Login bem-sucedido | Persistir tokens/vencimento no contexto correto |
| 30 | Erro ao ler certificado | Validar arquivo, formato, senha e validade; corrigir configuração |
| 99 | Erro não catalogado | Registrar correlação, suspender repetição perigosa e consultar/revisar |
| Outro | Contrato desconhecido | Guardar resposta protegida, abrir revisão e não gerar efeito financeiro presumido |

O catálogo e os exemplos têm inconsistências, como código 7 também descrito para chave que não identifica emitente. Preservar código e detalhes reais, sem classificar somente por texto ou pelo status HTTP.

HTTP 429: respeitar `Retry-After` quando presente e limitar por integração; em mutação, consultar antes de repetir se aceite não puder ser excluído. HTTP 5xx, resposta vazia, HTML ou JSON inválido após envio: resultado incerto. Erro local comprovadamente antes do envio: falha corrigível. Não presumir que toda exceção significa que o banco não recebeu.

### 5.3. Estados bancários

| Status | Contexto | Efeito local |
|---|---|---|
| 0 / 1 | Pendente/enviado nas telas do fornecedor | Continuar processamento; sem documento pagável ou efeito financeiro presumido |
| 2 | Boleto gerado/alterado | Confirmar registro ou dados alterados; documentos são tratados separadamente |
| 3 | Pago/liquidado | Validar identidade, valor, composição e data; aplicar recebimento idempotente |
| 4 | Cancelado | Confirmar encerramento bancário; manter dívida se não houver outro fato financeiro |
| 5 | Evento processado | Confirmar instrução, depois consultar título; nunca interpretar como pagamento |
| 6 | Vencido | Indicador de atraso; não equivale a cancelado e pode receber pagamento |
| 7 | Pagamento devolvido | Revisão/contrapartida vinculada ao recebimento original, sem excluir histórico |
| 9 | Erro | Processar rejeição por operação antes do ramo genérico de falha |

Não usar uma enumeração única para status da consulta de evento e do título. Estados desconhecidos são persistidos e revisados.

## 6. Webhook: recepção, roteamento e recuperação

### Contrato confirmado

- Configurável por emitente: URL, método POST/PUT/PATCH e até 10 headers próprios. Adotar POST na aplicação.
- Ao configurar, recebe `evento=TESTE`; é necessário responder HTTP 200 em até 5 segundos.
- Guia informa reenvio até 3 vezes quando resposta não é 200; intervalos e política completa não estão especificados. Não depender somente desses reenvios.
- Eventos: `GERACAO`, `ALTERACAO`, `CANCELAMENTO`, `ATUALIZACAO`, `IMPRESSAO`.
- Campos: `assinatura`, `cnpj_cpf`, `evento`, `identificacao`, status, detalhes; opcionais `nosso_numero`, `valor`, `data_hora`, documentos e `pix_protocolo`.
- Exemplos publicados **não garantem `evento_id` no webhook**, embora alteração/cancelamento o retornem na resposta da requisição.
- `valor` é descrito como recebido em `ATUALIZACAO`; não há garantia suficiente de incremental/acumulado, composição ou ID universal de liquidação. `data_hora` é descrita como hora do evento, não comprovadamente data de crédito.
- Assinatura documental: Base64 de IV de 16 bytes + HMAC-SHA256 de 32 bytes + timestamp cifrado em AES-128-CBC; janela de 300 segundos. Isso é diferente da criptografia GCM do payload de envio e não autentica criptograficamente todo o corpo financeiro.

### Desenho planejado

1. Endpoint por **emitente e ambiente**, com identificador opaco e `X-Webhook-Token` forte configurado nos headers remotos; assinatura/documento também validados. A URL atual é por conexão, mas o cadastro remoto é por emitente: cadastrar uma URL por banco pode sobrescrever a anterior.
2. Procurar a identificação globalmente única dentro do emitente/ambiente, obtendo a conexão do título local; o webhook documentado não garante código do banco. Não rotear apenas por CNPJ. Sem correspondência única: inbox de órfãos para associação assistida.
3. Reservar namespace separado para identificação de impressão e de cobrança. `IMPRESSAO` não pode regredir estado do boleto ou gerar recebimento.
4. Recusar assinatura/token inválidos com 401/403. Corrigir o controller atual que retorna HTTP 200 com `ok=false`, inclusive no `TESTE`, para não validar configuração inválida.
5. Persistir inbox durável antes do 200 e despachar após commit. Se persistência falhar, retornar 503. Se despacho falhar após persistência, o scanner deve recuperar o item persistido.
6. Worker trata evento idempotentemente. Registrar entregas separadamente de observações de domínio e liquidações financeiras; assinatura variável não altera identidade econômica.
7. Manter rota antiga durante transição, com autenticação antiga e deduplicação compatível. Migrar webhook remoto apenas depois de publicar a nova recepção.
8. Para confirmação financeira, exigir autenticação adicional e obter evidência autenticada por consulta conforme perfil homologado; se valor/data/composição continuarem ambíguos, revisão explícita sem baixa automática.
9. Consulta programada recupera webhook perdido, erro interno e estados parados. Evento válido desconhecido é guardado para diagnóstico sem mutação financeira.

## 7. Máquina de estados e recuperação

Preservar a separação entre estado da cobrança, operação e documentos; evoluir os enums existentes com migrations compatíveis.

| Evento/condição | Cobrança/operação | Próxima ação |
|---|---|---|
| Preparação validada | `pending_registration` / ready | Executar preflight e reservar snapshot/numeração |
| Envio reservado | `processing` / sending | I/O fora da transação; persistir resposta |
| Código 4 | `processing` / pending | Consultar após intervalo configurado |
| Código 3 | Sem novo título | Consultar mesma identificação e comparar dados |
| Timeout/interrupção | `uncertain` / uncertain | Consultar; idade não autoriza reenvio |
| Status 2 confirmado | `registered` / confirmed | Documento pronto ou pendente independentemente |
| Registro rejeitado definitivamente | `registration_failed` / rejected | Corrigir com nova tentativa auditada conforme garantia de não registro |
| Alteração solicitada | `update_pending` / pending | Consultar evento e título; preservar versão confirmada anterior |
| Alteração rejeitada | Título confirmado anterior / operação rejected | Permitir corrigir/repetir instrução ou abandonar proposta, com auditoria |
| Cancelamento solicitado | `cancel_pending` / pending | Aguardar evento e consulta do título |
| Status 4 confirmado | `canceled` / confirmed | Encerrar apresentação pagável; manter recebível em aberto quando devido |
| Pagamento válido | `partially_paid` ou `paid` | Recebimento e movimento atômicos e idempotentes |
| Devolução/contradição | Revisão sem apagar estado financeiro | Vincular contrapartida e resolver explicitamente |

Operações terão histórico durável por tentativa: UUID, ator/painel ou sistema, versão do snapshot/hash, referência remota, início/fim, resultado, evidências, prazo de próxima consulta e erro classificado. Não sobrescrever a única tentativa anterior como forma de recuperação.

Reenvio é permitido quando existe prova de falha anterior ao aceite ou garantia contratual de repetição idempotente da mesma identidade. A regra atual de duas consultas negativas após cinco minutos deve ser substituída por política homologada, não promovida a garantia do fornecedor. Emissão substituta exige cancelamento confirmado quando o título anterior existir; título incerto bloqueia emissão concorrente.

### Consistência com a parcela

- Antes do primeiro envio: reler e bloquear parcela/cobrança na mesma ordem adotada pelo financeiro; recalcular saldo e vencimento, validar contexto/conta/conexão e persistir snapshot imutável.
- Snapshot e reserva precisam ser atômicos: hoje o builder grava snapshot posteriormente no caminho do provider. Fechar a janela entre reserva e construção usando dados congelados, não cadastro mutável.
- Pagamento ocorrido antes do job impede emissão de saldo quitado; parcial atualiza saldo antes da reserva.
- Depois do envio: edição local cria proposta pendente de instrução, não altera silenciosamente o título registrado. Se o banco não altera valor, oferecer cancelamento/substituição quando suportado.
- Baixa manual continua possível conforme permissão, mas deve verificar correspondência com a cobrança e encaminhar cancelamento/divergência. Não apagar pagamento real nem emitir outra cobrança para “resolver” inconsistência.
- Desativar novas emissões não impede consulta, webhook e acompanhamento do histórico. Separar suspensão de emissão de revogação efetiva da credencial; hoje a consulta exige conexão `active`.

## 8. Documentos, segunda via e comunicação

- Persistir campos normalizados do DTO no ledger e no título: PDF, linha digitável, código de barras quando retornado, nosso número e dados híbridos. O processador atual reinterpreta payload com menos aliases que o provider, perdendo campos já reconhecidos.
- Documento com estado próprio: pendente/pronto/desatualizado/falha. Registro bancário e PDF pronto não são o mesmo fato.
- Segunda via recupera o **mesmo boleto** por consulta/fluxo de documento. Não cria novo título, nova numeração ou nova cobrança por falta de PDF.
- `IMPRESSAO` atualiza pedido/documento correto; impressão agrupada tem identidade e consulta próprias, lote de 1 a 12 títulos da mesma empresa, emitente, banco e ambiente.
- Após alteração confirmada, renovar documento e versão apresentada. Não distribuir PDF antigo como se refletisse a alteração.
- Link público assinado/expirável com mínimo de dados, estado atual e indicação de homologação. Documento cancelado/rejeitado não aparece como cobrança pagável. Vencido segue regra real do banco, sem cancelamento artificial.
- Download/preview autenticado ou assinado. Se houver proxy/cache, validar origem HTTPS e destino permitido, tamanho/tipo, redirecionamentos e armazenamento privado. URLs externas do provedor têm validade a confirmar.
- Envio de e-mail e compartilhamento do link pela UI, com estado e tentativas independentes da emissão. Falha de e-mail nunca dispara nova emissão. Lembretes param em pagamento/cancelamento/revisão impeditiva.
- BolePix: uma identidade bancária e uma liquidação, mesmo com pagamento via código de barras ou QR. Não somar os dois canais nem criar `PixCharge` separada para o mesmo débito.

## 9. Liquidação, encargos e conciliação

1. Validar empresa/emitente/conexão/título/parcela/conta e identidade da transação antes do efeito financeiro.
2. Separar identificação da cobrança, entrega do webhook, instrução bancária e liquidação econômica. `evento_id` não será assumido como ID de pagamento; `pix_protocolo` ajuda em pagamentos Pix, mas não resolve todos os boletos.
3. Com ID estável homologado: índice único de liquidação no escopo contratual. Sem ID, usar confirmação autenticada e política homologada de total acumulado; pagamentos incrementais indistinguíveis vão para revisão. Hash de payload sozinho não é idempotência financeira.
4. Usar valor efetivamente pago e data bancária comprovada. **Remover fallback automático de `dados.valor` nominal para baixa** quando não houver garantia de recebimento; status pago com data/valor incompletos gera pendência, não crédito presumido.
5. Composição: principal liquidado + juros + multa - desconto/abatimento = bruto recebido; líquido = bruto - tarifa/retidos. Mapear no financeiro sem quitar principal com dinheiro que é encargo nem descontar tarifa duas vezes.
6. Parcial: registrar principal liquidado e manter saldo, conforme semântica homologada. Excesso, composição faltante ou divergência não é perdido: revisão com evidência e resolução auditada.
7. Baixa manual/automática já existente: associar somente quando houver correspondência inequívoca; não duplicar entrada de caixa. Desabilitar baixa automática por mero vencimento para recebíveis com cobrança bancária ativa, usando confirmação bancária como fonte de quitação.
8. Consulta e webhook concorrentes aplicam no máximo um efeito financeiro. Evento antigo não regride pagamento confirmado; pagamento tardio de título cancelado abre tratamento explícito.
9. Devolução: criar contrapartida vinculada ao recebimento original com motivo e evidência; não excluir baixa. Pedido de devolução ao banco não foi confirmado para boleto e não será simulado por estorno local.
10. OFX deve vincular crédito ao movimento já criado pelo boleto, inclusive líquido/tarifa; não criar segunda baixa. Validar identidade da conta e duplicidade entre períodos nos cenários de homologação que utilizem OFX.

Se o fornecedor não expuser a composição necessária, a funcionalidade completa inclui resolução assistida pela interface. Cobrança com encargo/desconto não será liberada como baixa automática integral sem contrato suficiente.

## 10. Ajustes na implementação atual

| Componente existente | Ajuste previsto |
|---|---|
| `config/integrabancos-contracts.php` | Snapshot atual, campos de alteração, formatos/enumerações, PDF e capacidades homologadas por conexão |
| `IntegraBancosPayloadBuilder` | Perfil completo, numeração, valores exatos, snapshot atômico e tradução de encargos |
| `BankSlipIssuanceService` / `BankSlipEligibilityService` | Conexão explícita/preferencial por ambiente/conta; homologação; uma cobrança ativa por parcela sob concorrência |
| `BankingOperationService` | Preflight boleto, histórico de tentativas e recuperação de envio/alteração/cancelamento; remover reenvio baseado apenas em espera/consultas negativas |
| `IntegraBancosProvider` / `BankSlipProviderResult` | HTTP real e classificação contextual; documentos normalizados; ID remoto e nosso número separados |
| `BankingEventService` | Rejeição antes de falha genérica; separar eventos de impressão/instrução; confirmar alteração por campos suportados; impedir regressão financeira |
| `BankSlipWebhookController` / `BankSlipWebhookService` | Roteamento por emitente, HTTP de rejeição correto, inbox durável e compatibilidade com rota legada |
| `BankSlipEvent` / `BankingEvent` | Migração da deduplicação legada e identidades distintas; sem reaplicar financeiro histórico |
| Jobs de registro/consulta/alteração/cancelamento | Reagendamento de lock ocupado, retomada de execução interrompida e consulta de histórico em conexão suspensa para emissão |
| `BankSettlementService` / `BankingResolutionService` | Valor/data/composição confirmados, identidade econômica, correspondência de baixa anterior e devoluções |
| `BankAccountConnection` / integração / emitente | Onboarding, credenciais remotas, rotação, estado e webhook por emitente; migração dos cadastros atuais |
| Recursos/actions Filament | Permissão por operação/registro, erro acionável, capacidades por campo e central operacional nos painéis utilizados |
| `routes/console.php` / Horizon | Scanner, consultas escalonadas, alertas e tratamento de fila morta |

**Correção do diagnóstico anterior:** o código atual já tem `IntegraBancosHttpServices` e `IntegraBancosBoleto`, que substituem o transporte do SDK, mantêm TLS validado em ambos os ambientes e acrescentam `_http_status`. Preservar essa melhoria. O DTO de boleto ainda informa `httpStatus=0`; propagar o status real e testar também OAuth, provisionamento e novos endpoints para não voltar ao transporte inseguro do SDK puro.

## 11. Modelo e migração propostos

Evoluir de forma aditiva, reaproveitando o que já existe:

- **Conexão:** rascunho/configuração validada/homologada/ativa/suspensa, capacidades e campos homologados, revisão do contrato, conexão preferencial, saúde e validade de certificado.
- **Cobrança:** snapshot enviado e versão confirmada, numeração reservada, nosso número, versão/estado do documento e próxima sincronização. Preservar vínculos históricos de conta/conexão.
- **Tentativas de operação:** tabela histórica somente onde os campos atuais não preservam múltiplas tentativas; uma operação mutável em voo por título, com identificador remoto e contexto de autorização.
- **Inbox/entregas:** escopo de integração/emitente/ambiente, hash canônico sem assinatura, número de entregas, vínculo resolvido/órfão e processamento. Migrar legado sem reexecutar efeitos.
- **Liquidações:** evidência bancária, identidade estável quando disponível, valores/composição/datas e vínculo com pagamento/movimento. Ausência de identidade confiável precisa de revisão, não índice artificial que colapse pagamentos legítimos.
- **Impressões e comunicações:** pedido, itens, documento/versão, canal, estado e tentativas de entrega.

Antes dos índices: inventariar duplicidades, conexões por empresa/banco/ambiente e cobranças incertas. Confirmar se uma credencial remota permite várias contas no mesmo banco: não afrouxar a unicidade local sem saber se uma configuração sobrescreverá a outra remotamente.

Migrar em etapas expandir → preencher/validar → migrar leitura/escrita → retirar legado em entrega posterior. Ter scanner de outbox/inbox para a janela entre commit e publicação na fila. Nenhum backfill recalcula baixas antigas automaticamente.

## 12. Filas, consulta e operação diária

- Usar fila `banking`, Redis/cache compartilhado, workers supervisionados e scheduler ativo. Seguir relação `timeout do I/O < timeout do job < TTL do lock < retry_after`, compatível com os valores atuais e a duração máxima real.
- Scanner periódico seleciona operações sem evolução, inbox pendente e documentos faltantes em lotes, sem sobreposição e com locks. O scanner agenda consulta; não reenvia mutações incertas.
- Política inicial proposta de consulta de pendências: 1, 2, 5, 15 e 30 minutos com jitter; depois espaçar e alertar. Intervalos/tetos por integração/banco devem ser homologados diante dos limites/custos do provedor.
- Títulos em aberto: consulta periódica e reconciliação diária por prioridade. Pagos/cancelados: manter janela pós-evento homologada para devoluções/pagamentos tardios; não descartar eventos posteriores por estado terminal.
- Falha de lock: reagendar de forma limitada; não concluir job como consulta bem-sucedida sem executá-la.
- Falha de credencial/bloqueio/crédito: suspender novas mutações afetadas, alertar e manter acompanhamento histórico quando houver credencial válida.
- Métricas: fila/idade, tempo até registro/PDF, títulos incertos, rejeição por código, webhooks inválidos/falhos, consultas, revisões, divergências financeiras e e-mails não entregues.
- Interface: motivo do problema, próxima ação, responsável, última evidência e última sincronização. Recuperação exige permissão/motivo e não pode criar dinheiro sem evidência.
- Permissões por consultar, emitir, alterar, cancelar, resolver recebimento/devolução e administrar integração; checar no serviço e não só na visibilidade do botão. Jobs registram ator e política de autorização na execução.

## 13. Plano de execução por entregas

Todas as entregas abaixo compõem a feature pronta; não encerrar no ponto em que o banco aceita uma emissão.

| Ordem | Entrega | Dependência | Critério de conclusão |
|---|---|---|---|
| 0 | Contrato revisado e fixtures por banco | Documentação + suporte/credenciais de homologação | Matriz por operação/campo; divergências externas registradas e capacidades desconhecidas bloqueadas |
| 1 | Adapter/retornos e transporte | 0 | Códigos, HTTP, status e documentos separados; vetores de crypto/hash e falhas catalogadas testados |
| 2 | Onboarding de integração/emitente/conexão | 1 | Cadastro, configuração de credenciais/webhook, autenticação e isolamento de ambiente pela UI |
| 3 | Emissão consistente e idempotência | 0–2 | Preflight com locks, snapshot atômico, sequência correta e nenhuma dupla emissão concorrente |
| 4 | Inbox, estados e recuperação | 1–3 | Webhook/consulta concorrentes, worker interrompido e falhas recuperáveis sem SQL |
| 5 | Alteração/cancelamento e reversão de faturamento | 3–4 | Confirmação bancária e saídas para rejeição/incerteza; operação sem capacidade não oferecida |
| 6 | Documentos, BolePix, impressão e comunicação | 3–5 | PDF assíncrono, segunda via sem reemitir, agrupamento e entrega rastreável |
| 7 | Liquidação completa e conciliação | 4–6 | Sem duplicar caixa; composição exata ou revisão assistida; devolução/tardio tratados |
| 8 | Central operacional, scheduler e alertas | 2–7 | Recuperação e alertas exercitados pelos operadores nos painéis previstos |
| 9 | Migração, homologação e produção | Todas | Evidências financeiras, testes de concorrência, runbook e ativação controlada aprovados |

Etapas 1 e preparação de onboarding podem evoluir junto da obtenção das respostas externas; regras de reenvio/liquidação não serão fechadas por suposição. Não estimar prazo sem equipe, banco alvo e disponibilidade de homologação. Cada entrega deve ser uma mudança verificável e com regressões focadas, preservando Pix nos serviços compartilhados.

## 14. Testes e critérios objetivos de pronto

### Regressões automatizadas obrigatórias

- Todos os códigos da tabela e combinações HTTP/envelope/status relevantes, incluindo HTTP 200 com código 16, código 4 com `sucesso=false` e código desconhecido.
- Schemas por banco: limites, documento, endereço, encargos, somente vencimento versus alteração de valor e Inter contraditório bloqueado.
- OAuth renovado por dois workers, credencial revogada e uma única repetição após rejeição explícita 23.
- Preparar R$ 1.000, pagar R$ 200 antes do job: emitir R$ 800 ou bloquear com motivo; quitar tudo: não emitir.
- Editar vencimento/pagador concorrentemente à reserva: payload enviado corresponde ao snapshot, sem mistura de versões.
- Dois cliques/jobs/faturamento repetido não criam dois boletos para o mesmo saldo.
- Matar worker antes do I/O, depois do envio e antes de persistir retorno: recuperar por consulta, sem novo boleto indevido.
- Consulta negativa e espera de cinco minutos não autorizam reenvio sem política contratual.
- Alteração rejeitada tem correção/repetição funcional; alteração incerta não sobrescreve versão confirmada.
- Cancelamento aceito só encerra apresentação após confirmação; pagamento concorrente não é perdido.
- `TESTE` válido responde 200 em menos de 5 segundos; inválido é recusado; persistência indisponível responde 503.
- Assinatura diferente na reentrega, webhook sem `evento_id`, evento fora de ordem, identificação desconhecida e duas empresas/conexões com IDs externos iguais.
- `IMPRESSAO` chega após pagamento: atualiza documento correto sem regredir financeiro.
- PDF atrasado, segunda via e impressão de 13 títulos dividida em lotes válidos; nenhum desses fluxos emite outro boleto.
- Mesmo pagamento via webhook/consulta/BolePix/OFX gera uma baixa e um movimento; ambiguidades são revisadas.
- Juros/multa/desconto/tarifa/parcial/excesso/devolução conferidos em centavos; data ausente não é substituída pela data atual.
- Usuário somente consulta não emite/cancela/resolve via serviço; tenant/painel e ator do job preservados.
- Suspensão de emissão mantém recepção/consulta histórica; reenvio de e-mail não reemite título.

Reutilizar `BankingOperationsTest`, `BankSlipWebhookProcessingTest`, `BankSlipFilamentTest` e suítes financeiras/OFX, acrescentando regressões significativas. Executar testes focados em cada entrega; na integração, `composer test`. Formatar PHP alterado com `vendor/bin/pint` restrito aos arquivos envolvidos.

Testes de concorrência bancária devem rodar em ambiente dedicado com banco equivalente à produção, Redis e workers reais. SQLite em memória/fila sync não comprova locks, índices e recuperação concorrente.

### Homologação externa por conexão

Registrar banco, conta, ambiente, revisão de contrato, payload/retorno sanitizados e responsável:

1. Credenciais, emitente e teste real de webhook.
2. Emissão aceita → registro confirmado → PDF/linha digitável conferidos.
3. Pagamento real permitido no ambiente → retorno → recebível/caixa → extrato, sem duplicidade.
4. Alteração de cada campo habilitado; PDF correspondente confirmado.
5. Cancelamento, rejeição, timeout/consulta e webhook perdido recuperado.
6. Encargos/desconto, parcial e eventos posteriores conforme disponibilidade real da modalidade.
7. Segunda via, impressão e comunicação verificadas com o operador.
8. Reconciliação diária do piloto e aprovação técnica/financeira.

### Gate de liberação

- [ ] Banco/conta alvo escolhidos e contrato comercial ativo, com credenciais/certificados válidos.
- [ ] Nenhuma capacidade é habilitada só pela existência de um schema ou anúncio comercial.
- [ ] Fluxos normais e exceções comuns têm saída pela aplicação, sem SQL manual.
- [ ] Boleto emitido corresponde ao saldo e ao snapshot confirmado; histórico não é reescrito.
- [ ] PDF pronto, segunda via, comunicação e baixa foram exercitados ponta a ponta.
- [ ] Nenhuma ambiguidade financeira gera baixa presumida ou repetição perigosa.
- [ ] Webhook, consulta, concorrência e migração não duplicam recebimento/caixa.
- [ ] Filas, scheduler, alertas e responsáveis estão operacionais.
- [ ] Piloto homologado com evidências, não apenas suíte com mocks.

Em incidente, suspender novas emissões/alterações da conexão afetada, preservando webhook, consulta e conciliação dos títulos existentes. Rollback de código não desfaz cobrança enviada ao banco.

## 15. Informações externas ainda necessárias

| Informação | Por que é necessária | Tratamento até confirmação |
|---|---|---|
| Banco(s), conta(s), convênio/carteira e operações obrigatórias | Define perfil e homologação | Base multi-banco pode avançar; conexão não é declarada pronta |
| Rota `/cobranca` versus `/charge` e contrato/versionamento | Evita incompatibilidade e tentativas duplicadas | Usar caminho atual do SDK até homologação; sem fallback após envio |
| Inter: flag sem alteração versus schema de vencimento | Define ação disponível | Alteração bloqueada |
| Unicidade, duração e comportamento do hash/identificação em repetição | Reenvio seguro após timeout | Consultar/revisar; não emitir de novo por ausência temporária |
| ID de liquidação e semântica de `valor`/`valor_pago` | Impede dupla baixa e parcial incorreta | Baixa só com evidência suficiente; demais casos em revisão |
| Fuso e significado de `data_hora`, pagamento e crédito | Data financeira correta | Parser explícito; não presumir que hora do evento é data de crédito |
| Composição de juros/desconto/tarifas | Baixa e caixa corretos | Resolução assistida para composição não comprovada |
| Reentrega, intervalos e geração da assinatura em retry | Recepção sem perda | Inbox durável e consulta de recuperação |
| Campos/identificação de `IMPRESSAO` e envelope do endpoint | PDF agrupado e correlação | Homologar antes de habilitar agrupamento |
| Validade/renovação de URLs de PDF | Segunda via e distribuição | Recuperação por consulta e erro acionável |
| Rate limits, custos e janela de consistência | Scheduler sustentável | Polling configurável e limitado; sem promessa de SLA |
| Escopo de credenciais por banco/conta no mesmo emitente | Evita sobrescrita remota de outra conta | Não liberar múltiplas configurações ambíguas |
| Eventos de devolução, tardio, protesto/negativação e BolePix | Ciclo real pós-emissão | Tratar evidências por revisão; instruções avançadas apenas quando contratadas/homologadas |

**Primeiro incremento de implementação:** fixar o contrato/retornos em testes e corrigir o preflight/snapshot de boleto, acompanhado do tratamento de rejeição por operação. Em seguida, onboarding e inbox/recuperação, antes de ampliar emissão aos novos bancos. O término da feature é o gate da seção 14, e não esse primeiro incremento.
