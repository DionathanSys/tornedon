# Fase 11 — homologação RTC com provedor, XML e contador

## Situação em 27/12/2026

**Em andamento: preparação e validação locais. Nenhuma transmissão ou autorização real realizada nesta fase.**

Base de implementação: fases 09/10 commitadas em `2c67cbb5`, fase 08 em `d8b417a8`. A aplicação da preparação em empresas reais e das migrations na base operacional ainda não foi realizada nesta execução. A matriz abaixo distingue teste local de homologação externa; não há aceite fiscal presumido pelo sucesso da suíte.

## Contratos públicos reconsultados

Consulta manual, sem buscar/importar percentuais ou alterar cadastros. SHA-256 identifica o conteúdo JSON observado nesta consulta; não é validação de assinatura ou garantia de estabilidade do endpoint.

| Fonte | Título observado | SHA-256 do conteúdo consultado |
|---|---|---|
| [NF-e v1](https://integranotas.com.br/api/schemas/nfe/create?versao=v1) | `nfe_create` | `c9f31a19572af8259197521391ac954fd54790447416661b5d1a14b23b763d9f` |
| [NFS-e nacional v2](https://integranotas.com.br/api/schemas/nfse/create_nacional?versao=v2) | `nfse_create_nacional_v2` | `473a0e6b683f9e05b742a5d91e35069c20a3da04de649f28875a2fc3613ba648` |

Achados confirmados:

- NF-e mantém `itens[].imposto.ibs_cbs.simples_nacional` com `aliquota_ibs`, `valor_ibs`, `aliquota_cbs`, `valor_cbs`; totalização SN em `totais.ibs_cbs` e total fiscal em `totais.valor_total_rtc`. A existência do grupo não comprova autorização de todos os cenários/classificações.
- NFS-e mantém os campos RTC de entrada em `servico.ibs_cbs`; não foram encontrados os nomes literais `regApIBSCBSSN`, `cAtvSN`, `gTribSN` no schema consultado. Isso mantém a pendência de mapeamento/derivação com o provedor, sem afirmar que a ausência dos nomes prova impossibilidade definitiva da API.
- `regime_apuracao` continua descrito como `regApTribSN`, não `regApIBSCBSSN`.
- Os campos NFS-e de entrada `numero` e `serie` são descritos como número RPS (`nDPS`) e série RPS (`serie`), respectivamente. Servem para vincular a conferência de retorno à DPS esperada.
- Não houve nova verificação integral de NT/XSD/tabelas oficiais nesta rodada. A revisão do JSON não substitui a validação fiscal nem a homologação do autorizador.

## Matriz de execução

Todos os resultados externos permanecem **não executados**. Casos bloqueados devem comprovar a recusa local antes da numeração; não devem ser enviados contornando as guardas.

| ID | Cenário | Evidência local principal | Confronto externo necessário |
|---|---|---|---|
| NFE-01 | SN, IBS total/CBS e desconto | `NfeRtcPayloadTest::test_sn_payload_uses_total_ibs_and_verified_sn_totals_without_adding_highlights_to_price` | XML por item, grupo SN, totais e DANFE versus memória e valores confirmados pelo contador |
| NFE-02 | Zero explícito e tratamento sem incidência na mesma nota | `test_zero_sn_and_a_non_incident_product_share_the_note_without_fictitious_regular_groups` | Presença/ausência dos grupos conforme classificação e zero preservado |
| NFE-03 | Regular avulsa com totalização por fora | `test_regular_standalone_note_requires_explicit_outside_totalization_and_uses_distinct_icms_base` | Bases distintas, ICMS manual, IBS UF/município/CBS, total fiscal e pagamento |
| NFE-04 | Regular por fora positivo excedendo a parcela faturada | `test_positive_regular_taxes_cannot_silently_increase_the_billed_commercial_portion` | Bloqueio local obrigatório; conciliação comercial/financeira não implementada para liberar este caso |
| NFE-05 | Duas requisições, OP e desconto rateado | `test_invoice_payload_preserves_two_requisition_lines_and_allocated_discounts` e `FiscalCalculationTest` | Vínculos, quantidade de linhas, rateio e não duplicação da OP |
| NFE-06 | Quantidade fracionada e arredondamento | `test_fractional_quantity_and_half_up_rounding_are_kept_in_decimal_payload` | Valores de item versus totais, precisão do XML e tolerâncias oficiais |
| NFE-07 | Devolução parcial | `test_partial_return_serializes_original_rounded_amounts_and_keeps_the_reference` | Chave/quantidade/base/percentuais originais, sem parâmetros atuais; concorrência no banco-alvo |
| NFE-08 | Regime misto/transição ausente/especiais | `test_mixed_regime_and_missing_transition_policy_are_explicit_contract_pending_cases` e casos negativos RTC | Manter bloqueado até contrato verificável; solicitar exemplo do provedor para misto |
| NFSE-01 | Nacional regular ordinária `000001`, ISS retido ou não | `NfseRtcTest::test_regular_dps_contains_only_verified_inputs_and_uses_competence_not_movement` | DPS enviada, prestação/competência, responsável pela retenção, bases e totais autorizados |
| NFSE-02 | Duas ou mais OS, descontos e deslocamento | `test_invoice_includes_travel_once_and_keeps_combined_discounts` | Deslocamento uma vez por OS, bruto/líquido, desconto incondicional e ISS/base regular |
| NFSE-03 | SN e IBS regular/CBS no DAS | `test_sn_calculates_manual_expectations_but_does_not_invent_provider_fields` e `FiscalWorkspaceTest::test_nfse_sn_can_recalculate_locally_without_unlocking_the_provider_contract` | Transmissão bloqueada; confirmar `regApIBSCBSSN`, `cAtvSN`, grupos SN/mistos e responsabilidade pelos cálculos |
| NFSE-04 | OS incompatíveis, inclusive confirmação sem emissão | `InvoiceServiceCompatibilityTest` | Bloqueio sem confirmação/financeiro; orientar separação de faturas, sem múltiplas NFS-e por fatura |
| NFSE-05 | Municipal/IPM, exterior, ajustes e especiais | Guardas em `NfseRtcTaxAdapter`/`NfseRtcDocumentService` | Contrato específico ainda pendente; não reutilizar payload nacional para liberar municipal |
| FLUXO-01 | Aceite, processamento, consulta e autorização | `test_verified_sn_payload_reaches_existing_sdk_and_acceptance_is_not_authorization`, filas/consulta/webhook | Resposta 5023 não autoriza; obter protocolo, XML e documento auxiliar após autorização efetiva |
| FLUXO-02 | Reenvio, RPS/NF-e, virada de data | Testes RTC de rascunho desatualizado, filas e prévias | Idempotência, reuso/consumo correto da numeração e preservação das datas RTC declaradas |
| FLUXO-03 | Autorização e retorno duplicados | `NfeWebhookControllerTest`, `SaleNfeStockFlowTest`, devoluções | Estoque/financeiro processados uma vez, sem duplicação de efeitos |
| FLUXO-04 | Imutabilidade e revisão explícita | `FiscalWorkspaceTest`, memórias autorizadas NF-e/NFS-e | Alteração cadastral não modifica nota autorizada; revisão apenas dos rascunhos permitidos |
| FLUXO-05 | Isolamento e autorização | `FiscalCompanyPreparationTest`, `FiscalWorkspaceTest` e testes de parâmetros | Empresa/vínculo/escopos corretos em BPO e administrativo |

Os nomes sem classe na coluna local referem-se à classe indicada no início da mesma família de cenários. As fixtures contêm parâmetros fictícios; não usar seus percentuais, identidades ou códigos como configuração operacional.

## Evidências por cenário real

Registrar no espaço operacional da instalação, sem commitar tokens/segredos/certificados ou dados pessoais de clientes:

- ID do cenário, data, commit da aplicação e responsável pela execução;
- empresa e ambiente de homologação (`integranotas.ambiente=2`), modelo, município/UF, rota/versão e protocolo de atendimento do provedor quando aplicável;
- enquadramento/regime/vigência, regra/classificação e percentuais/bases/valores esperados, confirmados pelo contador;
- memória antes do envio e payload efetivamente transmitido, sem credenciais;
- resposta inicial, consulta posterior e/ou webhook: não tratar aceite como autorização;
- número/série RPS ou NF-e, chave/protocolo, XML efetivo e documento auxiliar;
- comparação por item/grupo/base/percentual/valor/total e vínculo com a fatura, requisições e OS;
- resultado fiscal do contador, divergências/rejeições e encaminhamento, inclusive para casos que devem permanecer bloqueados.

## Conferência NFS-e disponível nesta etapa

`NfseRtcResultComparison` passou a registrar `comparison_version=2` e `scope=local_expectations_only`. Exige uma única `infNFSe`, CNPJ compatível e número/série DPS correspondentes ao RPS local, normalizando apenas zeros à esquerda. XML de outra DPS do mesmo emitente não recebe `matched` apenas por ter valores iguais. Valores ausentes/duplicados ou decimais monetários com precisão inválida não são truncados para fabricar correspondência.

O resultado é um diagnóstico em `logs.rtc_nfse_comparison`: não altera parâmetros, memória, status autorizado, preço ou financeiro. Não valida assinatura digital nem substitui validação de XSD/protocolo/autorização. Resultados antigos sem versão não são regravados automaticamente; uma nova consulta/webhook reexecuta a conferência com o XML recebido. Para o regime regular, bases/ISS coincidentes continuam **pending** enquanto os totais não forem confrontados integralmente com XML de homologação verificável.

## Validação local desta execução

**183 testes aprovados, 1.356 asserções**, sem transmissão real. Inclui 34 cenários de `NfseRtcTest`, sendo 13 novos casos de identidade/ambiguidade do XML, precisão decimal e manutenção da pendência de totais regulares, além das regressões da matriz local. Pint aprovado nos dois arquivos PHP alterados e `git diff --check` aprovado.

```sh
php artisan test --filter='NfseRtcTest|NfeRtcPayloadTest|InvoiceServiceCompatibilityTest|ConsultNfseActionTest|NfeWebhookControllerTest|FiscalWorkspaceTest|QueuedNfeEmissionFlowTest|QueuedNfseEmissionFlowTest|SaleNfeStockFlowTest|FiscalCompanyPreparationTest' --compact
```

## Bloqueio para a execução externa

Faltam a indicação da empresa/instalação de homologação, confirmação de ambiente/credenciais configurados e parâmetros/cenários validados pelo contador. Nenhum token precisa ser enviado no chat: deve permanecer na configuração da instalação. Para casos SN/mistos sem mapeamento, é necessária também a resposta técnica do provedor com exemplos de requisição e XML.

Até obter essas evidências, a fase 11 permanece **em andamento**, sem liberação operacional dos cenários pendentes.
