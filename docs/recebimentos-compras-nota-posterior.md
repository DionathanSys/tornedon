# Recebimentos de compras com nota posterior

Fluxo para mercadorias entregues com ordem de compra e faturadas por uma NF consolidada no fechamento do mês.

## Receber mercadorias

1. Acesse **Estoque → Recebimentos de compras → Criar**.
2. Informe fornecedor, número da ordem, data e os produtos efetivamente recebidos. Quantidades e custos são expressos na unidade selecionada.
3. Salve o rascunho. Na aba **Anexos**, adicione a ordem de compra ou comprovante da entrega.
4. Confira os subtotais e o valor da ordem. **Confirmar recebimento** salva os itens exibidos e libera o estoque.

Na seleção de produto, pesquise por nome, código interno ou código do fornecedor. Use **Novo produto** para cadastrar e selecionar o item sem sair da compra. O código interno pode ser gerado automaticamente. A unidade base é a unidade de estoque; ao escolher uma unidade alternativa, confira a conversão exibida.

O NCM é opcional nesse cadastro. Quando o XML chegar, abra o DF-e, escolha **Vincular** na linha correspondente e confira o NCM do XML e do produto. Ao salvar o vínculo manual, o sistema preenche apenas um NCM em branco, se o operador puder alterar o produto. O código deve ter oito dígitos, não ser composto apenas de zeros e, quando a tabela local estiver disponível, estar vigente. Divergências são sinalizadas sem substituir o NCM existente. O vínculo não movimenta estoque. Remover o vínculo não apaga o NCM preenchido.

A confirmação cria as entradas e disponibiliza o estoque imediatamente. Não cria conta a pagar nem transação de cartão. O custo informado na ordem serve como custo inicial. Itens confirmados são imutáveis; as unidades e quantidades base ficam preservadas para a conciliação posterior.

A listagem permite filtrar fornecedor, período e situação. A aba **Quantidades e notas vinculadas** mostra o saldo ainda sem vínculo, na unidade base.

## Receber a nota consolidada

1. Cadastre ou importe a NF em **Financeiro → Notas de Entrada** e vincule os produtos.
2. Abra **Vincular recebimentos**. Selecione cada item da NF e as entregas correspondentes, informando a quantidade na **unidade base do produto**.
3. Salve os vínculos. Uma NF pode cobrir várias entregas; uma entrega pode ser faturada parcialmente em notas diferentes. Quantidades reservadas por uma nota pendente ficam indisponíveis para outra. Para liberar, remova o vínculo antes de confirmar a nota.
4. Abra **Confirmar** e confira as quantidades, os custos recebidos, os custos fiscais e as diferenças. Frete, despesas, descontos e créditos informados na composição de custos participam da conciliação.
5. Aceite os ajustes de custos e preencha os dados da conta a pagar. Quando existem recebimentos vinculados, a opção de gerar o financeiro vem ativada.

Quando há vínculos, todos os itens com controle de estoque da nota devem estar integralmente conciliados antes de confirmar. Divergências de quantidade bloqueiam a confirmação. Para mercadorias adicionais, registre a entrega correspondente e vincule-a à nota.

A confirmação preserva as quantidades já recebidas, ajusta os custos e gera o financeiro conforme as condições da NF. Não gera uma segunda entrada dos mesmos produtos. Os ajustes separam o valor ainda retido no estoque da parcela já consumida, aparecem na aba **Recebimentos conciliados** da nota e no relatório de rentabilidade por data de lançamento. Valores negativos representam redução de custo.

As situações **Parcialmente vinculado** e **Vinculado à NF** são atualizadas após a confirmação fiscal. Vínculos apenas salvos reservam quantidades, mas ainda não representam faturamento concluído.

## Correções e devoluções

- Rascunhos podem ser editados antes da confirmação.
- O cancelamento exige motivo, preserva o histórico e gera saída compensatória quando já houve entrada. É necessário saldo disponível suficiente e nenhum vínculo fiscal.
- Recebimentos faturados seguem o fluxo de devolução pela nota fiscal.
- Custos adicionais posteriores podem ser registrados pela ação **Adicionar custo à entrada** da NF, selecionando a entrada original do recebimento. A cobrança financeira deve ser tratada separadamente.

## Implantação e acesso

Execute `php artisan migrate` para criar as tabelas. Em empresas com papéis personalizados, conceda as permissões de **Recebimentos de compras** (consultar, criar, alterar, aprovar e cancelar conforme a função), além das permissões operacionais de estoque necessárias. A vinculação exige consultar recebimentos e alterar documentos fiscais; a confirmação da nota e a geração financeira seguem as permissões já existentes desses módulos.

O fluxo usa transações e bloqueios de documento, recebimentos e itens para serializar alterações concorrentes. A suíte padrão valida o comportamento em SQLite; para validar concorrência real em implantação, utilize o mesmo banco da produção.
