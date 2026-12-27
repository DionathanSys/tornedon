# Reforma tributária 2027 — continuidade

Ponto de passagem: fase 04 implementada e testada. Próxima execução: **fase 05 — motor de determinação e cálculo fiscal**. Este arquivo acompanha o commit da fase 04; conferir `git status` e `git log` antes de continuar.

## Objetivo e decisões definitivas do usuário

- Foco inicial: emissão prática e correta de NF-e e NFS-e para empresas do Simples Nacional.
- O responsável, auxiliado pelo contador, **informa manualmente** regimes, enquadramentos, classificações, percentuais efetivos e vigências. O sistema resolve os parâmetros, calcula bases/valores e preenche a nota.
- **Não integrar automaticamente** com PGDAS-D nem consultar/importar automaticamente alíquotas, regimes ou apurações. Não implementar apuração de DAS, RBT12, folha ou Fator R. A transmissão já existente pela IntegraNotas continua.
- Enquadramentos personalizados por empresa, padrões para revenda/fabricação própria/encomenda/serviços e exceções nos itens. Nenhuma alíquota deve ser presumida por falta de configuração.
- **Serviços incompatíveis: opção A escolhida.** Bloquear confirmação da fatura e orientar separação em faturas. Não implementar múltiplas NFS-e para a mesma fatura. A guarda precisa existir mesmo na confirmação sem emissão imediata; será a fase 06.
- Produtos de tratamentos diferentes podem ocupar a mesma NF-e com tributação individual.
- Split payment fica para etapa financeira posterior, fora deste escopo.

## Progresso real

| Fase | Entrega | Situação |
|---|---|---|
| 00 | Diagnóstico, contratos e regressões | Realizado localmente; pendências externas continuam |
| 01 | Perfil e histórico de regimes IBS/CBS | Implementado |
| 02 | Enquadramentos e percentuais por vigência | Implementado |
| 03 | Catálogo CST/cClassTrib e origem dos parâmetros | Estrutura de NF-e implementada; novo caminho ainda não conectado à emissão |
| 04 | Padrões, exceções, origem produtiva e lote | Implementado e testado |
| 05 | Determinação e cálculo dos impostos | **Próxima fase** |
| 06 | Compatibilidade das OS na confirmação | Pendente |
| 07 | Adequação efetiva da NF-e/validações/payload | Pendente |
| 08 | Adequação efetiva da NFS-e/RTC | Pendente |
| 09 | Prontidão fiscal, memória de cálculo e UX | Pendente |
| 10 | Preparação/migração das empresas existentes | Pendente |
| 11 | Homologação com provedor, XML e contador | Pendente |

Não confundir formulários e serviços de resolução disponíveis com emissão de 2027 homologada.

### Commits anteriores

- `9c6d5e0b`: fases 00/01, diagnóstico e vigências.
- `b019c82d`: fase 02, enquadramentos e alíquotas.
- `cd4108da`: fase 03, classificações e regras.
- Os três foram enviados para `origin/main`. A fase 04 e estes documentos estão no commit que contém este arquivo. Consultar o Git para verificar se houve push posterior.

## Fluxo do Tornedon que deve ser preservado

Requisições, OS e OP compõem uma fatura. Os produtos da OP chegam por requisições vinculadas: não somar novamente a OP (`InvoiceCompositionService`, `contributes_to_total=false`). A fatura concentra descontos/rateios e gera financeiro e documentos.

- **NF-e:** `InvoiceService` percorre requisições e mantém `requisition_item_id` em cada linha fiscal.
- **NFS-e:** `InvoiceService::buildSingleNfseItem` consolida serviços de várias OS em um item. O serviço representativo fornece códigos e ISS atualmente; escolhê-lo não resolve incompatibilidades tributárias.
- **Confirmação:** `InvoiceService::confirm` → `Services/Invoice/Actions/ConfirmInvoiceAction`. Entradas também por BPO, empenhos e Pix da OS. `InvoiceService::createFiscalDocument` pode confirmar diretamente via `syncInvoiceStatusAfterFiscalDocumentGeneration`.
- Preservar antecipações, transações, estoques, descontos combinados, rateios e isolamento por `company_id`.

## Componentes entregues e pontos de entrada

Todos os serviços fiscais abaixo ficam em `app/Services/Fiscal/`.

| Componente | Função / observação |
|---|---|
| `FiscalRegimePeriodService`, `FiscalRegimeResolver` | Histórico por empresa/data, sem sobreposição; ausência retorna null; não inventar vigência para 2026 |
| `FiscalRevenueService`, `FiscalEffectiveRateResolver` | Categoria ativa e percentuais vinculados ao regime e contidos na vigência; não reaproveitam vencidos |
| `IbsCbsCatalog` | Catálogo local `resources/ibs-cbs-catalog.json`: 18 CST e 173 classificações, datas, modelos, flags, `tpRBSN`; não contém percentuais de contribuintes |
| `FiscalRuleResolver::resolve` | Caminho legado, ignora regras com `ibs_cbs_source`; ainda usa relógio atual para vigência legada |
| `FiscalRuleResolver::resolveRtc` | NF-e apenas: usa data do contexto e regime vigente, especificidade e prioridade; empate gera erro |
| `FiscalRuleResolver::rtcParameters` | Parâmetros para conferência; recebe ID de enquadramento ou item de origem. Ainda não resolve sozinho os padrões/exceções da fase 04 nem calcula bases |
| `FiscalRevenueCategoryResolver::resolve` | Enquadramento específico ou padrão; valida tipo/atividade/empresa/classificação/data; retorna metadados e categoria, não impostos |
| `FiscalRevenueCategoryResolver::resolveFiscalItem` | Usa item fiscal, cadastro, requisição e OP para resolver enquadramento |
| `FiscalRevenueAssignmentService`, `FiscalRevenueAssignmentValidator` | Padrões, lote, integridade de vínculos e auditoria; trait `Models/Concerns/HasFiscalRevenueAssignment` protege produtos/serviços |

Modelos: `FiscalProfile`, `FiscalRegimePeriod`, `FiscalRevenueCategory`, `FiscalEffectiveRate`, `FiscalRule`, `Product`, `Service`.

Enums em `app/Enum/Tax/`: `IbsCbsRegime`, `IbsCbsSource`, `FiscalActivity`, `IbsCbsCst`.

### Campos e comportamento importantes

- `IbsCbsRegime`: ambos no DAS; IBS regular com CBS no DAS; ambos regulares. A modalidade mista exige fundamento e não é escolha livre independente de tributos.
- Percentuais em `FiscalEffectiveRate`: `ibs_rate` (IBS total no SN), `ibs_state_rate`, `ibs_city_rate` (regular/misto), `cbs_rate`, e ICMS/ISS opcionais. Strings decimais com quatro casas. Null não é zero.
- `FiscalProfile`: `default_resale_category_id`, `default_manufacturing_category_id`, `default_custom_manufacturing_category_id`, `default_service_category_id`.
- Itens: `fiscal_revenue_category_id`, `ibs_cbs_classification_code`; produto também `fiscal_activity`; serviço também `ibs_cbs_operation_code` (cIndOp, apenas formato validado).
- Categoria: `activity_scope` opcional restringe aplicação, enquanto `activity_type` é descrição livre. Categorias antigas sem scope continuam genéricas no seu tipo.
- **Nome enganoso no legado:** `is_custom_manufacturing` aparece na interface como **Fabricação Própria**. Na fase 04, esse indicador ou OP vinculada significam fabricação própria. Encomenda exige `fiscal_activity=custom_manufacturing` explícito. Revenda explícita conflita com origem produtiva. Não reinterpretar produtos existentes como encomenda.
- Padrões não regravam milhares de cadastros. Exceção inativa/inválida gera pendência, não fallback silencioso.

## Fase 05 — escopo e aceite

1. Conectar contexto/origem → regime vigente → enquadramento da fase 04 → regra da fase 03 → parâmetros da fase 02, mantendo a origem de cada decisão.
2. Separar determinação da base do cálculo dos valores. Reutilizar o motor existente (`FiscalDecisionService`, DTOs), sem criar motor paralelo. Criar componentes dedicados se necessário para base, cálculo decimal e snapshot.
3. Calcular IBS total SN e CBS; IBS UF/município regular e CBS quando cabível. Aplicar apenas grupos/classificações e regras verificadas. Reduções/diferimentos não podem ser inferidos só do CST ou nome da classificação.
4. Considerar descontos do item e da fatura, frete/seguro/despesas e exclusões documentadas. Não utilizar uma mesma base indiscriminadamente para todos os tributos. Não somar os destaques ao preço automaticamente.
5. Utilizar representação decimal/monetária consistente, sem `float` como cálculo definitivo. Verificar `MoneyCast` e armazenamento em centavos antes de escolher a implementação.
6. Preservar operações anteriores, origem de devoluções, descontos já rateados e documentos autorizados. Alterar configuração atual nunca deve recalcular nota autorizada.
7. Resolver null/zero/inaplicável explicitamente; apontar falta de regime, regra, enquadramento e alíquota. Evitar N+1 em faturas grandes.
8. Persistir memória de cálculo sem apagar referências das OS/requisições. A UI detalhada de memória é fase 09.

**Aceite:** testes independentes de transmissão para SN, regular/misto suportados, descontos, quantidades fracionadas, arredondamento, zero/inaplicável, pendências, vigência e devoluções. Testar também fatura com múltiplas origens e manter regressões. Não ampliar para fases 06–11 sem necessidade; documentar bloqueios contratuais concretos.

## Pendências e riscos para não perder no próximo chat

- Ler `plans/reforma-tributaria-2027-fase-00.md`: matriz dos contratos, fontes, exemplos e pendências fiscais/provedor. Detalhes da fase 04: `plans/reforma-tributaria-2027-fase-04.md`.
- A NF-e da IntegraNotas tem `imposto.ibs_cbs.simples_nacional` com IBS **total**, CBS e valores, diferente de `grupo_ibs_cbs` regular. Confirmar leiaute oficial vigente, bases, transição e regras de totalização antes de ativar emissão.
- NT 009 da NFS-e distingue base regular `vBC` e `vReceitaBrutaSN`, e prevê `regApIBSCBSSN`, `cAtvSN` e `gTribSN`. O schema nacional v2 consultado não mapeia explicitamente todos esses campos. Não inventar chaves. Confirmar responsabilidades de cálculo com IntegraNotas e contador. Regime do ISS (`regApTribSN`) não substitui regime IBS/CBS.
- `FiscalDecisionDTO` usa floats, base comum e converte percentuais ausentes em zero no legado. `SimplesNacionalStrategy` tem padrões PIS/Cofins; revisar por data, não remover globalmente.
- `PersistFiscalSnapshotAction` pode sobrescrever o snapshot de composição criado por `buildSingleNfseItem`. `InvoiceService` pode apenas registrar erro de resolução/persistência e prosseguir. Corrigir no fluxo pertinente sem esconder pendências.
- Fatura inclui deslocamento; consolidação fiscal de serviço soma itens separadamente. Conferir divergência antes de definir bases.
- Montadores podem substituir datas de rascunho por `now()`. Distinguir emissão, competência e fornecimento antes de escolher vigência.
- Grupos monofásicos, transferência e ajustes especiais não estão implementados. Catálogo não equivale a suporte de cálculo de todos os grupos.

## Banco, Git e validação

Migrations novas de 26/12/2026: `120000` (regimes), `130000` (enquadramentos/alíquotas), `140000` (origem em regras), `150000` (padrões/exceções). Foram aplicadas somente nas bases de teste, não na base de operação. Não houve autorização fiscal em homologação.

Última execução local: **62 testes aprovados, 318 asserções** (SQLite em memória):

```sh
php artisan test --filter='FiscalRevenueAssignmentTest|FiscalRevenueSettingsTest|FiscalRegimePeriodTest|FiscalRuleResourceTest|FiscalRuleResolverTest|ProductServiceTest|ServiceValidatorTest|DuplicateServiceActionTest|InvoiceServiceFiscalDiscountTest|ProductionOrderDestinationTypeTest' --compact
```

Outras regressões úteis: `BuildNfePayloadActionTest`, `BuildNfseNacionalPayloadActionTest`, `BuildNfseMunicipalPayloadActionTest`, `InvoiceTravelAmountTest`, devoluções e composição da fatura. Executar testes pertinentes às alterações, sem repetir toda a suíte desnecessariamente. Concorrência e precisão no banco de produção ainda exigem homologação em ambiente isolado.

Na última conferência havia trabalho alheio à reforma: `.obsidian/workspace.json`, `plano-integrabancos.pdf`, `relatorio-integrabancos.pdf`, `plans/integrabancos-prontidao-uso-geral.md`. Não incluir, excluir ou sobrescrever sem nova instrução.

O prompt de continuidade está em `plans/reforma-tributaria-2027-prompt-fase-05.md`. Ao concluir a próxima fase, atualizar este status com o que realmente foi entregue, testes e pendências, sem copiar código ou repetir a conversa inteira.
