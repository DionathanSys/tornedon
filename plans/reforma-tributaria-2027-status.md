# Reforma tributária 2027 — continuidade

Ponto de passagem: fase 06 implementada e testada; próxima execução: **fase 07 — adequação efetiva da NF-e/validações/payload**. A fase 04 está no commit `d0678985` e a fase 05 no `d3000424`; esta atualização acompanha o commit da fase 06. Conferir `git status` e `git log` antes de continuar. Os bloqueios contratuais das fases 05/08 continuam descritos abaixo.

## Objetivo e decisões definitivas do usuário

- Foco inicial: emissão prática e correta de NF-e e NFS-e para empresas do Simples Nacional.
- O responsável, auxiliado pelo contador, **informa manualmente** regimes, enquadramentos, classificações, percentuais efetivos e vigências. O sistema resolve os parâmetros, calcula bases/valores e preenche a nota.
- **Não integrar automaticamente** com PGDAS-D nem consultar/importar automaticamente alíquotas, regimes ou apurações. Não implementar apuração de DAS, RBT12, folha ou Fator R. A transmissão já existente pela IntegraNotas continua.
- Enquadramentos personalizados por empresa, padrões para revenda/fabricação própria/encomenda/serviços e exceções nos itens. Nenhuma alíquota deve ser presumida por falta de configuração.
- **Serviços incompatíveis: opção A escolhida.** Bloquear confirmação da fatura e orientar separação em faturas. Não implementar múltiplas NFS-e para a mesma fatura. Guarda implementada na fase 06, inclusive na confirmação sem emissão imediata.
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
| 05 | Determinação e cálculo dos impostos | Motor interno NF-e implementado/testado; NFS-e e tratamentos especiais com bloqueios explícitos |
| 06 | Compatibilidade das OS na confirmação | Implementado/testado; revalidação na geração, fila e envio |
| 07 | Adequação efetiva da NF-e/validações/payload | **Próxima fase** |
| 08 | Adequação efetiva da NFS-e/RTC | Pendente |
| 09 | Prontidão fiscal, memória de cálculo e UX | Pendente |
| 10 | Preparação/migração das empresas existentes | Pendente |
| 11 | Homologação com provedor, XML e contador | Pendente |

Não confundir formulários e serviços de resolução disponíveis com emissão de 2027 homologada.

Estimativa indicativa de desenvolvimento: **cerca de 55%**, considerando as etapas 00–06 entregues com as limitações registradas nas fases 00/03/05. As etapas não têm pesos formais; esse percentual não mede prontidão para produção ou homologação.

### Commits anteriores

- `9c6d5e0b`: fases 00/01, diagnóstico e vigências.
- `b019c82d`: fase 02, enquadramentos e alíquotas.
- `cd4108da`: fase 03, classificações e regras.
- Os três foram enviados para `origin/main`. Fase 04: `d0678985`. Consultar o Git para verificar se houve push posterior.
- Fase 05: `d3000424` — motor interno de determinação/cálculo IBS/CBS. Commit criado nesta execução, sem push.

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
| `FiscalDecisionService::resolveRtcItem` | Conecta origem/atividade, regime vigente, enquadramento, classificação, regra e percentuais; devolve o DTO existente com memória decimal em `metadata.rtc` |
| `FiscalResolutionData` | Carrega configuração, produtos, requisições/OP e percentuais por documento, sem cache entre empresas/requisições HTTP |
| `FiscalBaseDeterminer`, `FiscalTaxCalculator`, `FiscalDecimal` | Separam composição/exclusões das bases e cálculo por tributo; centavos brutos + BCMath, arredondamento half-up por item |
| `FiscalReturnCalculation` | Preserva tratamento/percentuais/valores da memória autorizada e calcula a parcela devolvida, verificando vínculos e quantidades |

Modelos: `FiscalProfile`, `FiscalRegimePeriod`, `FiscalRevenueCategory`, `FiscalEffectiveRate`, `FiscalRule`, `Product`, `Service`.

Enums em `app/Enum/Tax/`: `IbsCbsRegime`, `IbsCbsSource`, `FiscalActivity`, `IbsCbsCst`.

### Campos e comportamento importantes

- `IbsCbsRegime`: ambos no DAS; IBS regular com CBS no DAS; ambos regulares. A modalidade mista exige fundamento e não é escolha livre independente de tributos.
- Percentuais em `FiscalEffectiveRate`: `ibs_rate` (IBS total no SN), `ibs_state_rate`, `ibs_city_rate` (regular/misto), `cbs_rate`, e ICMS/ISS opcionais. Strings decimais com quatro casas. Null não é zero.
- `FiscalProfile`: `default_resale_category_id`, `default_manufacturing_category_id`, `default_custom_manufacturing_category_id`, `default_service_category_id`.
- Itens: `fiscal_revenue_category_id`, `ibs_cbs_classification_code`; produto também `fiscal_activity`; serviço também `ibs_cbs_operation_code` (cIndOp, apenas formato validado).
- Fase 06: serviços têm `iss_withheld` opcional (null herda do perfil) e `ibs_cbs_personal_use` opcional (não inferir de consumidor final). A OS tem `service_city_code` opcional, código IBGE informado manualmente; vazio usa município do perfil/empresa. Esses campos estão nos formulários administrativo/mobile e nos validadores dos serviços.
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

### Fase 05 — entrega de 27/12/2026

- `ResolveFiscalContextAction` seleciona o caminho RTC pela data **informada no documento**, a partir de 01/01/2027. O caminho legado permanece para datas anteriores; chamadas de 2027 sem item/origens não podem recorrer aos padrões legados. Não há cálculo de DAS ou busca externa de parâmetros.
- NF-e: IBS total SN + CBS, IBS UF/município + CBS regular e IBS regular + CBS no DAS, conforme vigência. Enquadramento e classificação específicos são considerados antes da escolha da regra; conflitos/ausências geram pendência. Origem de OP participa da atividade e dos critérios da regra sem somar novamente a produção.
- O cálculo tributado suportado nesta entrega é a classificação **`000001`**, com percentuais manuais. Origem `none` validada pelo catálogo produz `not_applicable`, com base/alíquota/valor nulos; alíquota zero explícita produz valor `0.00`. Reduções, diferimentos e tratamentos especiais são bloqueados, não derivados do CST ou nome da classificação.
- Nova coluna `fiscal_rules.rtc_base_policy`, editável na regra: fundamento do contador (`basis`) e listas de exclusões (`sn`, `regular`). A ausência de fundamento ou da lista necessária bloqueia o cálculo; lista vazia explicitamente informada admite nenhuma exclusão. São utilizadas as parcelas **do item**: total − desconto combinado já rateado + frete + seguro + despesas. Não reaplicar o desconto do cabeçalho. Exclusões de ICMS/ISS/PIS/Cofins/IPI exigem valor existente em `tax_data`; o motor não inventa esses valores. Bases SN e regular são determinadas separadamente, inclusive no regime misto; os destaques não alteram preço ou financeiro.
- Valores monetários são lidos dos atributos brutos em centavos, inclusive representação decimal integral do banco; `MoneyCast::get()` não é usado no cálculo definitivo RTC. Percentuais/resultados são strings decimais e BCMath passou a ser requisito explícito em `composer.json`/lock. Nenhum pacote foi atualizado.
- Memória em `fiscal_snapshot.metadata.rtc`: empresa/data, documento/item/quantidade, contexto, perfil/vigência, categoria/atividade e fontes das decisões, requisição/OP, regra, parâmetros, componentes/exclusões/bases, percentuais, valores e arredondamento. A persistência é transacional, bloqueia o documento/itens e exige decisões completas e coerentes com os valores/origens atuais. Preserva a composição das OS e demais referências do snapshot. Documentos autorizados, confirmados ou cancelados não podem ser recalculados/substituídos por essas ações.
- Devoluções: uma linha de origem por linha devolvida, da mesma empresa/produto/unidade, com memória autorizada. Bases e valores **originais já arredondados** são proporcionados por quantidade, sem usar percentuais atuais; classificação e tratamento original são preservados mesmo com enquadramento posteriormente inativo. Confere quantidade vinculada e soma das devoluções não canceladas. `PurchaseReturnFiscalDocumentService` conecta o motor após criar os vínculos; falha desfaz a geração.
- Geração pela fatura em 2027 deixa de apenas registrar falhas de resolução/persistência: a falha é propagada e a transação é revertida. O validador de natureza/CFOP reconhece as regras RTC vigentes sem exigir configuração legada duplicada.

#### Limites efetivos e continuidade

1. A memória RTC é **interna**; esta entrega não converte o resultado para grupos da IntegraNotas. `FiscalDecisionDTO::toTaxData()` recusa recalcular essa memória pela base comum legada; o montador NF-e recusa emitir o novo snapshot até a adaptação da fase 07. `tax_data` existente é preservado, sem inserir grupos não verificados. ICMS/ISS e demais tributos legados de 2027 ainda precisam da política de transição/adaptação contratual; não foram presumidos a partir de padrões antigos.
2. **NFS-e de 2027 fica pendente no resolvedor**, com erro explícito, não com ISS legado e IBS/CBS inventados. O resolvedor/catálogo de regras da fase 03 é de NF-e; faltam regras de serviço verificadas, a conciliação do deslocamento com as bases e os mapeamentos/responsabilidades de `regApIBSCBSSN`, `cAtvSN`, `gTribSN`/`vReceitaBrutaSN` apontados na fase 00. Há infraestrutura decimal reutilizável, mas não se deve declarar cálculo NFS-e concluído. A guarda da fase 06 verifica compatibilidade dos parâmetros informados, sem suprir esses contratos.
3. Origem de devolução importada/antiga **sem memória RTC** não é reconstruída com alíquotas atuais: exige conferência do contrato e dos dados originais. Quantidades são validadas localmente; concorrência de devoluções e precisão do banco de produção ainda exigem homologação isolada.
4. Montadores legados ainda podem substituir datas pelo relógio atual. O novo motor determina pela data do documento e mantém a memória, mas emissão/competência/fornecimento e invalidação de rascunhos precisam ser alinhados nas fases 07/08 antes da liberação.

## Fase 06 — entrega de 27/12/2026

- Novo `app/Services/Invoice/InvoiceServiceCompatibilityService.php`: relê e compara **todos** os itens das OS por empresa/cliente e data aplicável, antes de escolher o serviço representativo. Serviços/categorias distintos podem compartilhar a NFS-e quando os parâmetros comuns forem equivalentes; nomes e IDs não definem compatibilidade tributária.
- Compara código fiscal normalizado conforme os montadores existentes, NBS, CNAE, município/local, alíquota/exigibilidade/retenção do ISS, regime/CST nacional e, para 2027, regime IBS/CBS, atividade SN, CST/cClassTrib, cIndOp, uso pessoal, tratamento e percentuais IBS/CBS/ISS do enquadramento. Dados RTC ausentes/vencidos não viram zero; zero explícito é preservado. Reutiliza `FiscalResolutionData` e o resolvedor de enquadramento com serviços/configurações carregados em lote, sem consultas por item. O catálogo continua sem fornecer percentuais.
- Em 2027, exige enquadramento/classificação/atividade SN quando aplicável e indicadores manuais que ainda não têm regra NFS-e verificada. Compara tributação integral `000001` e tratamentos `400`/`410` sem percentuais IBS/CBS; tratamentos especiais sem parâmetros verificáveis geram pendência. A compatibilidade não equivale a cálculo/transmissão RTC NFS-e liberados.
- Antes de 2027, mantém o caminho legado e compara os parâmetros existentes; serviços distintos exigem os códigos/NBS/alíquota necessários à consolidação. A guarda não se apresenta como checklist completo de prontidão de cadastros legados de um único serviço (fase 09).
- Divergências retornam OS, item, serviço e campos afetados. Entre OS, orienta separação em faturas; dentro da OS, orienta correção na origem, mesmo quando o conflito está em uma OS diferente da primeira. Não divide automaticamente a fatura nem cria múltiplas NFS-e.
- `ConfirmInvoiceAction::perform` chama a guarda dentro da transação e após carregar/bloquear a fatura, antes de alterações de pagamento, agendamentos, documentos, recebíveis e captura da confirmação. Cobre `generateFiscalDocuments=false` e a entrada direta do BPO. As entradas via `InvoiceService::confirm`, empenhos e Pix da OS usam essa mesma guarda.
- `InvoiceService::createFiscalDocument` valida antes de criar o cabeçalho, inclusive quando a geração direta confirma a fatura e quando se solicita somente a NF-e de uma composição com serviços. Escolher `nfse_service_id` não contorna incompatibilidades.
- O item consolidado preserva `fiscal_snapshot.service_compatibility` (assinatura, data, modelo, OS/itens e origem dos parâmetros), além das referências já existentes. Retenção específica é levada à decisão ISS; município fiscal da OS compatível é preservado no snapshot e usado pelos montadores nacional/municipal nos campos já existentes. O contrato IPM que força município próprio recusa substituição incompatível.
- `FiscalEmissionPreflightService` revalida antes de fila e envio; `SendNfeAction`/`SendNfseAction` também revalidam antes de reservar/alterar numeração. Para NFS-e, compara assinatura/vínculos salvos e os campos do item consolidado com as origens atuais, bloqueando rascunhos desatualizados ou alterações fiscais que tentem sobrepor as OS. Não modifica notas autorizadas.
- Nova migration `2026_12_27_130000_add_service_fiscal_compatibility_fields.php`; aplicada somente no SQLite de testes. Nenhuma alteração de estoque, preço, desconto combinado, financeiro ou documento autorizado foi introduzida pela guarda. Concorrência em banco de produção ainda depende de homologação isolada.

### Validação da fase 06

Bateria ampliada: **248 testes executados, 246 aprovados e 2 falhas anteriores à fase 06; 1.570 asserções executadas**. Os **29 cenários de `InvoiceServiceCompatibilityTest` passaram**, incluindo três OS com uma divergente, conflito interno, serviços distintos compatíveis, regimes SN/regular/misto, zero, parâmetros pendentes, vigências, isolamento, geração direta/serviço representativo, preservação de snapshot, nota única, revalidação pré-envio e consultas constantes para 1 versus 25 serviços. Passaram também os novos testes de rollback do Pix da OS e da finalização BPO, o salvamento dos indicadores manuais no formulário e as regressões de empenhos, composição/financeiro, descontos, deslocamento, montadores e filas.

```sh
php artisan test --filter='InvoiceServiceCompatibilityTest|InvoiceServiceFiscalDiscountTest|InvoiceTravelAmountTest|InvoiceCompositionHistoryTest|QuickSalesTest|ServiceOrderPixPaymentTest|CommitmentBillingTest|FiscalCalculationTest|FiscalRevenueAssignmentTest|FiscalEmissionPreflightServiceTest|BuildNfseNacionalPayloadActionTest|BuildNfseMunicipalPayloadActionTest|BuildNfsePayloadActionResolverTest|QueuedNfseEmissionFlowTest|QueuedNfeEmissionFlowTest|ServiceValidatorTest|DuplicateServiceActionTest|EditServiceOrderPerformanceTest' --compact
```

Falhas do BPO reproduzidas separadamente em worktree limpo do commit **`d3000424`**, usando o mesmo PHP/vendor, SQLite em memória e sem código da fase 06:

- `QuickSalesTest::test_sales_listing_keeps_queries_bounded_and_aggregates_summary_in_two_queries`: **260 consultas**, com limite esperado inferior a 250; repetição concentrada no controle de acesso da listagem.
- `QuickSalesTest::test_explicit_receipt_generates_real_payments_and_cash_once`: **“Informe a categoria financeira para registrar o recebimento.”**

Os testes/limites não foram suprimidos nem relaxados. O worktree de comparação foi removido após a verificação. `vendor/bin/pint --dirty` executado; `git diff --check` sem erros. O próximo trabalho funcional é a fase 07; as duas falhas preexistentes do BPO devem ser tratadas em tarefa própria.

## Pendências e riscos para não perder no próximo chat

- Ler `plans/reforma-tributaria-2027-fase-00.md`: matriz dos contratos, fontes, exemplos e pendências fiscais/provedor. Detalhes da fase 04: `plans/reforma-tributaria-2027-fase-04.md`.
- A NF-e da IntegraNotas tem `imposto.ibs_cbs.simples_nacional` com IBS **total**, CBS e valores, diferente de `grupo_ibs_cbs` regular. Confirmar leiaute oficial vigente, bases, transição e regras de totalização antes de ativar emissão.
- NT 009 da NFS-e distingue base regular `vBC` e `vReceitaBrutaSN`, e prevê `regApIBSCBSSN`, `cAtvSN` e `gTribSN`. O schema nacional v2 consultado não mapeia explicitamente todos esses campos. Não inventar chaves. Confirmar responsabilidades de cálculo com IntegraNotas e contador. Regime do ISS (`regApTribSN`) não substitui regime IBS/CBS.
- `FiscalDecisionDTO` mantém floats/base comum somente no caminho legado; RTC fica em `metadata.rtc` e não pode ser recalculada por esse caminho. Padrões PIS/Cofins antigos não são usados para resolver 2027; a transição de emissão depende das fases 07/08.
- Corrigidos na fase 05: preservação do snapshot de composição de `buildSingleNfseItem`, atomicidade da memória e propagação de pendências na geração da fatura de 2027. Guarda de compatibilidade das OS implementada na fase 06, sem liberar contratos RTC NFS-e pendentes.
- Fatura inclui deslocamento; consolidação fiscal de serviço soma itens separadamente. Conferir divergência antes de definir bases.
- Montadores podem substituir datas de rascunho por `now()`. Distinguir emissão, competência e fornecimento antes de escolher vigência.
- Grupos monofásicos, transferência e ajustes especiais não estão implementados. Catálogo não equivale a suporte de cálculo de todos os grupos.

## Banco, Git e validação

Migrations novas de 26/12/2026: `120000` (regimes), `130000` (enquadramentos/alíquotas), `140000` (origem em regras), `150000` (padrões/exceções); de 27/12/2026: `120000` (`rtc_base_policy`) e `130000` (indicadores do serviço e município fiscal da OS). Foram aplicadas somente nas bases de teste, não na base de operação. Não houve autorização fiscal em homologação.

Registro da validação da fase 05: **137 testes aprovados, 750 asserções** (SQLite em memória), além de `vendor/bin/pint --dirty`. A bateria mais recente da fase 06 está descrita acima:

```sh
php artisan test --filter='FiscalCalculationTest|FiscalRevenueAssignmentTest|FiscalRevenueSettingsTest|FiscalRegimePeriodTest|FiscalRuleResourceTest|FiscalRuleResolverTest|InvoiceServiceFiscalDiscountTest|BuildNfePayloadActionTest|BuildNfseNacionalPayloadActionTest|BuildNfseMunicipalPayloadActionTest|InvoiceTravelAmountTest|PurchaseReturnFiscalDocumentServiceTest|FiscalEmissionPreflightServiceTest|FiscalProfileValidatorTest|FiscalDocumentValidatorResolverTest|WarrantyRemittanceFiscalDocumentServiceTest|RepairReturnFiscalDocumentServiceTest' --compact
```

Cobertura nova: SN/regular/misto, bases distintas/exclusões, desconto combinado, quantidades fracionadas, half-up, zero/inaplicável, regra específica, classificação do item, vigência/pendências, isolamento, configuração carregada em lote (1 versus 25 produtos distintos), memória imutável/valores alterados, devolução tributada/inaplicável e integração da geração da devolução. Fatura com duas requisições (uma de OP) mantém linhas/origens/CFOP, R$ 300 brutos e R$ 45 de descontos sem somar OP; ausência de configuração reverte documento/financeiro. As OS da NFS-e legada sobrevivem à persistência. As regressões de preflight, montadores, deslocamento, garantias e retornos também passaram.

Na última conferência havia trabalho alheio à reforma: `.obsidian/workspace.json`, `plano-integrabancos.pdf`, `relatorio-integrabancos.pdf`, `plans/integrabancos-prontidao-uso-geral.md`. Não incluir, excluir ou sobrescrever sem nova instrução.

O prompt `plans/reforma-tributaria-2027-prompt-fase-05.md` é referência histórica. Para continuar, seguir a **fase 07 — adequação efetiva da NF-e/validações/payload**, preservando os limites das fases 05/08, as guardas da fase 06 e o fluxo da fatura. Conferir contratos antes de converter a memória RTC em payload, alinhar datas e validar totalização/transição sem recalcular documentos autorizados. Ao concluir, atualizar este status com entregas, testes e pendências reais.
