# Gestão de produtos, custos e preços

## Onde configurar

- **Configurações → Preferências → Impostos e despesas estimados de venda**: regras padrão da empresa.
- **Estoque → Produtos → Custos e preços**: método, percentual, preço mínimo e simulação; opcionalmente personalizar impostos/despesas para o produto.
- **Estoque → Gestão de produtos**: catálogo pesquisável com preço, margem, alertas e painel lateral de custos, estoque, vendas e precificação, sem abrir o cadastro. Os cartões de atenção filtram a lista e podem ser combinados com a busca e os demais filtros. No celular, o painel aparece abaixo da lista e a seleção leva aos detalhes.
- **Nota de entrada → Confirmar → Custo de aquisição para o estoque**: composição e rateio antes de movimentar o estoque.
- **Nota de entrada confirmada → Adicionar custo à entrada**: complemento recebido posteriormente, por item da entrada.
- **Relatórios financeiros → Lucro por Produto**: lucro bruto, contribuição estimada, evolução mensal, ABC por faturamento e exportação PDF/CSV.

## Precificação gerencial

O preço calculado é o **total ao cliente**, por unidade base. O preço mínimo também usa essa unidade; a conversão para unidades alternativas continua sendo aplicada nas vendas.

Cada tributo possui nome, alíquota, percentual da base, forma de cálculo e vigência opcional. Podem ser cadastrados CBS, IBS e tributos da transição com as respectivas datas. As configurações são gerenciais e não substituem os perfis/regras de emissão fiscal.

Todos os tributos desta simulação compartilham a base antes dos impostos por fora. O percentual da base permite representar reduções:

```
i = soma das alíquotas por dentro × seus percentuais de base
a = soma das alíquotas por fora × seus percentuais de base
d = taxas + comissões + outras despesas variáveis, em fração
t = (i + a) / (1 + a)

Preço por acréscimo = custo × (1 + acréscimo) / (1 - t - d)
Preço por margem   = custo / (1 - t - d - margem)
```

A margem é a contribuição dividida pelo total ao cliente. O acréscimo representa o ganho desejado sobre o custo, depois de cobrir os percentuais configurados. Sem impostos e despesas, o cálculo antigo é preservado: custo de R$ 100 com acréscimo de 30% resulta em R$ 130. Uma margem de 30% resulta em aproximadamente R$ 142,86.

### Indicadores e aplicação pela gestão

Os cartões mostram os totais gerais dos produtos acessíveis ao usuário: sem custo médio, abaixo da meta, preço com prejuízo estimado, estoque baixo, sem giro em 90 dias e revisão pelo último custo. As margens da lista usam o custo médio atual e as despesas configuradas. A comparação com a meta respeita o método do produto: margem sobre a venda ou acréscimo sobre o custo.

“Revisar pelo último custo” significa que o último custo supera o médio e o preço não atende à meta nessa referência. Não pressupõe que houve uma alteração de preço ou compra em uma data específica. “Sem giro” considera apenas requisições encerradas/faturadas nos últimos 90 dias, dentro das permissões de consulta de vendas do usuário; esse indicador exige acesso a relatórios e requisições. Os cartões podem se sobrepor, e incluem produtos ativos e inativos conforme o catálogo acessível; os filtros da tabela refinam o recorte escolhido.

No painel lateral, o simulador permite escolher **custo médio** ou **último custo**, ver a composição dos impostos e despesas, o preço de equilíbrio estimado, o preço para atingir a meta (respeitando o mínimo) e o desconto possível até a meta. Um último custo ausente não é substituído silenciosamente pela média.

O botão **Aplicar precificação** exige permissão de alteração daquele produto. Na prévia, escolher explicitamente:

- **Preço fixo:** grava o preço sugerido ou o valor testado manualmente; não permite preço abaixo do mínimo.
- **Preço automático:** grava método, percentual e referência de custo. O preço será recalculado pelas regras vigentes nas próximas vendas. Um preço testado manualmente não é salvo nesse modo.

Informar o motivo da alteração. A operação registra autor, data, valores anteriores/novos, referência de custo e alíquotas no histórico de gestão. Se custos, alíquotas ou configuração de preço mudarem após abrir a prévia, será necessário fechá-la e simular novamente. A aplicação é transacional e revalida as permissões; não modifica vendas antigas. Simular ou cancelar a prévia não grava alterações.

Taxas, comissões e outras despesas percentuais incidem sobre o total após descontos. Comissão positiva no item da requisição substitui a comissão padrão; não é somada a ela.

## Entrada e custo médio

```
Custo da entrada = valor bruto dos itens - descontos
                 + frete, seguro e despesas presentes nos itens
                 + valores adicionais rateados
                 + tributos a adicionar ao custo
                 - créditos tributários aproveitáveis
```

Os complementos tributários são informados em reais por item: somente tributos ainda não incluídos no preço e créditos efetivamente aproveitáveis. Não há inferência automática de recuperabilidade a partir de uma alíquota.

O rateio de frete/seguro/despesas adicionais pode ser por valor líquido dos itens, peso bruto ou manual. O rateio fecha exatamente em centavos. No modo manual, a soma informada precisa coincidir com o total adicional. Os valores já presentes nos itens da nota são contabilizados uma única vez.

Entradas manuais pelo produto também aceitam frete, despesas, descontos, tributos adicionais e créditos. Todos são totais da operação, não valores por unidade. A composição é registrada na movimentação e usada no cálculo e na reconstrução do custo médio, inclusive com conversões de unidade e entradas de custo zero.

O custo não gera automaticamente uma nova conta a pagar. Frete de transportadora ou despesas cobrados separadamente devem ser registrados/vinculados no financeiro. O pagamento não deve lançar novamente o custo.

## Custos posteriores à entrada

O complemento referencia uma entrada fiscal específica e registra motivo, autor e chave de solicitação. Repetir a mesma solicitação não duplica o custo.

A parcela ainda retida no estoque é calculada pela participação da entrada na média móvel ao longo das movimentações posteriores. Essa parcela atualiza o custo sem alterar quantidades. A parcela já consumida é registrada separadamente, pela data do complemento, e aparece no relatório mesmo que não haja vendas no período. Ela pode envolver vendas, perdas ou consumo de produção; não é atribuída retroativamente a vendas específicas.

O último custo só recebe o acréscimo quando ainda corresponde à entrada complementada. Movimentação e complemento são imutáveis e auditados. Divergências entre saldo/custo e histórico precisam ser reconciliadas antes do complemento. O reinício operacional da empresa remove esses registros junto com o histórico operacional.

## Histórico e relatórios

Novos itens de requisição guardam uma cópia das regras gerenciais vigentes na data da venda. Mudanças em preferências ou produtos não recalculam regras de itens anteriores. Alterações de preço, quantidade ou descontos usam as regras já salvas. Uma troca de produto captura as regras do novo produto.

Itens anteriores à implantação não recebem regras atuais retroativamente: são sinalizados como sem regra histórica. Impostos/taxas desconhecidos não são inventados. O custo unitário histórico já registrado no item continua sendo a base do lucro bruto.

A contribuição é uma estimativa após custo dos produtos, tributos e despesas variáveis configurados, antes das despesas fixas. O relatório agrupa por produto/unidade e calcula a ABC por faturamento total do produto no recorte. Vendas canceladas ficam fora do filtro padrão; custos complementares usam sua própria data de lançamento.

## Implantação

Executar as migrations antes de disponibilizar a versão:

```sh
php artisan migrate --force
```

Configurar os percentuais em cada empresa. Produtos existentes mantêm o método de acréscimo e herdam as regras da empresa quando não houver personalização.
