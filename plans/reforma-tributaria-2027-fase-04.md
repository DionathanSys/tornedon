# Fase 04 — enquadramentos nos cadastros

## Entrega

- Perfil Fiscal: quatro padrões independentes (revenda, fabricação própria, encomenda e serviços), salvos com permissão `settings.manage`, validação de empresa/tipo/atividade e auditoria.
- Produtos: enquadramento específico opcional, atividade fiscal explícita opcional e classificação IBS/CBS específica. Ausência significa herança, não alíquota zero.
- Serviços (admin e mobile): enquadramento específico opcional, classificação específica e `cIndOp` de seis dígitos. NBS, CNAE, código municipal e ISS existentes continuam no cadastro. O CST da exceção é obtido do catálogo local, não redigitado.
- Listagens de produtos e serviços: filtro de exceções, colunas opcionais e ação em lote para atribuir enquadramento ou retornar ao padrão. A ação valida todos os itens e faz rollback integral em caso de conflito. Exige permissão de configuração e autorização de atualização de cada registro.
- Enquadramentos: aplicação fiscal permitida opcional. Enquadramentos antigos sem essa informação continuam genéricos dentro do seu tipo. A classificação estrutural de um enquadramento referenciado não pode ser alterada pelo serviço de manutenção; desativação preserva vínculos e histórico.

## Resolução

`FiscalRevenueCategoryResolver::resolve` recebe a empresa, produto/serviço, eventual item de requisição de origem e data. `resolveFiscalItem` adapta um item fiscal preservando a relação com a requisição e a OP.

1. Conferir empresa e origem.
2. Determinar atividade e apontar conflitos.
3. Utilizar exceção cadastrada no item ou o padrão da atividade no perfil ativo.
4. Exigir enquadramento ativo e compatível; não trocar silenciosamente uma exceção inválida pelo padrão.
5. Validar classificação específica contra modelo e data; retornar categoria, atividade, origem da escolha, CST, classificação e indicador de operação para as próximas etapas.

### Indicador legado de fabricação

O campo `is_custom_manufacturing` aparece na interface atual como **Fabricação Própria**. Apesar do nome interno, sua presença determina fabricação própria, não encomenda. Uma OP também comprova origem produtiva sem provar, sozinha, que é encomenda. O responsável seleciona explicitamente `custom_manufacturing` para utilizar esse padrão. Revenda explícita conflita com o indicador de fabricação ou uma OP vinculada.

Produtos de fabricação própria que chegam ao faturamento pelo estoque, sem OP vinculada, podem usar o indicador legado ou a atividade fiscal explícita. Nenhum lote de produtos é regravado ao configurar um padrão.

## Persistência e uso

Migration: `2026_12_26_150000_add_fiscal_revenue_assignments.php`.

1. Executar as migrations no ambiente de implantação.
2. Cadastrar os enquadramentos e sua aplicação permitida em **Configurações → Enquadramentos tributários**.
3. Definir os quatro padrões no **Perfil Fiscal** e salvar em **Salvar padrões**.
4. Informar somente exceções nos produtos e serviços, individualmente ou em lote.

O serviço de resolução é entregue para a conexão com o motor na fase 05. Classificação específica não autoriza, por si só, um benefício ou redução; o cálculo deve conferir também regime, operação e grupos suportados. Os campos `cIndOp` são manuais, validados quanto ao formato, e ainda dependem da conferência fiscal das regras da NFS-e. Não há busca externa de parâmetros.

## Validação local

```sh
php artisan test --filter='FiscalRevenueAssignmentTest|FiscalRevenueSettingsTest|FiscalRegimePeriodTest|FiscalRuleResourceTest|FiscalRuleResolverTest|ProductServiceTest|ServiceValidatorTest|DuplicateServiceActionTest|InvoiceServiceFiscalDiscountTest|ProductionOrderDestinationTypeTest' --compact
```

Resultado: **62 testes, 318 asserções, sem falhas** em SQLite em memória. Cobertura inclui herança para cadastros existentes, troca de padrão sem regravar itens, OP e encomenda explícita, exceções e códigos preservados pelos serviços de cadastro, telas de edição, ação em lote, rollback por incompatibilidade, classificação por modelo/data, isolamento entre empresas e permissões. Os testes de fatura mista e descontos também passaram.

Não foi executada migração na base de operação nem transmissão de documentos para homologação nesta fase.
