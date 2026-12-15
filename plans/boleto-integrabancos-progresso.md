# Boleto IntegraBancos — progresso da implementação

Plano de referência: [entrega completa](boleto-integrabancos-entrega-completa.md).

**Política vigente de consulta automática:** uma chamada do título por solicitação de emissão, alteração ou cancelamento, somente após quatro horas do envio sem conclusão. O incremento 3 abaixo substitui os intervalos progressivos e o teto de oito consultas descritos historicamente no incremento 2.

**Regra financeira confirmada:** o valor informado pelo banco é o total efetivamente pago, acumulado, de uma cobrança paga uma única vez. Pagamentos incrementais pertencem ao controle interno da parcela. O incremento 4 abaixo substitui as premissas anteriores de semântica desconhecida/configurável ou aplicação automática de diferenças acumuladas.

## Incremento 1 — consistência da emissão e interpretação de retornos

Data: 14/12/2026.

Status: implementado e validado nas suítes focadas. A feature completa permanece em desenvolvimento e ainda depende das demais entregas e de homologação bancária.

### Implementado

- O preflight de boleto bloqueia a cobrança, a conta a receber e a parcela antes de reler saldo e vencimento, na mesma ordem utilizada pela liquidação bancária.
- Valor, vencimento e conta financeira são reservados com o payload validado na mesma transação, antes do I/O externo.
- O adapter envia exatamente o snapshot reservado, sem reconstruí-lo a partir de cadastro/configuração alterados após a reserva.
- Parcela quitada, cancelada, desconsiderada, com método alterado, conta inválida ou contexto de empresa divergente não é enviada pelo preflight.
- Erros de validação do payload são registrados antes da reserva de envio, sem preencher `request_sent_at`.
- Reserva antiga com timestamp e sem snapshot não é considerada prova de falha local nem autoriza repetição do envio.
- O resultado do adapter e o ledger preservam o HTTP real do transporte, além do envelope e do estado bancário.
- Códigos 15, 17, 18 e 99, HTTP 408/429/5xx são tratados como resultados incertos de mutações, sem reenviar o boleto pela repetição do job.
- Rejeições de boleto por código 16 ou status 9 são processadas antes da falha genérica. Registro recusado, instrução recusada e contradição com título já registrado/recebido têm tratamentos diferentes.
- Rejeição explícita da requisição atual de alteração/cancelamento preserva os dados do título anteriormente confirmado e deixa a operação como falha. Alteração corrigida pode ser solicitada novamente.
- Rejeição tardia não desfaz recebimento, pagamento parcial ou cancelamento: abre revisão preservando o estado financeiro.
- A mensagem bancária do webhook é preservada durante sua conversão em observação do ledger.
- PDF, linha digitável e código de barras normalizados pelo adapter são persistidos, incluindo aliases que antes eram reconhecidos pelo provider mas perdidos no processamento.
- Para boleto, duas consultas negativas e tempo decorrido não liberam mais reemissão. A mensagem da interface explica a necessidade de evidência de falha anterior ao registro.

### Arquivos principais

- `app/Services/Financial/Banking/BankingOperationService.php`
- `app/Services/Financial/Banking/BankingEventService.php`
- `app/Services/Financial/Banking/Providers/IntegraBancosProvider.php`
- `app/Services/Financial/Banking/Providers/IntegraBancosResponse.php`
- `app/Jobs/ProcessBankSlipWebhookJob.php`
- `tests/Feature/Services/Financial/BankingOperationsTest.php`
- `tests/Feature/Services/Financial/BankSlipWebhookProcessingTest.php`

### Verificações executadas

1. Baseline antes das alterações: **99 testes aprovados, 745 assertions**, nas suítes `BankingOperationsTest` e `BankSlipWebhookProcessingTest`.
2. Depois das alterações: **169 testes aprovados, 1.128 assertions**, incluindo 21 cenários novos e as suítes de Pix e provisionamento:

   ```bash
   php artisan test tests/Feature/Services/Financial/BankingOperationsTest.php tests/Feature/Services/Financial/BankSlipWebhookProcessingTest.php tests/Feature/Services/Financial/PixChargeProcessingTest.php tests/Feature/Services/Financial/IntegraBancosProvisioningTest.php
   ```

3. Integridade financeira: **19 testes aprovados, 151 assertions**:

   ```bash
   php artisan test tests/Feature/Services/Financial/FinancialIntegrityTest.php
   ```

4. Pint aplicado aos sete arquivos PHP alterados e `pint --test` aprovado nesses arquivos; `git diff --check` aprovado.
5. `composer test` foi executado, mas interrompido pelo limite de execução de **600 segundos**, sem resultado consolidado da suíte completa. Não considerar a suíte completa aprovada.

### Limites desta entrega e próximos incrementos

- Os testes executados utilizam a configuração padrão de SQLite/cache em memória/fila síncrona. Os locks foram adicionados ao fluxo, mas concorrência bancária com processos reais em MySQL/Redis ainda precisa ser comprovada.
- Não foram feitas chamadas bancárias reais nem ativação de conexão de produção.
- O checkout já contém cadastro/provisionamento de integração e emitente; sua suíte foi incluída na verificação. A próxima etapa deve evoluir e homologar esses fluxos existentes.
- Completar as capacidades por banco/campo, incluindo bloquear a alteração Inter enquanto o contrato permanecer contraditório e restringir alteração de valor aos bancos que a suportam.
- Completar recuperação de instruções assíncronas, scanner/consultas programadas, lock ocupado, órfãos e deduplicação por identidade contratual.
- Completar coordenação das alterações locais e pagamentos que ocorram depois da reserva/envio, com propostas de alteração e revisão de divergências.
- Completar classificação dos demais códigos, códigos desconhecidos e resolução operacional de rejeições ambíguas; este incremento não representa cobertura integral do catálogo publicado.
- Completar estados de documento, impressão, segunda via, compartilhamento e comunicação.
- Completar identidade econômica/composição da liquidação, data de crédito, tratamento de devoluções e conciliação.
- Concluir a suíte completa em execução com tempo suficiente e realizar homologação de cada conexão conforme o gate do plano.

Não há migration nova neste incremento.

## Incremento 2 — capacidades por campo e recuperação por consulta

Data: 14/12/2026.

Status: implementado e validado nas suítes descritas abaixo. Esta seção atualiza as pendências do incremento anterior relativas às capacidades e ao scanner; não declara concluída a feature completa.

### Capacidades e alterações

- Snapshot local revisado para os nove bancos já cobertos na emissão: Asaas/Itaú permitem valor e vencimento; BB/Efí/Sicoob/Sicredi permitem somente vencimento. Cora/Santander continuam sem alteração. Inter foi bloqueado até resolver a contradição entre flag e schema publicados.
- A proposta inteira é validada antes de selecionar os campos enviados. Uma mudança de valor não suportada é recusada na aplicação, sem ser silenciosamente descartada ou agendada.
- `pending_update` guarda somente os campos permitidos. A confirmação compara os campos solicitados e preserva o valor anterior em alterações somente de vencimento.
- Valor bancário inesperado durante alteração de vencimento gera revisão; consultas posteriores não eliminam silenciosamente essa divergência.
- Ações de alteração e cancelamento de boleto não aparecem quando a capacidade não existe no perfil. A restrição também é aplicada no serviço. Erros de sincronização são apresentados em notificação persistente.
- Uma resposta de consulta de instrução antiga não pode confirmar/falhar uma operação mais recente. A observação permanece no ledger como superada; pagamento/devolução reportados pela consulta do título continuam sendo tratados.

### Recuperação implementada

Novo comando: `bank-slips:recover`, registrado no scheduler a cada minuto, sem sobreposição.

O scanner seleciona emissões enviadas em processamento/incertas, alterações e cancelamentos já iniciados e títulos registrados sem PDF/linha digitável persistidos. Não seleciona novas emissões ainda não enviadas, títulos pagos/cancelados, revisões ou conexões de outra empresa.

- Recupera exclusivamente por consulta; não emite, altera ou cancela automaticamente no banco.
- Reserva a publicação de cada consulta com prazo persistido, evitando que scanners concorrentes publiquem a mesma reserva.
- Consulta não publicada ou worker interrompido volta a ser elegível após o prazo; a unicidade do job e o lock da cobrança também protegem a execução.
- Consulta com lock ocupado é liberada para nova tentativa, sem fingir sincronização bem-sucedida.
- Limitador de chamadas por conexão é compartilhado pelas consultas do evento e do título.
- Intervalos progressivos e limite de consultas automáticas são persistidos. Ao atingir o teto, mantém o título e suas evidências, registra alerta e mostra “Acompanhamento necessário” na listagem.
- Consulta manual permanece disponível e pode retomar o acompanhamento após revisão do operador.
- Uma operação nova inicia um novo ciclo de recuperação. Confirmações que resolvem a pendência limpam o ciclo anterior.
- Jobs de consulta serializados antes deste incremento continuam válidos, sem exigir a nova flag de consulta automática no payload antigo.

### Suspensão de emissão

As telas Admin e Management agora oferecem `suspended` — “Emissão suspensa (acompanhar boletos)”. Esse estado bloqueia novas emissões/alterações, mas permite consulta dos boletos existentes. `inactive` continua fora da recuperação automática. Isso não substitui revogação de credenciais no provedor.

### Configuração inicial

Em `config/banking.php`, grupo `recovery`:

| Configuração | Valor inicial |
|---|---|
| `enabled` | `BANK_SLIP_RECOVERY_ENABLED`, padrão `true` |
| `batch_size` | 100 títulos por execução |
| `initial_delay_seconds` | 60 segundos |
| `dispatch_lease_seconds` | 900 segundos |
| `max_attempts` | 8 execuções automáticas com tentativa de consulta |
| `backoff_seconds` | 60, 120, 300, 900 e 1.800 segundos |
| `lock_release_seconds` | 60 segundos |
| `queries_per_connection_per_minute` | 10 chamadas de consulta por conexão/minuto |

São parâmetros operacionais locais, não SLAs/limites contratados com a IntegraBancos. Ajustá-los após homologação de custos e limites. A renovação OAuth não é contabilizada como consulta de boleto nesse limitador.

### Schema e ativação

Migration nova: `database/migrations/2026_12_14_000001_add_bank_slip_query_recovery.php`.

Acrescenta em `bank_slips`: `next_query_at`, `last_query_attempt_at`, `recovery_attempts`, `recovery_exhausted_at` e índice de seleção. Os campos são aditivos e não reaplicam efeitos financeiros históricos.

Aplicar a migration antes de executar workers/scheduler com este código:

```bash
php artisan migrate
```

Reiniciar os workers no procedimento de deploy utilizado pelo projeto. Garantir consumo da fila `banking` e scheduler ativo. Para execução local dedicada do worker:

```bash
php artisan queue:work --queue=banking
```

Para disparo manual do scanner, depois da configuração/homologação da conexão:

```bash
php artisan bank-slips:recover --limit=100
```

Esse comando publica consultas reais para conexões elegíveis. A migration e o scanner não foram executados no banco normal da aplicação durante esta implementação; as migrations foram exercitadas no banco de testes.

### Verificação

- Execução ampliada: **495 testes aprovados, 3 ignorados, 3.755 assertions**:

  ```bash
  php artisan test tests/Feature/Services/Financial tests/Feature/Services/AccountReceivable tests/Feature/Filament/Invoices/BankSlipFilamentTest.php
  ```

- Após o ajuste final de compatibilidade com jobs antigos, suíte específica: **30 testes aprovados, 210 assertions**:

  ```bash
  php artisan test tests/Feature/Services/Financial/BankSlipRecoveryTest.php
  ```

- Pint aplicado aos arquivos PHP envolvidos; `git diff --check` aprovado.
- Os três testes ignorados são opt-in de concorrência em MySQL. A verificação continua em SQLite/cache array/fila sync; interleavings de respostas e locks foram simulados, mas não substituem a execução com workers/Redis/MySQL reais.
- A suíte completa do projeto não foi repetida neste incremento; sua pendência registrada anteriormente permanece.

### Próximas entregas

- Consulta periódica de boletos já registrados **com documentos completos**, para recuperar pagamento sem webhook, e política pós-pagamento para devoluções/tardios. O scanner entregue é de pendências operacionais/documentais, não sincronização diária universal da carteira.
- Correlação e resolução de rejeições assíncronas ambíguas, órfãos e identidade/deduplicação de eventos e liquidações conforme contrato confirmado.
- Estados/versionamento de PDF, impressão agrupada, segunda via, link de compartilhamento e comunicação ao pagador.
- Coordenação de edições/baixas locais posteriores à reserva e homologação da composição de recebimentos.
- Capacidades homologadas por conexão, evolução dos demais bancos e validação concorrente em infraestrutura equivalente à produção.

## Incremento 3 — consulta única após quatro horas e aviso ao solicitante

Data: 15/12/2026.

Status: implementado e validado nas suítes abaixo, conforme as definições confirmadas pelo usuário.

### Regra vigente

1. Cada emissão, alteração ou cancelamento possui uma solicitação persistida em `bank_slip_requests`, vinculada à empresa, ao boleto, à tentativa e ao usuário solicitante.
2. O prazo começa na reserva do envio ao provedor, imediatamente antes do I/O. Tempo esperando na fila antes dessa reserva não consome as quatro horas.
3. Respostas intermediárias de processamento não reiniciam o prazo.
4. Se houver conclusão antes das quatro horas, não há consulta automática dessa solicitação. Um registro confirmado não entra em polling somente porque ainda falta PDF.
5. Sem conclusão, é permitida uma única consulta automática do **título**, após quatro horas. O scanner a cada minuto apenas verifica elegibilidade; não consulta a API a cada minuto.
6. A execução automática não consulta o evento e não repete o GET após rejeição OAuth. As requisições de obtenção/renovação de token são separadas da consulta do título.
7. O direito à consulta é consumido no banco antes do I/O. Timeout, resposta inválida, reentrega do job e reinício de worker não autorizam outra chamada automática.
8. Lock ocupado e limitador de chamadas podem adiar o job antes do I/O sem consumir a consulta. Se o processo morrer depois da reserva, o scanner identifica a consulta interrompida após dez minutos e informa que o resultado é desconhecido; não faz outra chamada.
9. Se a resposta ainda for processamento, mantém-se a pendência, sem classificar isso como erro e sem nova consulta automática. Webhooks posteriores e consultas manuais continuam funcionando.
10. Uma solicitação nova recebe sua própria janela e consulta; consultas manuais não repõem a consulta automática já utilizada por uma solicitação anterior.

### Notificações

- Erro conhecido na resposta inicial, no webhook ou na consulta gera notificação persistente no sino do **solicitante original**. Não é necessário aguardar quatro horas para avisar um erro já conhecido.
- Autoria é capturada na ação de emissão, alteração, cancelamento ou confirmação/cancelamento da fatura e transportada pelos jobs. Não é inferida a partir do usuário autenticado no worker nem distribuída para todos os usuários da empresa.
- A notificação identifica operação, boleto, pagador, código/mensagem e oferece link para acompanhamento.
- Há no máximo um aviso de erro por solicitação, persistido atomicamente com seu marcador. Consulta e webhook não duplicam esse aviso; detalhes posteriores continuam no histórico da solicitação/eventos.
- Destinatário inativo, removido da empresa ou sem acesso ao registro não recebe dados financeiros. Solicitações legadas sem autoria confiável mantêm o erro registrado, sem inventar um destinatário.
- Timeout continua sendo erro de comunicação/resultado desconhecido, não prova de rejeição do boleto. Erro de uma consulta manual não conclui, sozinho, a solicitação bancária original.

### Alterações técnicas

- Nova migration: `database/migrations/2026_12_15_000001_create_bank_slip_requests.php`.
- Novo modelo `BankSlipRequest` e serviço `BankSlipRequestService` para autoria, envio, conclusão, consulta única e notificação deduplicada.
- `BankSlipRecoveryService` deixa de reagendar consultas progressivas e usa a elegibilidade da solicitação persistida.
- `QueryBankSlipJob` separa a consulta automática única da consulta manual. O transporte IntegraBancos recebe uma opção explícita para não repetir autenticação nessa chamada automática.
- Confirmação válida de alteração por webhook encerra a instrução e aplica os campos solicitados; não exige uma segunda consulta automática para sair de pendente.
- O reset operacional conhece a nova tabela e respeita seu grafo de dependências.
- Removidos de `config/banking.php` os parâmetros de atraso inicial de um minuto, backoff e oito tentativas. Permanecem habilitação, lote, lease de publicação, espera de lock e limite de chamadas por conexão.

### Migração e ativação

```bash
php artisan migrate
```

A migration deve preceder a execução dos workers/scheduler com esta versão. Reiniciar os workers no procedimento normal de deploy e manter consumo de `banking` e scheduler ativo.

Para registros antigos, a migração preserva consultas já consumidas e não inventa autoria. Emissão usa `request_sent_at`; alterações/cancelamentos legados usam a última atualização persistida como referência conservadora, pois não havia timestamp específico de envio. Novas solicitações têm timestamp próprio e exato para a reserva do envio.

Não houve aplicação desta migration no banco normal da aplicação nem chamadas reais ao banco durante a implementação. A criação da tabela, a adoção legada e o rollback foram exercitados no banco de testes.

### Verificações

```bash
php artisan test tests/Feature/Services/Financial tests/Feature/Services/Company/CompanyOperationalResetTest.php tests/Feature/Filament/Invoices tests/Feature/Filament/Operation/ServiceOrderPixPaymentTest.php
```

Resultado: **531 testes aprovados, 3 ignorados, 4.096 assertions**. Os ignorados são opt-in de concorrência MySQL; não equivalem a homologação com workers/Redis reais.

Os cenários incluem resposta conclusiva antes do prazo, processamento intermediário, espera na fila, consulta única sem retry de autenticação, falha/interrupção, webhook tardio, deduplicação, autoria diferente do usuário do worker, revogação de acesso e migração de consultas legadas já consumidas.

Pint aplicado aos arquivos PHP envolvidos. A suíte completa do projeto continua com a pendência histórica registrada acima; a execução ampliada desta entrega cobre os conjuntos relacionados.

## Incremento 4 — recebimento bancário único e total acumulado

Regra confirmada pelo usuário em 15/12/2026: a cobrança é paga uma única vez no banco, e o valor retornado representa o total registrado como pago. A parcela interna pode continuar recebendo baixas incrementais por seus próprios fluxos.

### Implementado

- O domínio de liquidação compartilhado por boleto/Pix trata os retornos como totais acumulados, sem opção de interpretar cada webhook como dinheiro adicional.
- Mesmo total já confirmado por outra consulta, webhook ou identificador de evento não cria pagamento nem movimento de caixa novo e não altera a data do recebimento original.
- Total diferente após confirmação gera revisão. Não é calculada uma diferença a receber, mesmo que a parcela ainda possua saldo disponível.
- A primeira confirmação com valor diferente da cobrança exige composição/revisão; não são presumidos desconto, juros, multa ou pagamentos parciais bancários.
- Pagamentos internos anteriores não são subtraídos do valor retornado pelo banco. Exemplo: parcela de R$ 100, baixa interna de R$ 40 e boleto emitido para o saldo de R$ 60 podem ser encerrados com um único recebimento bancário de R$ 60.
- A resolução manual valida o total informado pelo banco, sem transformá-lo em delta, e impede criar um segundo recebimento bancário ativo para a mesma cobrança. É possível vincular uma baixa existente ou usar a correção explícita do recebimento anterior.
- Cobranças históricas com várias baixas confirmadas podem ser reconhecidas pelo total já representado, sem reaplicar efeitos financeiros ou modificar seu histórico.
- Configurações antigas `webhook_amount_mode` deixam de controlar o processamento. A seleção incremental/acumulado foi removida das telas Admin/Management; valores históricos armazenados não são utilizados para autorizar incrementos.

### Pontos ainda a confirmar nos testes bancários

- Campos e composição de juros, multa, desconto, abatimento e tarifas. Até sua confirmação, divergências seguem o fluxo de revisão/resolução assistida.
- Datas e fusos: o código existente utiliza `data_pagamento` nas consultas e `data_hora` nos webhooks. É necessário confirmar se o último é o instante do pagamento/liquidação ou apenas da atualização. Não foi inferida data de crédito.
- Protocolo de liquidação, se exposto, é útil para rastreio e conciliação. Com a regra de um pagamento por cobrança, a deduplicação do recebimento usa a cobrança vinculada à empresa/conexão e o total já confirmado; não depende de inventar um protocolo bancário. Identidade da entrega de webhook continua sendo uma questão separada do recebimento econômico.

### Verificações

```bash
php artisan test tests/Feature/Services/Financial/BankingOperationsTest.php tests/Feature/Services/Financial/BankSlipWebhookProcessingTest.php tests/Feature/Services/Financial/PixChargeProcessingTest.php tests/Feature/Services/Financial/IntegraBancosProvisioningTest.php tests/Feature/Services/Financial/BankSlipRecoveryTest.php
```

Resultado: **214 testes aprovados, 1.445 assertions**. A cobertura inclui reentrega com configuração incremental legada, webhook e consulta para o mesmo pagamento, preservação de data e caixa, não aplicação de delta sobre baixa bancária legada, baixas internas parciais e resolução de desconto seguida de reentrega.

Pint aplicado aos seis arquivos PHP envolvidos. Não há migration nova nem mudança na política de consulta única após quatro horas neste incremento.
