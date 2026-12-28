# Reforma tributária 2027 — continuidade

Ponto de passagem: **fase 11 em andamento**, com revisão contratual, matriz de homologação e reforço/testes locais da conferência XML. Execução externa aguarda indicação da empresa/ambiente de homologação e parâmetros confirmados pelo contador. Fases 09/10 commitadas em **`2c67cbb5`**, fase 08 em `d8b417a8`. Esta atualização acompanha o commit da preparação local da fase 11 e do manual operacional; o usuário solicitou o push, incluindo os dois commits fiscais anteriores ainda locais. Conferir `git status`, `git log` e o rastreamento de `origin/main` para confirmar o envio. Os bloqueios contratuais de transmissão continuam descritos abaixo.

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
| 03 | Catálogo CST/cClassTrib e origem dos parâmetros | Estrutura conectada à NF-e nos tratamentos suportados; especiais pendentes |
| 04 | Padrões, exceções, origem produtiva e lote | Implementado e testado |
| 05 | Determinação e cálculo dos impostos | Motor NF-e conectado; NFS-e integrado na fase 08, com limites contratuais explícitos |
| 06 | Compatibilidade das OS na confirmação | Implementado/testado; revalidação na geração, fila e envio |
| 07 | Adequação efetiva da NF-e/validações/payload | Conectado/testado: SN, regular avulsa e tratamentos sem cálculo; limites abaixo |
| 08 | Adequação efetiva da NFS-e/RTC | Regras/cálculo/memória/DPS regular conectados; SN/misto, especiais e municipal aguardam contrato/homologação |
| 09 | Prontidão fiscal, memória de cálculo e UX | Diagnóstico somente leitura, memória/simulação e recálculo explícito auditado implementados/testados |
| 10 | Preparação/migração das empresas existentes | Inventário somente leitura, roteiro de preparação manual e implantação documentados/testados; execução operacional não realizada |
| 11 | Homologação com provedor, XML e contador | **Em andamento**: matriz/revisão contratual e validação locais; transmissão/autorização externas aguardam ambiente/provedor/contador |

Não confundir formulários e serviços de resolução disponíveis com emissão de 2027 homologada.

Estimativa indicativa de desenvolvimento: **cerca de 85%**, considerando as entregas locais das etapas 00–10 e as pendências contratuais ainda relevantes, especialmente para NFS-e SN. As etapas não têm pesos formais; esse percentual não mede prontidão para produção ou homologação.

### Commits anteriores

- `9c6d5e0b`: fases 00/01, diagnóstico e vigências.
- `b019c82d`: fase 02, enquadramentos e alíquotas.
- `cd4108da`: fase 03, classificações e regras.
- Os três foram enviados para `origin/main`. Fase 04: `d0678985`. Consultar o Git para verificar se houve push posterior.
- Fase 05: `d3000424` — motor interno de determinação/cálculo IBS/CBS.
- Fase 06: `8c8696a2` — compatibilidade fiscal das OS no faturamento.
- Fase 07: `31a808f4` — cálculo RTC integrado ao payload e validação NF-e; enviado para `origin/main` nesta execução.
- Fase 08: `d8b417a8` — regras/cálculo/memória e adaptação NFS-e nacional, com bloqueios contratuais preservados. Commit criado na execução da fase 09, sem push.
- Fases 09/10: `2c67cbb5` — prontidão/memória/recálculo explícito e preparação fiscal das empresas; commit conjunto solicitado pelo usuário, sem push.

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
| `FiscalRuleResolver::resolveRtc` | NF-e/NFS-e separadas por `document_type`: data fiscal do contexto, regime, especificidade e prioridade; empate gera erro |
| `FiscalRuleResolver::rtcParameters` | Parâmetros para conferência; recebe ID de enquadramento ou item de origem. Ainda não resolve sozinho os padrões/exceções da fase 04 nem calcula bases |
| `FiscalRevenueCategoryResolver::resolve` | Enquadramento específico ou padrão; valida tipo/atividade/empresa/classificação/data; retorna metadados e categoria, não impostos |
| `FiscalRevenueCategoryResolver::resolveFiscalItem` | Usa item fiscal, cadastro, requisição e OP para resolver enquadramento |
| `FiscalRevenueAssignmentService`, `FiscalRevenueAssignmentValidator` | Padrões, lote, integridade de vínculos e auditoria; trait `Models/Concerns/HasFiscalRevenueAssignment` protege produtos/serviços |
| `FiscalDecisionService::resolveRtcItem` | Conecta origem/atividade, regime vigente, enquadramento, classificação, regra e percentuais; devolve o DTO existente com memória decimal em `metadata.rtc` |
| `FiscalResolutionData` | Carrega configuração, produtos, requisições/OP e percentuais por documento, sem cache entre empresas/requisições HTTP |
| `FiscalBaseDeterminer`, `FiscalTaxCalculator`, `FiscalDecimal` | Separam composição/exclusões das bases e cálculo por tributo; centavos brutos + BCMath, arredondamento half-up por item |
| `FiscalReturnCalculation` | Preserva tratamento/percentuais/valores da memória autorizada e calcula a parcela devolvida, verificando vínculos e quantidades |
| `NfeTransitionTaxes` | Transição manual de ICMS/PIS/Cofins/IPI, reutilizando bases e cálculo decimal existentes; não usa padrões de contribuições da estratégia legada |
| `NfeRtcTaxAdapter` | Converte/valida os grupos NF-e SN, regular e sem cálculo conforme o contrato v1 consultado; não inventa grupo misto |
| `NfeRtcDocumentService` | Determinação inicial de rascunho manual, coerência da memória/contexto, totalização decimal e conciliação de pagamentos antes da fila/envio |
| `NfseRtcParameters` | Conecta enquadramento/regime/regra NFS-e e percentuais manuais, incluindo padrões cIndOp/uso pessoal e exceções dos serviços |
| `NfseFiscalComposition` | Compõe valores decimais e referências de todas as OS, descontos combinados e deslocamento uma vez por OS |
| `NfseRtcDocumentService`, `NfseRtcTaxAdapter` | Memória/coerência NFS-e e adaptação dos campos DPS verificados; não inventam os campos SN ausentes do schema |
| `NfseRtcResultComparison` | Confere XML autorizado contra expectativas locais; grava diagnóstico em logs, sem importar taxas ou recalcular a nota |
| `FiscalReadinessService`, `FiscalDraftCalculation` | Diagnóstico e simulação transitórios, por empresa/documento/item e composição da fatura; não persistem cálculo nem geram efeitos de emissão |
| `FiscalDraftRecalculationService`, `FiscalWorkspaceAccess` | Aplicação explícita e transacional somente em rascunho permitido, com auditoria e rechecagem de permissões/estado |
| `FiscalCompanyPreparationService` | Inventário por empresa/data dos padrões, cobertura cadastral, revisão de percentuais e quantidade de regras, sem escrita; reutiliza resolução em lotes |

Modelos: `FiscalProfile`, `FiscalRegimePeriod`, `FiscalRevenueCategory`, `FiscalEffectiveRate`, `FiscalRule`, `Product`, `Service`.

Enums em `app/Enum/Tax/`: `IbsCbsRegime`, `IbsCbsSource`, `FiscalActivity`, `IbsCbsCst`.

### Campos e comportamento importantes

- `IbsCbsRegime`: ambos no DAS; IBS regular com CBS no DAS; ambos regulares. A modalidade mista exige fundamento e não é escolha livre independente de tributos.
- Percentuais em `FiscalEffectiveRate`: `ibs_rate` (IBS total no SN), `ibs_state_rate`, `ibs_city_rate` (regular/misto), `cbs_rate`, e ICMS/ISS opcionais. Strings decimais com quatro casas. Null não é zero.
- `FiscalProfile`: `default_resale_category_id`, `default_manufacturing_category_id`, `default_custom_manufacturing_category_id`, `default_service_category_id`.
- Itens: `fiscal_revenue_category_id`, `ibs_cbs_classification_code`; produto também `fiscal_activity`; serviço também `ibs_cbs_operation_code` (cIndOp, apenas formato validado).
- Fase 06: serviços têm `iss_withheld` opcional (null herda do perfil) e `ibs_cbs_personal_use` opcional (não inferir de consumidor final). A OS tem `service_city_code` opcional, código IBGE informado manualmente; vazio usa município do perfil/empresa. Esses campos estão nos formulários administrativo/mobile e nos validadores dos serviços.
- Fase 08: OS e documento fiscal possuem `service_provided_at` e `competence_at`, informados explicitamente. Regras possuem `document_type` (`nfe` por padrão), `service_id` opcional e padrões `nfse_operation_code`/`nfse_personal_use`. Regras NFS-e não recebem CFOP/natureza/critério de produto. Não alterar o modelo de regra existente para reinterpretá-la.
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

1. A fase 05 entregou memória **interna**. Na fase 07 ela passou a alimentar `tax_data` e o payload NF-e nos tratamentos suportados, mediante políticas manuais de transição/totalização. `FiscalDecisionDTO::toTaxData()` continua proibido para RTC, evitando recálculo pela base comum legada. Os limites atuais de ICMS/IPI/regime misto/financeiro estão na seção da fase 07.
2. Na fase 08, o resolvedor/cálculo NFS-e foi conectado e passou a considerar regras de serviço, bases distintas e deslocamento. **Transmissão NFS-e SN/mista continua bloqueada**: o schema nacional v2 não mapeia `regApIBSCBSSN`, `cAtvSN` e os dados de `gTribSN`. A memória local não resolve essa lacuna nem autoriza inventar chaves. A guarda de todas as OS continua ativa.
3. Origem de devolução importada/antiga **sem memória RTC** não é reconstruída com alíquotas atuais: exige conferência do contrato e dos dados originais. Quantidades são validadas localmente; concorrência de devoluções e precisão do banco de produção ainda exigem homologação isolada.
4. Na fase 07, a NF-e RTC passou a conservar as datas declaradas e bloquear rascunho de 2026 que tentasse atravessar a transição pelo relógio atual. O caminho legado anterior a 2027 foi preservado. Emissão/competência/fornecimento da NFS-e continuam pendentes da fase 08; não inferir fornecimento pela data da OS ou da movimentação.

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

Os testes/limites não foram suprimidos nem relaxados. O worktree de comparação foi removido após a verificação. `vendor/bin/pint --dirty` executado; `git diff --check` sem erros. As duas falhas preexistentes do BPO continuam registradas para tarefa própria.

## Fase 07 — entrega de 27/12/2026

### Contrato efetivamente conferido

Consulta manual do [schema NF-e v1 de criação da IntegraNotas](https://integranotas.com.br/api/schemas/nfe/create?versao=v1), sem dependência em execução nem importação de alíquotas:

- `itens[].imposto.ibs_cbs.simples_nacional`: exige `aliquota_ibs`, `valor_ibs`, `aliquota_cbs`, `valor_cbs`; IBS **total**, sem UF/município e sem campo de base nesse objeto.
- `grupo_ibs_cbs`: base única, IBS UF, IBS município, CBS e total de IBS. O subgrupo CBS é obrigatório dentro dele; não confundir o filho `regular` (tributação regular informativa) com a escolha de regime do contribuinte.
- Totais RTC em `totais.ibs_cbs`: `ibs_simples_nacional_total`, `cbs_simples_nacional_total` e os campos regulares `estadual_ibs_valor_total`, `municipal_ibs_valor_total`, `ibs_valor_total`, `cbs_valor_total`. Totalização comercial em **`totais.icms`**, com os nomes do schema; total fiscal em `totais.valor_total_rtc`. Participação do item em `valor_total_item`. Não criar chaves de base/total SN não expostas pelo contrato.
- IPI manual usa `codigo_enquadramento_legal` (`cEnq`), obrigatório dentro do grupo. PIS/Cofins são opcionais no contrato consultado; a aplicação da transição nesta entrega depende de confirmação manual por regra.
- A consulta ao portal oficial NF-e para confrontar NT/XSD retornou erro de transporte nesta execução. Não houve XML autorizado ou transmissão real: o teste do SDK é simulado. Homologação fiscal/provedor/contador permanece na fase 11.

### Integração e preservação do fluxo

- `NfeRtcTaxAdapter` converte a memória em grupo SN, grupo regular ou CST/cClassTrib sem grupos calculados (`400`/`410`). Não exige grupo regular em isenção/inaplicabilidade ou no SN. Valida combinação do catálogo, decimais, percentuais/valores presentes e grupos adicionais; não converte null em zero.
- `NfeTransitionTaxes` exige políticas manuais em `fiscal_rules.rtc_base_policy`, expostas no formulário: `contributions=omit_2027`, `ipi=not_applicable|provided`, `totalization=commercial|add_regular`, além das exclusões de base `icms` quando cabíveis. Sem confirmação não se libera a emissão, embora o cálculo interno continue disponível. Não há opção inferida pela falta de cadastro.
- ICMS resolve configuração manual do item/cadastro/regra/perfil, sem estratégia de defaults. Suporte delimitado: CSOSN `102/103/300/400` sem destaque; CST `40/41/50` sem destaque; CST `00` integral com grupo manual coerente ou alíquota/modalidade/base explicitamente configuradas. Base/valor do ICMS são calculados em decimal e podem alimentar a exclusão documentada da base regular IBS/CBS. Dados contraditórios não reclassificam automaticamente CSOSN para `900`.
- Não reaproveita 0,65%/3% de PIS/Cofins de estratégias antigas em 2027. Grupo PIS/Cofins manual conflitante gera pendência, em vez de ser apagado silenciosamente. IPI somente inaplicável confirmado ou grupo manual sem destaque com CST/cEnq; IPI tributado, crédito/ST e outros tratamentos não implementados geram pendência. Grupos fiscais adicionais desconhecidos não são descartados silenciosamente.
- Memória RTC passou à **versão 2**, com identidade fiscal do cabeçalho, entradas do item/unidades/valores, entrada tributária original, configuração utilizada e transição calculada. `PersistFiscalSnapshotAction` persiste o `tax_data` adaptado quando houver transição suportada, mantendo referências comerciais e composição. Memórias antigas/incompletas exigem revisão e regeneração/recálculo explícito; não são convertidas por suposição.
- Rascunho manual sem memória é determinado uma vez ao solicitar emissão por `NfeDocumentService::emitir`, dentro de transação, antes do preflight/fila. Memória já existente não é substituída silenciosamente em reenvios. Preflight, montador e envio direto relêem os dados e verificam contexto/configuração/entradas/impostos contra a memória antes da numeração. Alterações de regime, regra, percentuais, cliente, CFOP, NCM, quantidades, valores ou descontos geram pendência.
- NF-e da fatura mantém produto/quantidade/unidade/requisição e confere total/desconto contra as origens e o desconto já rateado. Produtos diferentes continuam tributados individualmente, sem consolidar linhas ou somar OP novamente. Notas autorizadas não são remontadas por esse caminho; utilizar payload/XML armazenados.
- NF-e RTC usa a **data declarada** de emissão e entrada/saída; somente completa horário ausente. Não troca parâmetros na virada de mês/ano por alterar a data para `now()`. Movimento anterior à emissão gera pendência. Rascunho de 2026 em tentativa de emissão de 2027 não é convertido silenciosamente para o novo período. Endereço do destinatário é resolvido pela empresa do documento e carregado uma vez por contexto, sem N+1.
- Payload RTC utiliza strings decimais/centavos brutos e BCMath para os valores definitivos, quantidades, preço tributável equivalente, bases e totais; o resultado não depende dos acumuladores float legados. SN não soma os destaques IBS/CBS ao preço. Exige declaração de formas de pagamento e conciliação com o total fiscal (ou `90/0,00` explicitamente informado), sem presumir `99/0,00` nem criar cobranças/recebíveis.
- Devolução parcial serializa os percentuais e valores originais proporcionalizados, inclusive os já arredondados, mantém chave/vínculos e não utiliza taxas atuais. Não reconstrói origem sem memória RTC/transição verificável.

### Limites concretos que continuam bloqueados

1. **Regime misto:** o grupo regular exige CBS e o grupo SN exige IBS. Não há representação verificada para CBS somente no SN com IBS regular nesses grupos. O motor interno continua calculando, mas emissão depende de confirmação do provedor/NT; não preencher campos inaplicáveis com zero fictício.
2. **Regular por fora:** nota avulsa admite `add_regular` manual, com total fiscal explicitamente composto. Em NF-e vinculada à fatura, valor positivo por fora que exceda a parcela comercial faturada é bloqueado. É necessária adequação própria da conciliação comercial/financeira antes de liberar esse caso; não aumentar preço, fatura ou recebível automaticamente. Zero regular explícito não é convertido em ausência.
3. **Especiais:** grupos com redução/diferimento, monofasia, crédito/ST, IPI tributado, itens fora do total e outros tratamentos não verificados continuam pendentes. Catálogo e schema não equivalem a implementação/homologação fiscal de todos os casos.
4. **NFS-e:** regras, bases, deslocamento e memória foram conectados na fase 08. Os limites de contrato/transmissão dessa fase estão abaixo; não há apuração do Simples.

### Validação da fase 07

**215 testes aprovados, 1.238 asserções**, com SQLite em memória e sem transmissão real. Inclui **34 cenários novos de `NfeRtcPayloadTest`**: SN/zero/inaplicável, regular avulsa, totalização por fora bloqueada na fatura, duas requisições com desconto rateado, devolução parcial e referência, quantidades fracionadas/half-up, transição ausente/contraditória, precisão do ICMS manual, rascunhos alterados, virada 2026/2027 e mês, endereço por empresa, prévia sem persistir número, imutabilidade autorizada e payload passando pelo SDK simulado (5023 não é autorização).

```sh
php artisan test --filter='NfeRtcPayloadTest|FiscalCalculationTest|FiscalRuleResolverTest|FiscalRuleResourceTest|FiscalRegimePeriodTest|FiscalRevenueSettingsTest|PersistFiscalSnapshotActionTest|FiscalRevenueAssignmentTest|InvoiceServiceCompatibilityTest|InvoiceServiceFiscalDiscountTest|InvoiceTravelAmountTest|BuildNfePayloadActionTest|NfeItemValidatorTest|FiscalEmissionPreflightServiceTest|QueuedNfeEmissionFlowTest|QueuedNfseEmissionFlowTest|PurchaseReturnFiscalDocumentServiceTest|BuildNfseNacionalPayloadActionTest|BuildNfseMunicipalPayloadActionTest|test_finalization_cannot_use_a_representative|test_incompatible_services_roll_back_pix' --compact
```

`vendor/bin/pint --dirty` aprovado. Os dois testes preexistentes do BPO documentados na fase 06 não foram suprimidos/relaxados; nesta bateria foram executados os cenários pertinentes de rollback BPO/Pix, sem repetir toda a suíte BPO. Não há migration nova na fase 07 nem aplicação de migrations na base de operação.

## Fase 08 — entrega de 27/12/2026

### Contratos e alcance real

- Conferidos manualmente o [schema nacional v2 da IntegraNotas](https://integranotas.com.br/api/schemas/nfse/create_nacional?versao=v2) e a [NT 009 v1.02](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc/nt-009-se-cgnfse-v1-02.pdf/@@download/file), especialmente pp. 7–10 e 22. Não há consulta de parâmetros fiscais em execução.
- A DPS recebe `servico.ibs_cbs.consumidor_final` (uso pessoal, não simples consumidor final), `codigo_fornecimento`, `situacao_tributaria` e `classificacao_tributaria`. O filho `regular` informa CSTReg/cClassTribReg, não é uma escolha livre de regime. Não foram inventados percentuais/valores IBS/CBS no JSON: o schema não os recebe. A NT descreve cálculo/validação no autorizador nacional; os valores manuais locais são expectativas de conferência, não substituição forçada dos valores do autorizador.
- **SN/misto continuam sem transmissão:** não há mapeamento verificado de `regApIBSCBSSN`, `cAtvSN` e `gTribSN` no schema v2. `regime_apuracao` é `regApTribSN` (ISS), não o regime IBS/CBS. O motor já calcula e persiste memória SN/mista, mas o envio é bloqueado antes de reservar RPS.
- Nacional regular, serviço interno ordinário e classificação `000001`: grupo DPS conectado com apenas os campos verificados, ISS explícito e responsabilidade de cálculo `provider` declarada na regra. Retenção do tomador usa `responsavel_retencao=2`; não envia o antigo valor `1`, nem a chave inexistente `valor_base_calculo_iss`. Não copia os grupos legados de PIS/Cofins/tributos totais para representar IBS/CBS.
- Municipal/IPM RTC, exterior, ajustes/deduções/benefícios, outras exigibilidades ISS, CST/grupos especiais e condicionalidade de grupos sem tributação permanecem bloqueados para emissão até contrato específico. Nacional em Pinhalzinho não é mais forçado à API municipal v1 somente pelo município; a exceção v1 continua restrita ao modelo municipal legado.

### Implementação

- A tabela/modelo/resolvedor **`FiscalRule` existente** passou a distinguir `document_type=nfe|nfse`. Dados antigos recebem `nfe`; nenhuma regra é reinterpretada. NFS-e admite serviço específico, padrão cIndOp/uso pessoal, prioridades e classificações do modelo correto, sem CFOP/natureza/critério de produto. O formulário salva essas regras e valida empresa/perfil/serviço. Não foi criado motor paralelo.
- `NfseRtcParameters` conecta período, categoria, regra e percentuais usando os resolvers existentes. Exceções do serviço vencem padrões da regra. cAtvSN é informado pelo contador e validado no domínio NFS-e da NT 009 (7–14 ou 90), sem reinterpretar códigos antigos nem calcular Fator R. Conflito entre ISS do serviço e do enquadramento gera pendência.
- Políticas manuais por regra em `rtc_base_policy`: fundamento, `contributions=omit_2027` e `nfse.{bases=nt009_2027,adjustments=none,travel=none|service,authority=provider}`. Não presumir ajustes ausentes, alíquotas zero, uso pessoal ou tratamento do deslocamento.
- OS/documento têm **`service_provided_at` e `competence_at` explícitos**, nos formulários e validadores. Serviço ordinário suportado: prestação/competência iguais, 2027–2032 e não posteriores à emissão. Não inferir da abertura/fechamento da OS ou de `movement_at`. Regime/regra/percentuais usam a prestação; emissão e competência declaradas ficam preservadas no payload. OS de datas diferentes exigem faturas separadas, antes de qualquer confirmação/financeiro.
- `NfseFiscalComposition` lê centavos brutos dos itens e o deslocamento em reais decimais (`travel_value` não usa MoneyCast), inclui o deslocamento **uma vez por OS**, soma descontos do item e da fatura já rateados e mantém referências de todas as OS/itens. Não soma OP ou produtos à base de serviços. Com desconto incondicional habilitado envia bruto/desconto; desabilitado representa pelo líquido, sem descontar novamente no cálculo.
- `FiscalDecisionService::resolveRtcNfseItem` reutiliza `FiscalBaseDeterminer`, `FiscalTaxCalculator` e BCMath. ISS calcula sobre líquido; receita/base SN não deduz ISS; base regular 2027–2032 deduz ISS conforme NT 009. Regime misto calcula IBS regular e CBS sobre base SN separadamente. `tpRBSN=0` não vira receita bruta; ausência de percentual não vira zero. Não há apuração DAS/PGDAS/RBT12/folha/Fator R.
- Memória em **`fiscal_snapshot.metadata.rtc_nfse`**: identidade/datas, entradas, contexto do provedor/município, regras/vigência, fontes, componentes comerciais, bases, percentuais e valores decimais. Arredondamento no item fiscal NFS-e consolidado. Persiste `tax_data.iss` e mantém a composição existente. O DTO não permite refazer essa memória pelo cálculo ISS float legado.
- `NfseRtcDocumentService` determina uma vez rascunho manual sem memória e revalida memória/empresa/cliente, dados, ISS, configuração e origens em preflight, montador e envio direto, antes do RPS. Mudanças de município, regra, percentuais, datas ou valores exigem revisão/regeneração explícita. Notas autorizadas não são recalculadas nem têm valores alterados.
- `NfseRtcResultComparison` foi ligado à consulta e ao webhook de autorização. Confere XML recebido contra a memória local, sem novas consultas fiscais nem importação de taxas, e grava apenas diagnóstico em `logs.rtc_nfse_comparison` (`matched|different|pending`). Falta de XML/campo é pendência, nunca zero. Divergência não altera nota autorizada, catálogo ou financeiro. Conferência regular completa de totais depende do XML de homologação; resultado fica pendente quando só bases/ISS puderam ser conferidos. Webhook mantém HTTP 200 e a validação existente de assinatura.
- Migration **`2026_12_27_140000_add_nfse_rtc_rules_and_service_dates.php`**, aplicada somente no SQLite de testes; nenhuma migration aplicada na base operacional. Rollback não converte/apaga regras NFS-e existentes para forçar CFOP não nulo.

### Validação e continuidade

- Bateria ampliada concluída durante a implementação: **248 testes aprovados, 1.531 asserções**. Incluiu regressões de regras/regimes, NF-e, NFS-e legada, faturas/descontos/deslocamento, filas, consulta e webhook, além dos cenários pertinentes BPO/Pix.
- Após os últimos reforços de contexto/município e bloqueio de entrada, rodada final focada: **93 testes aprovados, 699 asserções**, incluindo **21 casos de `NfseRtcTest`**, os 34 da NF-e, 29 de compatibilidade e consulta/webhook. Uma repetição da bateria ampliada foi interrompida pelo usuário e **não foi registrada como concluída**. `vendor/bin/pint --dirty` aprovado; `git diff --check` sem erros.

```sh
php artisan test --filter='NfseRtcTest|InvoiceServiceCompatibilityTest|NfeRtcPayloadTest|ConsultNfseActionTest|NfeWebhookControllerTest' --compact
```

As fixtures de compatibilidade foram atualizadas para datas/regras NFS-e explícitas e códigos oficiais de atividade. Ausência de classificação no serviço pode agora herdar regra válida; exceção explícita sem regra compatível continua bloqueada. As duas falhas históricas do BPO registradas na fase 06 não foram suprimidas/relaxadas. Não houve transmissão real nem autorização em homologação nesta fase. A etapa seguinte é a **fase 09**, apresentando esses limites/pendências na prontidão e na memória de cálculo, sem liberar SN/misto por chaves ou zeros inventados.

## Fase 09 — entrega de 27/12/2026

- Novas ações compartilhadas **“Prontidão e memória fiscal”** e **“Revisar e recalcular tributos”** nos documentos fiscais, incluindo cabeçalho, listagem e relação da fatura. Reutilizadas nos painéis administrativo e BPO, com mapeamento correto de `view` versus `update`. Faturas possuem ação de prontidão da composição no administrativo/BPO, sem confirmar, gerar notas ou criar financeiro.
- `FiscalReadinessService` separa **cálculo local**, **payload RTC** e **homologação**. Cálculo disponível não significa payload disponível; payload local válido não significa homologação. Homologação não é presumida pelo diagnóstico. NFS-e SN/mista continua calculável localmente e bloqueada na emissão por contrato. Contratos pendentes e cadastros locais incompletos são apresentados separadamente, com campo/item/OS e orientação de onde corrigir.
- `FiscalEmissionPreflightService::validateForInspection` reutiliza os controles locais existentes, mas **não prepara estoque nem consulta candidato à numeração**. Na inspeção, agrega erros cadastrais mesmo quando a coerência/contrato já estiver pendente. Os caminhos de fila/envio mantêm o comportamento de efeitos e o bloqueio antecipado anteriores. Não há consulta ao provedor, importação de taxas, reserva de RPS/NF-e, emissão ou alteração do banco pelo diagnóstico.
- `FiscalDraftCalculation` simula o cálculo por meio do `FiscalDecisionService` existente e das entradas tributárias originais, em clones dos itens. Não salva modelos. Permite mostrar memória registrada versus proposta, ausente/coerente/desatualizada, sem transformar impostos já gerados em entradas duplicadas. Não cria motor ou fonte de percentuais paralelos.
- A memória mostra regime, CST/cClassTrib, perfil/vigência/regra/enquadramento, origem das decisões, referência de requisição/OS, bases/exclusões, percentuais, valores, composição/deslocamento e arredondamento. Dados decimais registrados são exibidos sem aritmética float; zero, inaplicável e não informado ficam distintos. Snapshot técnico completo e conferência do XML NFS-e estão disponíveis em detalhes, com texto escapado para impedir execução de HTML do cadastro.
- Documentos autorizados/finalizados, em fila/processamento, com chave/consumo de sequência/solicitação de emissão, importação, histórico operacional ou efeitos já processados não podem ser recalculados. A consulta desses estados mostra somente memória registrada, **sem resolver parâmetros atuais** e sem afirmar que a nota está pronta para nova emissão. Dados legados sem memória RTC não são reconstruídos por suposição.
- O recálculo é uma ação explícita após a revisão/simulação. Ao aplicar, revalida permissões e estado no servidor, bloqueia fatura/documento/itens, calcula todos os itens antes de persistir e falha atomicamente se uma linha for inválida. Não altera quantidade, preços, descontos, frete/despesas, origens, financeiro, estoque ou numeração. NF-e faturada mantém validação contra a requisição e o rateio originais. Configuração inválida não gera fallback silencioso.
- Auditoria **`fiscal_document.rtc_recalculated`** identifica empresa/ator e impostos anteriores/propostos. Recalcular não envia a nota nem desbloqueia contratos pendentes. A notificação remete às pendências remanescentes quando houver cálculo local válido, mas payload indisponível.
- `FiscalWorkspaceAccess` exige vínculo ativo, usuário/empresa ativos e permissões/escopos existentes. Recálculo exige visualização e atualização, verificadas novamente após o bloqueio. Não há bypass por administrador global, `company_id` fornecido pelo cliente ou vínculo revogado. A leitura de notas geradas na prontidão da fatura respeita também o escopo de `fiscal_documents.view`.
- Nenhuma migration nova ou alteração de banco operacional nesta fase. A UI continua usando os dados/memórias já existentes; cadastros e percentuais continuam manuais. Preparação em lote das empresas e homologação continuam nas fases 10/11, sem liberar contratos, apurar Simples ou recalcular notas autorizadas.

### Validação da fase 09

- Duas baterias concluídas: **113 testes / 727 asserções** de domínio, NF-e/NFS-e, preflight e compatibilidade; **37 testes / 347 asserções** de UI administrativo/BPO, ações de fatura e desempenho de listagem. **150 testes aprovados** nessas baterias.
- Após refinamento para agregar erro cadastral junto ao bloqueio de contrato, rodada final focada: **19 testes de `FiscalWorkspaceTest`, 103 asserções, todos aprovados**. Abrange inspeção sem efeitos, simulação versus aplicação explícita, atualização de taxa sem repricing, preservação de referências, auditoria, rollback de todas as linhas, sete estados não editáveis, usuário somente leitura, revogação/desativação, empresa errada, ações Livewire, escape de HTML, endereço pendente e NFS-e SN recalculada sem desbloquear transmissão.

```sh
php artisan test --filter='FiscalWorkspaceTest|NfseRtcTest|NfeRtcPayloadTest|FiscalEmissionPreflightServiceTest|PersistFiscalSnapshotActionTest|InvoiceServiceCompatibilityTest' --compact
php artisan test --filter='InvoiceFiscalActionsTest|FiscalDocumentsWorkspaceTest|AdminFiscalDocumentListingTest' --compact
php artisan test tests/Feature/Services/Fiscal/FiscalWorkspaceTest.php --compact
```

`vendor/bin/pint --dirty` e `git diff --check` aprovados. As regressões de consultas constantes por linha/ação nos painéis passaram. As duas falhas históricas de `QuickSalesTest` registradas na fase 06 não foram alteradas/suprimidas; esta etapa executou os testes específicos dos espaços fiscais e ações de fatura, não toda a suíte de vendas rápidas. Não houve transmissão real ou autorização em homologação.

## Fase 10 — entrega de 27/12/2026

- Nova página administrativa **Configurações → Preparação fiscal 2027**, descoberta pelo painel e protegida por `settings.manage`, usuário/empresa ativos e vínculo ativo. O serviço relê ator e empresa e revalida o acesso; a página também restringe entrada/navegação para usuários legados sem essa permissão.
- Consulta explícita por data a partir de 01/01/2027. A sugestão inicial não grava vigências, datas de emissão, prestação ou competência. Relatório mostra perfil, ausência/sobreposição de regimes, padrões por atividade, enquadramentos resolvidos por padrão/exceção, pendências agregadas e categorias que precisam de revisão de percentuais por vigência. Percentual zero continua presente; ausência/vencimento não vira zero. A revisão considera que regras sem cálculo podem dispensar percentuais.
- Inventário de produtos ativos faturáveis e serviços ativos da empresa, sem cadastros excluídos. Usa `FiscalRevenueCategoryResolver` e `FiscalResolutionData`, em lotes de até 500, sem consultas de configuração por item. Não expõe nomes/IDs individuais do catálogo; mostra contagens e categorias tributárias do espaço de configurações.
- Contagem separada das regras RTC NF-e/NFS-e por perfil/data/regime quando disponível, explicitamente sem afirmar que cada operação está coberta. Origens de OP, clientes, municípios, compatibilidade das OS, seleção/conflitos de regras, políticas e datas da operação continuam no diagnóstico específico da fase 09.
- Roteiro na própria página liga os formulários existentes de perfil/enquadramentos e orienta padrões, exceções/atribuição em lote, regras por modelo e revisão de rascunhos. Reutiliza os fluxos manuais e auditados existentes; não há motor paralelo, conversão de regras legadas, backfill de percentuais/vigências nem regravação em massa do catálogo.
- Procedimento de preparação/implantação em **`plans/reforma-tributaria-2027-fase-10.md`**. Migrations permanecem no processo operacional explícito da instalação; nenhuma foi executada na base operacional. Nesta fase não há migration nova, transmissão real ou mudança em documentos, preços, estoque, financeiro ou histórico autorizado.
- O inventário não produz estado global de empresa pronta/homologada. Contratos SN/misto/especiais seguem bloqueados; preparação local não substitui a fase 11.

### Validação da fase 10

**59 testes aprovados, 265 asserções**, incluindo **11 novos testes / 41 asserções** de preparação, além das regressões de prontidão/recálculo, padrões/exceções/lote, enquadramentos/percentuais e histórico de regimes.

Os novos testes conferem ausência de qualquer escrita SQL no diagnóstico, ausência de documentos/histórico inventados, padrões alcançando cadastros antigos sem cópia, zero/vencimento, exceção inativa sem fallback, isolamento por empresa, permissão de configurações, vínculo revogado, data anterior à transição, página descoberta pelo painel, ação explícita e escape de HTML, serviços separados de produtos, 501 produtos cruzando o limite do lote e quantidade constante de consultas para 1 versus 25 produtos.

```sh
php artisan test --filter='FiscalCompanyPreparationTest|FiscalWorkspaceTest|FiscalRevenueAssignmentTest|FiscalRevenueSettingsTest|FiscalRegimePeriodTest' --compact
```

Pint aprovado nos três arquivos PHP novos; `git diff --check` aprovado. O roteiro operacional e a preparação de empresas reais ainda precisam ser executados no ambiente da instalação pelo responsável. Nenhuma homologação fiscal foi realizada.

## Fase 11 — preparação e validação locais de 27/12/2026

**Em andamento; nenhuma homologação real realizada.** Matriz detalhada e roteiro de evidências em **`plans/reforma-tributaria-2027-fase-11.md`**.

- Reconsultados manualmente os schemas públicos IntegraNotas NF-e v1 e NFS-e nacional v2, com identificação do conteúdo observado no documento da fase 11. Sem busca/importação de parâmetros de contribuinte. NF-e conserva os grupos SN/totais utilizados; NFS-e continua sem os nomes literais `regApIBSCBSSN`, `cAtvSN`, `gTribSN`, exigindo confirmação do mapeamento/derivação com o provedor. Isso não libera o bloqueio SN/misto nem constitui revisão integral de NT/XSD/tabelas oficiais.
- Confirmada no schema a correspondência NFS-e `numero` → `nDPS` e `serie` → série RPS. A conferência antes verificava apenas o CNPJ: outro XML do mesmo emitente poderia coincidir numericamente. `NfseRtcResultComparison` agora exige uma única `infNFSe` e número/série DPS compatíveis com o RPS registrado, aceitando zeros à esquerda; ausência/ambiguidade fica pendente e outra DPS/série gera divergência, sem conferir valores de outra nota.
- Campos monetários com mais de duas casas não são truncados por `bccomp` para aparentar correspondência; percentuais continuam com até quatro casas. Campos ausentes/duplicados não são zero. Conferência registra `comparison_version=2` e `scope=local_expectations_only`; não muda status autorizado, memória, taxas manuais, preço ou financeiro. Registros antigos não são regravados em lote.
- Matriz cobre NF-e SN/zero/inaplicável, regular avulsa e limite de total por fora na fatura, requisições/OP, frações, devolução, misto bloqueado; NFS-e regular, OS/descontos/deslocamento, SN/misto e municipal/especiais bloqueados; aceite versus autorização, filas/reenvios, efeitos/idempotência, imutabilidade e isolamento.
- Fixtures XML novas são **sintéticas**, não documentos assinados/autorizados. Comparação de números não valida assinatura digital/XSD/protocolo e não homologa um cenário. Mesmo com bases/ISS regulares correspondentes, a conferência continua pendente para confronto integral dos totais com XML real.

### Validação local da fase 11

**183 testes aprovados, 1.356 asserções**, incluindo NF-e/NFS-e RTC, comparação XML, compatibilidade de serviços, prontidão/recálculo, preparação, filas, consulta/webhook e estoque fiscal. `NfseRtcTest` passou a **34 cenários**, com 13 novos casos de identidade/estrutura/decimais e pendência explícita dos totais regulares.

```sh
php artisan test --filter='NfseRtcTest|NfeRtcPayloadTest|InvoiceServiceCompatibilityTest|ConsultNfseActionTest|NfeWebhookControllerTest|FiscalWorkspaceTest|QueuedNfeEmissionFlowTest|QueuedNfseEmissionFlowTest|SaleNfeStockFlowTest|FiscalCompanyPreparationTest' --compact
```

Pint aprovado nos dois arquivos PHP alterados; `git diff --check` aprovado. Nenhuma migration na base operacional, transmissão real ou alteração de configuração operacional foi executada. Testes com SDK/webhook simulados não são autorização externa.

### Continuidade externa pendente

Solicitar identificação da empresa/instalação de homologação, confirmação de `integranotas.ambiente=2` e credenciais já configuradas na instalação (sem tokens no chat), mais parâmetros/cenários confirmados pelo contador. Para SN/misto NFS-e e NF-e mista, obter resposta técnica e exemplos verificáveis do provedor antes de alterar os adaptadores. Capturar payload efetivo, resposta/consulta/webhook, protocolo, XML e documento auxiliar por cenário; conferir com o contador e registrar resultado real na matriz. Revisão integral das normas/XSD e concorrência no banco-alvo continuam pendentes.

### Manual operacional entregue

**`manual-reforma-tributaria-2027.pdf`**, 14 páginas A4, com fonte editável em **`docs/manual-reforma-tributaria-2027.md`**. Explica configuração da integração, regimes/vigências, enquadramentos/percentuais, padrões/exceções, regras NF-e/NFS-e, faturamento, memória/recálculo, possibilidades/limites, exemplos, responsabilidades e homologação. Distingue obrigações fiscais a confirmar com o contador das funcionalidades implementadas e registra os bloqueios atuais. PDF verificado por extração de texto, integridade, marcadores/links e revisão visual. A fonte foi incluída explicitamente no Git, pois `/docs/*` é ignorado pela configuração existente.

## Pendências e riscos para não perder no próximo chat

- Ler `plans/reforma-tributaria-2027-fase-00.md`: matriz dos contratos, fontes, exemplos e pendências fiscais/provedor. Detalhes da fase 04: `plans/reforma-tributaria-2027-fase-04.md`.
- A NF-e da IntegraNotas tem `imposto.ibs_cbs.simples_nacional` com IBS **total**, CBS e valores, diferente de `grupo_ibs_cbs` regular. Adaptado na fase 07 para os tratamentos documentados, ainda sem autorização em homologação; confrontar NT/XSD/XML e os limites de misto/regular faturado antes da liberação operacional.
- NT 009 da NFS-e distingue base regular `vBC` e `vReceitaBrutaSN`, e prevê `regApIBSCBSSN`, `cAtvSN` e `gTribSN`. O schema nacional v2 consultado não mapeia explicitamente todos esses campos. Não inventar chaves. Confirmar responsabilidades de cálculo com IntegraNotas e contador. Regime do ISS (`regApTribSN`) não substitui regime IBS/CBS.
- `FiscalDecisionDTO` mantém floats/base comum somente no caminho legado; memórias RTC não podem ser recalculadas por esse caminho. NF-e utiliza os adaptadores/bases da fase 07; NFS-e usa o cálculo/memória da fase 08, com transmissão SN/mista ainda pendente de contrato.
- Corrigidos nas fases 05/06: preservação de composição, atomicidade e guarda das OS. Fase 08 mantém essas guardas e inclui deslocamento uma vez por OS na composição RTC, com política manual; verificar XML real em homologação.
- NF-e e NFS-e RTC preservam datas declaradas. A NFS-e usa prestação/competência explícitas; casos históricos, antecipação, exterior e outros fatos especiais exigem tratamento próprio antes de liberar.
- Grupos monofásicos, transferência e ajustes especiais não estão implementados. Catálogo não equivale a suporte de cálculo de todos os grupos.

## Banco, Git e validação

Migrations novas de 26/12/2026: `120000` (regimes), `130000` (enquadramentos/alíquotas), `140000` (origem em regras), `150000` (padrões/exceções); de 27/12/2026: `120000` (`rtc_base_policy`), `130000` (indicadores do serviço e município fiscal da OS) e `140000` (regras NFS-e/datas). Foram aplicadas somente nas bases de teste, não na base de operação. Não houve autorização fiscal em homologação.

Registro da validação da fase 05: **137 testes aprovados, 750 asserções** (SQLite em memória), além de `vendor/bin/pint --dirty`. As baterias mais recentes da fase 08 estão descritas acima:

```sh
php artisan test --filter='FiscalCalculationTest|FiscalRevenueAssignmentTest|FiscalRevenueSettingsTest|FiscalRegimePeriodTest|FiscalRuleResourceTest|FiscalRuleResolverTest|InvoiceServiceFiscalDiscountTest|BuildNfePayloadActionTest|BuildNfseNacionalPayloadActionTest|BuildNfseMunicipalPayloadActionTest|InvoiceTravelAmountTest|PurchaseReturnFiscalDocumentServiceTest|FiscalEmissionPreflightServiceTest|FiscalProfileValidatorTest|FiscalDocumentValidatorResolverTest|WarrantyRemittanceFiscalDocumentServiceTest|RepairReturnFiscalDocumentServiceTest' --compact
```

Cobertura nova: SN/regular/misto, bases distintas/exclusões, desconto combinado, quantidades fracionadas, half-up, zero/inaplicável, regra específica, classificação do item, vigência/pendências, isolamento, configuração carregada em lote (1 versus 25 produtos distintos), memória imutável/valores alterados, devolução tributada/inaplicável e integração da geração da devolução. Fatura com duas requisições (uma de OP) mantém linhas/origens/CFOP, R$ 300 brutos e R$ 45 de descontos sem somar OP; ausência de configuração reverte documento/financeiro. As OS da NFS-e legada sobrevivem à persistência. As regressões de preflight, montadores, deslocamento, garantias e retornos também passaram.

Na última conferência havia trabalho alheio à reforma: `.obsidian/workspace.json`, `plano-integrabancos.pdf`, `relatorio-integrabancos.pdf`, `plans/integrabancos-prontidao-uso-geral.md`. Não incluir, excluir ou sobrescrever sem nova instrução.

Durante a fase 07, outros commits avançaram o HEAD até `eb8e67a1` (UI de colunas e cadastro de produto pelo XML). A fase 06 `8c8696a2` permanece ancestral; os quatro arquivos desses commits são alheios às alterações fiscais desta entrega e foram preservados.

Na fase 08, o commit alheio `cbb877ed` (grade do gerenciador de colunas) avançou o HEAD após o push de `31a808f4`; foi preservado. Não confundir o commit fiscal enviado com essas alterações concorrentes de interface.

O prompt `plans/reforma-tributaria-2027-prompt-fase-05.md` é histórico. Para continuar a **fase 11**, usar `plans/reforma-tributaria-2027-fase-11.md`, a matriz/contratos da fase 00 e os limites das fases 07/08. A preparação local já foi executada; a próxima ação depende da indicação da empresa/instalação de homologação e dos parâmetros manuais do contador. Confrontar payload e XML efetivos, especialmente os campos SN/mistos ainda sem contrato verificado. Não marcar testes simulados como autorização/homologação, nem substituir campos ausentes por zeros ou chaves inventadas. O roteiro operacional da fase 10 ainda não foi aplicado a empresas reais. Preservar histórico, preços, financeiro e isolamento por empresa. Atualizar este status com evidências reais.
