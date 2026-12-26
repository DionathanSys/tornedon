# Reforma tributária 2027 — fase 00: emissão no Simples Nacional

Levantamento de 26/12/2026. Escopo: ME/EPP, NF-e e NFS-e. Estado: diagnóstico e regressão local realizados; pendências externas no final. Os exemplos são de teste, não parâmetros para produção.

**Decisão para o cadastro:** o responsável, orientado pelo contador, informa regime, enquadramentos, classificações e percentuais por vigência. O Tornedon resolve a regra, calcula e preenche a nota. Não consultar nem importar parâmetros de fontes externas. O provedor continua transmitindo os documentos. Não apurar DAS, RBT12, Fator R, créditos ou split payment.

## Correções ao plano das fases 01–05

1. Separar regime principal, situação perante o Simples, apuração do ISS e tratamento de IBS/CBS. A [NT 009 v1.02, seção 2.4, pp. 8–10](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc/nt-009-se-cgnfse-v1-02.pdf/@@download/file) descreve `regApIBSCBSSN`: **1** ambos no SN, **2** CBS no SN e IBS regular, **3** ambos regulares. Representar as três combinações; a segunda não é uma escolha livre de tributos. Registrar fundamento e vigência com o contador. `opSimpNac=4` indica opção pendente, não regime confirmado. Não reutilizar `regApTribSN` para IBS/CBS.
2. Dentro do SN, cadastrar **IBS total** e **CBS** conforme enquadramento e vigência. Não dividir o IBS por dois. Para o IBS regular, admitir UF e município de destino conforme operação. Distinguir ausência, zero expresso e campo inaplicável. Não replicar automaticamente percentuais vencidos. Separar período de referência e período de aplicação. Impedir sobreposição por empresa, enquadramento e regime.
3. Vincular o código oficial de atividade `cAtvSN` ao enquadramento de serviços quando aplicável. Nome, CNAE, anexo e `service_id` não substituem esse código. Preservar zeros à esquerda de classificações. Resolver exceção compatível do item antes do padrão de revenda, fabricação, encomenda ou serviço; conflito com origem produtiva exige revisão.
4. Selecionar tratamento antes da base. A NT distingue `vReceitaBrutaSN` da base regular `vBC`. Não aplicar automaticamente a fórmula do regime regular ao SN. Armazenar percentuais com precisão decimal suficiente para o contrato, calcular sem `float` e formatar apenas no limite de cada modelo. Não somar os destaques ao valor cobrado sem regra própria.

## Caminhos observados no código

| Entrada | Caminho e consequência |
|---|---|
| Composição | `ImportRecordsAction` vincula OS e requisições fechadas e OP concluídas da mesma empresa e cliente. `GenerateRequisitionFromProductionAction` representa produtos da produção. `InvoiceCompositionService::describe` marca OP com `contributes_to_total=false`: não somar novamente. |
| Confirmação normal | A ação Filament da fatura, `BillCommitmentService` e `ServiceOrderPixPaymentWorkflow` usam `InvoiceService::confirm`. `QuickSaleWorkflow` instancia diretamente `App\Services\Invoice\Actions\ConfirmInvoiceAction`. Validar em `perform`, dentro da transação após o bloqueio e carregamento, antes de alterações, agendamentos e geração de documentos, inclusive com `generateFiscalDocuments=false`. |
| Geração direta | `GenerateFiscalDocumentAction` verifica `InvoiceFiscalDocumentEligibilityService` (fatura confirmada e nenhum documento bloqueante do mesmo tipo). `InvoiceService::createFiscalDocument` também admite chamada direta com `confirmInvoice=true` e pode confirmar uma pendente via `syncInvoiceStatusAfterFiscalDocumentGeneration`. Aplicar a mesma guarda antes de criar o documento, mesmo se for uma NF-e de fatura mista. Na confirmação normal, a chamada interna usa `confirmInvoice=false`. |
| NF-e | `InvoiceService::buildProductFiscalItemFromRequisition` mantém uma linha por item de requisição, com `requisition_item_id`. Resolver OP por essa origem. `ResolveFiscalContextAction` → `FiscalDecisionService::resolve` → `FiscalRuleResolver`, `ProductTax` e estratégia. `PersistFiscalSnapshotAction` persiste por `item_number`. `BuildNfePayloadAction` também recompõe dados a partir do snapshot. |
| NFS-e | `getNfseSourceItems` → `resolveNfseServiceChoice` → `buildSingleNfseItem`: soma quantidade × preço e descontos combinados. Pode destacar desconto incondicional ou emitir pelo líquido. O serviço representativo fornece códigos e ISS. `resolveNfse` recebe o item já consolidado: comparar **antes** de consolidar. |
| Transmissão | `FiscalEmissionPreflightService`, montadores e `SendNfeAction`/`SendNfseAction` → SDK `cria`. `BuildNfsePayloadAction` delega via `NfsePayloadBuilderResolver` e `config/nfse_builders.php`. `NfseConfigService` usa v2 para criação e prévia; conferir exceção de Pinhalzinho abaixo. Aceite para processamento não é autorização. |
| Fora da fatura | Páginas `CreateFiscalDocument` de Sales e Financial, `WarrantyRemittanceFiscalDocumentService`, `RepairReturnFiscalDocumentService` e `PurchaseReturnFiscalDocumentService`. Aplicar a validação do documento sem exigir fatura. Importação DF-e (`SefazDistributionFiscalDocumentImportService`) é entrada, não uma nova emissão. Em devoluções, preservar chave, base e alíquota da origem, respeitando a parcela devolvida. |

### Regra A — aceite da fase 06

Avaliar **todos** os itens por empresa e data aplicável. Comparar código nacional/municipal, NBS quando relevante, atividade SN, local, ISS e retenção, CST, classificação, indicador, regime, alíquotas e tratamentos exigidos em comum. Serviços distintos podem ser compatíveis. Escolher um serviço representativo não resolve um conflito. Se faltar informação decisiva, indicar o cadastro a corrigir.

Exemplo: OS 10 e 11 compatíveis; OS 12 com retenção incompatível. Mostrar números, itens e campos divergentes; bloquear toda a confirmação e orientar a separação em faturas. Se o conflito for interno à OS, orientar correção na origem. Manter pendência e vínculos, sem novos recebíveis, parcelas, documentos, confirmações ou cobranças. Preservar antecipações existentes. Revalidar na geração e transmissão, sem criar segunda nota ativa do mesmo tipo. Testar também concorrência no banco de produção em ambiente isolado.

## Contratos verificados

Fontes públicas da IntegraNotas: [NF-e](https://integranotas.com.br/doc/nfe) · [schema NF-e v1](https://integranotas.com.br/api/schemas/nfe/create?versao=v1) · [NFS-e](https://integranotas.com.br/doc/nfse) · [schema nacional v2](https://integranotas.com.br/api/schemas/nfse/create_nacional?versao=v2). Consulta manual de documentação, sem dependência em execução. `required` abaixo significa exigência **dentro do grupo** no contrato consultado. Um grupo opcional no JSON pode ser obrigatório por operação, data e classificação no autorizador.

### NF-e — prefixo `itens[].imposto.ibs_cbs`

| Campo ou grupo | Origem e responsabilidade | Condição / diferença atual |
|---|---|---|
| `situacao_tributaria`, `classificacao_tributaria` | Regra fiscal compatível com item, operação e vigência | Ambos obrigatórios no grupo. Validar combinação oficial, não apenas presença. |
| `simples_nacional.aliquota_ibs`, `aliquota_cbs` | Percentuais efetivos manuais do enquadramento | Strings `TDec_0302a04`, tags `pIBSSN` e `pCBSSN`. Sem quebra estadual/municipal nesse objeto. |
| `simples_nacional.valor_ibs`, `valor_cbs` | Tornedon calcula por item conforme base SN aplicável | Strings `TDec_1302`, tags `vIBSSN` e `vCBSSN`. Os quatro campos são exigidos no objeto. Não há campo de base nele. Confirmar tratamento de regime misto. |
| `grupo_ibs_cbs.valor_base_calculo`, `ibs_estadual`, `ibs_municipal`, `cbs`, `valor_total_ibs` | Tornedon calcula base, percentuais aplicáveis, valores por esfera e total do IBS | Caminho atual de cálculo comum. Não exigir indistintamente para SN, isenção, monofásico ou outros grupos. Conferir indicadores de redução e diferimento. |
| `pis` e `cofins` (irmãos de `ibs_cbs`) | Estratégia e regra vigentes | O schema os marca opcionais. `SimplesNacionalStrategy` tem padrões de 0,65% e 3%; `FiscalDecisionDTO` monta ambos. Verificar transição, devoluções e exigência XML antes de retirar ou manter campos. |

Exemplo **parcial** do objeto `simples_nacional`, sem indicação de CST real: base fictícia R$ 900,00 após desconto admissível; 0,10% × 900 = R$ 0,90 e 1% × 900 = R$ 9,00.

```json
{"aliquota_ibs":"0.1000","valor_ibs":"0.90","aliquota_cbs":"1.0000","valor_cbs":"9.00"}
```

### NFS-e nacional — entrada DPS versus resultado autorizado

| Campo ou grupo | Origem e responsabilidade | Condição / diferença atual |
|---|---|---|
| `regime_apuracao` | Perfil do prestador | Mapeado para `regApTribSN` no schema v2. Não representa `regApIBSCBSSN`. |
| `servico.codigo`, `codigo_nbs`, `valor_servicos`, `valor_desconto_incondicionado` | Serviço representativo compatível, composição e política de desconto | Montador nacional exige código, NBS e valor positivo. Não deduzir o desconto duas vezes. |
| `servico.tributos_municipais` | ISS, local, exigibilidade, retenção | Validar antes de consolidar. `tributos_nacionais.cst` e `tributos_totais.percentual_tributos_simples_nacional` não substituem classificação e percentuais de IBS/CBS. |
| `servico.ibs_cbs.consumidor_final`, `codigo_fornecimento` | Contexto de uso pessoal (`indFinal`) e regra de operação (`cIndOp`) | Obrigatórios no grupo: `0`/`1` e seis dígitos. `FiscalContextDTO::fromNfseItem` fixa consumidor final; não usar esse valor automaticamente para uso pessoal. |
| `servico.ibs_cbs.situacao_tributaria`, `classificacao_tributaria` | Regra fiscal do serviço | Obrigatórios no grupo: três e seis dígitos. `regular` e `diferimento` são subgrupos condicionais. O montador nacional atual não produz o grupo RTC. |
| DPS `regApIBSCBSSN`, `cAtvSN` | Perfil e enquadramento manual | Não identificados com esses nomes no schema v2. Confirmar mapeamento ou derivação com o provedor. Não inventar chaves. |
| NFS-e `gTribSN` | Conferir retorno autorizado contra a memória de cálculo | NT 009: `pIBSSN` e `vIBSSN` condicionais, `pCBSSN` e `vCBSSN` exigidos dentro do grupo. O objeto de entrada `servico.ibs_cbs` não expõe esses quatro campos. Confirmar quem calcula e como conferir divergências. |

Exemplo SN interno de conferência: duas OS de R$ 100 e R$ 200, desconto incondicional de R$ 30, sem ajustes, `tpRBSN=1`: `vReceitaBrutaSN` esperado R$ 270. `tpRBSN=0` não compõe receita; `9` indica incompatibilidade. Verificar os demais indicadores na tabela vigente. Para base regular em 2027–2032 a NT 009 §2.3 considera também ISSQN e ajustes cabíveis. Não inferir as duas bases do mesmo líquido comercial.

### Municipal e IPM

`BuildNfseMunicipalPayloadAction` tem validações próprias de tomador, serviço, NBS, ISS, descontos e RPS. `BuildNfsePinhalzinhoIpmPayloadAction` atende IBGE 4212908. `SendNfseAction` força v1 por cidade (`servico.itens[]` segundo o comentário); verificar se afeta o modelo nacional, cujo montador pode ser nacional nessa cidade. O teste do resolvedor indica bloqueio em homologação local. A documentação v2 menciona direcionamento dos optantes SN ao ambiente nacional: confirmar rota por emitente e município antes de liberar. Não copiar campos nacionais para contratos municipais sem evidência.

## Riscos encontrados e testes de aceite futuros

- `buildSingleNfseItem` monta `fiscal_snapshot.service_orders`, mas `PersistFiscalSnapshotAction` atribui novo snapshot por decisão. Verificar no banco se a origem sobrevive e preservar OS/itens junto à decisão. `InvoiceService` registra falhas de resolução/persistência e pode prosseguir; exigir decisão completa antes de emitir.
- `Invoice` inclui deslocamento; a soma de itens em `buildSingleNfseItem` não o acrescenta explicitamente. Conferir uma OS com deslocamento e dois itens contra a fatura e XML; contabilizar uma única vez conforme tratamento validado.
- `NfeItemValidator`, `FiscalEmissionPreflightService`, `BuildNfePayloadAction` e devoluções têm verificações próprias do grupo comum. Centralizar por classificação. `FiscalDecisionDTO` converte percentual ausente em zero. Rejeitar ausência obrigatória antes de calcular.
- Montadores usam relógio atual para emissão. Testar rascunho na virada de mês/ano: distinguir emissão, competência e fornecimento; não trocar parâmetros de documento autorizado nem reconstruir devolução com taxa de hoje.

## Regressão local reproduzível

```sh
php artisan test --filter='InvoiceServiceFiscalDiscountTest|BuildNfePayloadActionTest|BuildNfse(Nacional|Municipal)PayloadActionTest|BuildNfsePayloadActionResolverTest|InvoiceTravelAmountTest' --compact
```

- `InvoiceServiceFiscalDiscountTest::test_simples_invoice_keeps_requisition_lines_and_consolidates_only_services_after_discount`: duas requisições do mesmo produto e duas OS, bruto R$ 600 e desconto R$ 60. Exige duas linhas com suas origens na NF-e e um serviço na NFS-e nacional; R$ 30 de desconto por documento e R$ 540 na fatura.
- `BuildNfePayloadActionTest::test_it_uses_net_taxable_base_when_rebuilding_taxes_from_snapshot`: grupo comum legado, R$ 100 − R$ 15; 0,05% por esfera arredonda para R$ 0,04 cada, IBS R$ 0,08 e CBS de 1% R$ 0,85. Caracteriza o cálculo existente, não homologa o grupo SN.

## Pendências para fechar a fase

1. **Fiscal:** confrontar [NT 2025.002 e informes da NF-e](https://www.nfe.fazenda.gov.br/portal/informe.aspx?ehCTG=false) com o pacote XSD e tabelas vigentes por CRT, classificação e ambiente. O portal não pôde ser validado nesta rodada. Confirmar início das regras, bases SN, arredondamento/tolerâncias, totais, legado PIS/Cofins e cenário misto. Consultar também a [LC 214 compilada](https://www.planalto.gov.br/ccivil_03/leis/lcp/lcp214compilado.htm), arts. 10–12, 17, 41, 344 e 347–348.
2. **IntegraNotas:** obter exemplos de requisição e XML autorizado para SN, regular e IBS regular com CBS no SN, incluindo os campos ausentes da DPS, versão da rota por município e responsabilidades pelos totais. Conferir [anexos da NFS-e](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc) e regras por ambiente.
3. **Contador e responsável:** validar por enquadramento competência de aplicação, base, percentuais efetivos, descontos, deslocamento e totais dos exemplos. Registrar data, responsável e valores esperados sem dados reais de clientes. A [orientação do CGSN sobre alíquotas efetivas](https://www8.receita.fazenda.gov.br/SimplesNacional/Noticias/NoticiaCompleta.aspx?id=92a6104d-cbde-490c-9aa0-aebcca3d3310) não substitui a validação do caso concreto.

Testes locais não comprovam autorização. A homologação ponta a ponta com XML e documento auxiliar pertence à fase 11.
