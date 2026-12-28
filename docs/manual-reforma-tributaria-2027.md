# Tornedon

## Reforma tributária 2027

### Manual de configuração e operação

Como configurar a empresa, trabalhar com NF-e e NFS-e, conferir os impostos e organizar as responsabilidades da operação fiscal.

**Para quem:** responsáveis pela empresa, faturamento, equipe BPO, contabilidade e administração do sistema.

**Edição:** 27 de dezembro de 2026 • versão 1.0

> SITUAÇÃO DESTA EDIÇÃO — As rotinas locais das fases 01 a 10 estão implementadas. A fase 11 está em andamento: os testes locais passaram, mas a homologação externa RTC ainda não foi concluída. NFS-e SN/mista e outros cenários indicados neste manual permanecem bloqueados para transmissão.

### O que você encontrará

- A ordem recomendada para configurar a empresa.
- As telas, campos e ações usados na rotina.
- As possibilidades e os limites reais da versão atual.
- Exemplos de cálculo, revisão e tratamento de pendências.
- As responsabilidades do operador, da empresa, do contador e do provedor.

**Escopo:** funcionalidades RTC de IBS/CBS, integradas ao fluxo fiscal do Tornedon. Os percentuais dos exemplos são fictícios e não devem ser copiados para uma empresa real.

<!-- pagebreak -->

## 1. Entenda o fluxo antes de começar

O Tornedon utiliza parâmetros informados pelo responsável com orientação do contador. A partir deles, resolve o enquadramento, escolhe a regra compatível, calcula os valores e prepara o documento dentro dos cenários implementados.

### Três resultados diferentes

| Resultado | O que significa |
|---|---|
| Cálculo local disponível | O sistema conseguiu determinar bases, percentuais e valores com os dados cadastrados. |
| Payload RTC disponível | Os controles locais executados permitem montar os dados para o contrato de emissão suportado. Ainda existem controles no envio. |
| Autorização e homologação | Dependem do ambiente externo, da resposta efetiva, do protocolo/XML e da validação do cenário. Não são comprovadas por uma simulação. |

### Caminho da operação

**Requisição / OS / OP → fatura → documento fiscal → envio → processamento → autorização ou rejeição.**

- Produtos chegam à NF-e pelas requisições, preservando os itens e suas origens.
- Produtos de uma OP são representados pelas requisições vinculadas: a OP não deve ser somada novamente.
- Serviços de várias OS podem formar uma única NFS-e quando os parâmetros comuns forem compatíveis.
- O financeiro segue o fluxo da fatura. Consultar a prontidão ou simular tributos não confirma a fatura nem gera recebíveis.

### Roteiro de leitura

**Configurar:** capítulos 2 a 6. **Operar:** capítulos 7 e 8. **Saber o que é possível:** capítulo 9. **Conferir exemplos:** capítulo 10. **Obrigações e responsabilidades:** capítulo 11. **Resolver pendências:** capítulo 12. **Homologar:** capítulo 13.

> PRIMEIRO PASSO — Selecione a empresa correta no painel administrativo. Cadastros, permissões, vigências e documentos são vinculados à empresa selecionada. No BPO, o acesso também depende das permissões e dos escopos concedidos.

<!-- pagebreak -->

## 2. Configure a empresa e a integração

### 2.1 Acesso e preparação inicial

Use um usuário com vínculo ativo na empresa e permissão para administrar configurações. A página **Configurações → Preparação fiscal 2027** exige `settings.manage`, além de usuário e empresa ativos. Se as telas ainda não aparecerem, o administrador deve implantar esta versão e as migrations pendentes pelo procedimento da instalação.

1. Abra a preparação fiscal, selecione a data que deseja verificar e clique em **Consultar preparação**.
2. Veja as pendências de perfil, vigência, padrões, enquadramentos e percentuais.
3. Corrija os cadastros seguindo a sequência deste manual e consulte novamente.

A data sugerida de 01/01/2027 é apenas uma referência de consulta. Ela não cria vigência nem muda emissão, prestação ou competência. O relatório cobre produtos ativos faturáveis e serviços ativos; não certifica todas as operações possíveis.

### 2.2 Integração com a IntegraNotas

Em **Configurações → Integração NF-e**, o administrador autorizado configura:

| Campo | Como usar |
|---|---|
| Ambiente Ativo | Homologação para testes; produção somente após a validação do cenário. Internamente: 2 = homologação; 1 = produção. |
| Tokens de homologação e produção | Preencher com as credenciais correspondentes fornecidas pelo provedor. Permanecem na configuração da instalação. |
| Série Padrão da NF-e | Informar conforme o controle fiscal da empresa; não alterar para tentar contornar uma rejeição. |
| Série Padrão da NFS-e (RPS) | Informar de 1 a 5 dígitos, conforme município/provedor. |
| Modelo Padrão da NFS-e | Nacional ou Municipal, conforme a operação e o contrato aplicável. A seleção não libera um cenário RTC não suportado. |

NF-e e NFS-e reutilizam o ambiente e os tokens da integração. O administrador também deve conferir o recebimento dos retornos/consultas e as exigências de credenciamento, certificado e cadastro do emitente com o provedor, quando aplicáveis.

### 2.3 Perfil e histórico de regimes

Em **Configurações → Perfil Fiscal**, revise o regime tributário principal e os dados fiscais. Depois informe o histórico de recolhimento IBS/CBS, com início, fim quando houver e fundamento exigido para o regime misto. Os períodos não podem se sobrepor. Não crie histórico anterior por suposição a partir do regime atual.

<!-- pagebreak -->

## 3. Cadastre enquadramentos e percentuais

### 3.1 Regime de recolhimento IBS/CBS

O regime tributário da empresa e a forma de recolhimento IBS/CBS são informações diferentes. O sistema representa as combinações abaixo, mas isso não significa que todas estejam liberadas para transmissão.

| Opção no cadastro | Parâmetros a informar quando aplicáveis |
|---|---|
| IBS e CBS no Simples Nacional (DAS) | IBS total e CBS. Não dividir o IBS total entre UF e município. |
| IBS no regime regular e CBS no DAS | IBS UF, IBS município e CBS, com fundamento e vigência da situação. Não é uma escolha livre de tributos. |
| IBS e CBS no regime regular | IBS UF, IBS município e CBS. |

### 3.2 Novo enquadramento

Abra **Configurações → Enquadramentos tributários → Novo enquadramento**.

1. Informe **Código**, **Nome** e **Aplicação**: Produtos ou Serviços.
2. Preencha **Atividade** e, quando adequado, restrinja a **Aplicação fiscal permitida**.
3. Para serviços do Simples, informe anexo e **Código da atividade (cAtvSN)** quando aplicáveis, segundo o contador. CNAE, nome do serviço e anexo não substituem cAtvSN.
4. Registre as orientações da contabilidade, mantenha o cadastro ativo e clique em **Salvar enquadramento**.

### 3.3 Adicionar alíquotas

No enquadramento, clique em **Adicionar alíquotas**. Escolha a vigência do regime e informe início/fim da aplicação, competência de referência, percentuais e observações. Finalize em **Confirmar alíquotas**.

- Use até quatro casas decimais. Exemplo de formato: **1,2345%**.
- Informe **zero** apenas se confirmado; vazio não equivale a zero.
- Os percentuais precisam estar contidos na vigência do regime e não podem se sobrepor no mesmo enquadramento/período.
- ICMS/ISS são campos adicionais quando aplicáveis; a incidência depende da configuração e do cenário.
- A competência de referência documenta a origem do parâmetro; a vigência de aplicação determina quando usá-lo.

> AO MUDAR O MÊS — Revise com o contador. A ação Duplicar facilita o preenchimento dos percentuais, mas exige conferir novamente as datas e a referência. O sistema não deve reaproveitar silenciosamente uma alíquota vencida.

<!-- pagebreak -->

## 4. Defina padrões e exceções dos itens

### 4.1 Padrões da empresa

No **Perfil Fiscal**, selecione os enquadramentos padrões para as atividades utilizadas:

- Revenda.
- Fabricação própria.
- Fabricação sob encomenda.
- Prestação de serviços.

O padrão é utilizado na resolução do item; ele não copia percentuais para milhares de cadastros. É possível preparar os produtos e serviços já existentes sem regravá-los individualmente. Uma atividade não utilizada pode permanecer sem padrão.

### 4.2 Exceção no produto ou serviço

No cadastro do item, abra **Reforma tributária — enquadramento**.

| Campo | Orientação |
|---|---|
| Enquadramento específico | Se preenchido, prevalece sobre o padrão compatível da empresa. Em branco, permite herdar o padrão. |
| Atividade fiscal do produto | Selecione quando precisar de definição explícita; sem seleção, o sistema considera a origem de produção/indicador de fabricação ou revenda. |
| cClassTrib específico | Exceção opcional. Em branco, a classificação será determinada pela regra fiscal compatível. |
| ISS retido neste serviço | Sim/Não, ou herdar do Perfil Fiscal quando permitido. |
| Uso ou consumo pessoal (IBS/CBS) | Informar com o contador. Consumidor final não determina automaticamente uso pessoal. |
| Indicador de operação (cIndOp) | Código de seis dígitos, quando aplicável aos serviços. |

Uma exceção inativa, de outra empresa ou incompatível gera pendência: não é descartada para usar o padrão silenciosamente. Para restaurar a herança, remova a exceção explicitamente. As ações de atribuição em lote existentes exigem seleção e permissão de atualização dos registros.

### 4.3 Atenção à fabricação

O indicador legado chamado internamente `is_custom_manufacturing` aparece como **Fabricação Própria**. Não o interprete como encomenda. Fabricação sob encomenda exige definição explícita. Uma origem em OP pode indicar fabricação própria; revenda explícita em conflito com produção exige correção.

<!-- pagebreak -->

## 5. Configure as regras de NF-e

Abra **Configurações → Regras Fiscais**. Crie uma regra própria para o modelo **NF-e**, vinculada ao Perfil Fiscal da empresa.

### 5.1 Contexto e classificação

1. Defina natureza da operação, critérios de correspondência, CFOP e tratamento ICMS/CSOSN aplicável.
2. Ative **Regra da reforma tributária (2027)** quando criar a regra RTC.
3. Selecione **CST IBS/CBS**, **Classificação Tributária** e **Origem das alíquotas** compatíveis.
4. Informe vigência, prioridade e descrição. Maior especificidade vem antes do desempate por prioridade; empate entre regras RTC exige revisão.

O catálogo de CST/cClassTrib não fornece as alíquotas do contribuinte e não significa suporte de cálculo para todos os tratamentos listados. Preservar zeros à esquerda dos códigos é necessário.

### 5.2 Bases e políticas que precisam de confirmação

| Campo da regra | O que deve ser definido |
|---|---|
| Fundamento das bases (contador) | Registrar o tratamento e as parcelas que compõem/excluem as bases. |
| Exclusões da receita/base SN e da base regular | Escolher somente exclusões cabíveis. Lista vazia, com fundamento, confirma nenhuma exclusão; valores excluídos precisam existir no item. |
| Transição PIS/Cofins — operação de 2027 | A opção disponível confirma inaplicabilidade na operação e omissão dos grupos legados. Não selecionar por conveniência quando não for o caso. |
| Tratamento do IPI | Inaplicável, ou grupo manual sem destaque com CST/cEnq, nos limites implementados. IPI tributado continua pendente. |
| Totalização fiscal RTC | Igual ao comercial, ou tributos regulares por fora no cenário suportado. Não muda preços nem recebíveis automaticamente. |

A composição parte das parcelas do item: total menos descontos combinados já rateados, mais frete, seguro e despesas. As exclusões podem produzir bases diferentes para SN e regime regular; não há base única presumida para todos os tributos.

> LIMITE IMPORTANTE — Em NF-e vinculada à fatura, tributos regulares positivos por fora que excedam a parcela comercial faturada são bloqueados. Não aumentar manualmente o preço ou alterar o regime para contornar essa limitação.

<!-- pagebreak -->

## 6. Configure serviços e regras de NFS-e

### 6.1 Cadastros e datas

Revise os códigos do serviço, NBS, CNAE quando aplicável, município/local, ISS, exigibilidade e retenção. Na OS e no documento fiscal, informe **Data de prestação** e **Competência** explicitamente.

No cenário ordinário atualmente suportado, prestação e competência coincidem, estão no intervalo de 2027 a 2032 e não são posteriores à emissão. Não inferir essas datas da abertura/fechamento da OS ou da movimentação. Casos especiais precisam de tratamento próprio.

### 6.2 Regra separada para NFS-e

Crie uma regra com **Modelo fiscal = NFS-e**. Não transforme uma regra NF-e existente em regra de serviço. A regra NFS-e não utiliza CFOP/natureza e os critérios de produto da NF-e.

| Configuração | Como preencher no cenário suportado |
|---|---|
| Serviço específico | Opcional, para uma regra direcionada; a seleção continua sujeita à prioridade e compatibilidade. |
| CST/cClassTrib e origem | Selecionar combinação compatível com modelo, regime e vigência. Tributação ordinária calculada: classificação 000001. |
| cIndOp padrão | Seis dígitos, informado com orientação fiscal. Exceção válida do serviço prevalece. |
| Uso/consumo pessoal padrão | Sim ou Não explícito quando necessário; não derivar apenas de consumidor final. |
| Ajustes de bases NFS-e | A opção implementada confirma ausência de ajustes/deduções/repasses/benefício municipal. Outros casos permanecem pendentes. |
| Deslocamento na NFS-e | Confirmar inexistência ou integração ao serviço com o mesmo tratamento, uma vez por OS. |
| Bases NFS-e — 2027 a 2032 | Política NT 009 implementada: ISS no líquido, receita SN sem dedução do ISS e base regular com dedução do ISS. |
| Responsabilidade de cálculo | Autorizador calcula os valores finais; parâmetros manuais locais formam a memória de conferência. |

Também confirme fundamento e transição PIS/Cofins aplicável. A seleção de uma política expressa uma condição real da operação, não uma autorização para qualquer serviço.

> NFS-e SN/MISTA — O cálculo interno está disponível, mas a transmissão continua bloqueada por mapeamentos contratuais pendentes. O regime de apuração do ISS não substitui o regime IBS/CBS. Municipal/IPM RTC e cenários especiais também continuam pendentes.

<!-- pagebreak -->

## 7. Use na rotina de faturamento

### 7.1 Antes de confirmar

1. Confira a empresa, cliente/tomador e seu endereço vinculado à empresa.
2. Revise quantidades, preços, descontos, frete/despesas e referências das requisições/OS.
3. Confirme emissão, prestação e competência declaradas conforme o modelo.
4. Na fatura, abra **Prontidão fiscal** e resolva as pendências da composição.
5. Só então utilize a confirmação/geração fiscal prevista no fluxo da fatura.

A confirmação pode gerar financeiro e documentos conforme as opções escolhidas. A consulta de prontidão é somente leitura e não produz esses efeitos.

### 7.2 Produtos e serviços na mesma fatura

- A parcela de produtos pode gerar NF-e com tributação individual por item.
- A parcela de serviços pode gerar uma NFS-e consolidada se as OS forem compatíveis.
- Descontos combinados da origem e da fatura devem ser considerados pelo rateio existente; não descontar novamente no documento.
- Selecionar um serviço representativo não resolve conflitos entre os demais serviços.

### 7.3 Se as OS forem incompatíveis

O sistema verifica todos os itens, não apenas a primeira OS. Compara parâmetros relevantes como local, ISS/retenção, classificação, regime, indicadores, percentuais e datas.

**Conflito dentro de uma OS:** corrigir a OS ou o cadastro de origem. **Conflito entre OS:** separar a composição em faturas compatíveis. A regra também bloqueia confirmação sem emissão imediata. Não há divisão automática em múltiplas NFS-e para a mesma fatura.

### 7.4 Depois de gerar o rascunho

Abra **Prontidão e memória fiscal** no documento. Revise os dados e, se for necessário, use o recálculo explícito do capítulo seguinte. Depois solicite o envio no cenário homologado e acompanhe processamento, consulta e retorno.

> ACEITE NÃO É AUTORIZAÇÃO — Uma resposta de aceite para processamento, como 5023, não autoriza a nota. Acompanhe o resultado final, protocolo, XML e documento auxiliar. Em resposta incerta ou conciliação pendente, consulte a situação antes de tentar nova emissão.

<!-- pagebreak -->

## 8. Consulte a memória e revise rascunhos

### 8.1 Prontidão e memória fiscal

A ação mostra cálculo local, disponibilidade do payload e homologação em campos separados. Também exibe pendências por item/campo e orientação de onde corrigir.

Na memória, confira regime, enquadramento, regra/vigência, CST/cClassTrib, origem dos parâmetros, bases/exclusões, percentuais, valores, arredondamento e referências das requisições/OS. Quando disponíveis, abra os detalhes técnicos e a conferência do retorno NFS-e.

| Estado da memória | Interpretação e ação |
|---|---|
| Ausente | O item ainda não possui memória RTC registrada; pode existir apenas uma proposta de cálculo. |
| Coerente com o cálculo atual | A memória registrada corresponde à simulação atual executada. Isso não comprova homologação. |
| Diferente do cálculo atual | Houve mudança relevante de configuração/dados; revisar o rascunho antes de enviar. |
| Histórica | Consultar os dados registrados. Não substituir pelos parâmetros atuais. |

### 8.2 Revisar e recalcular tributos

1. Corrija o cadastro ou parâmetro de origem com o responsável.
2. Abra **Revisar e recalcular tributos** no rascunho permitido.
3. Compare os valores registrados com os propostos e revise as pendências.
4. Clique em **Aplicar recálculo do rascunho** para persistir a nova memória.
5. Consulte novamente a prontidão. Recalcular não envia a nota e não libera um contrato bloqueado.

A aplicação revalida permissões e estado no servidor, é transacional e gera auditoria. Falha de um item impede a substituição de todos. Não altera preços, quantidades, descontos, origens, estoque, financeiro ou numeração.

### 8.3 Quando não é permitido recalcular

Documentos autorizados/finalizados, em fila/processamento, com comunicação fiscal ou efeitos iniciados, chave/consumo de sequência, importação e outros estados protegidos ficam somente para consulta histórica. O caminho RTC explícito destina-se a rascunhos de saída com emissão declarada a partir de 2027.

Para consultar, o usuário precisa de visualização do documento; para recalcular, também de atualização. Não ter acesso à ação pode decorrer da permissão, do escopo do registro ou do estado fiscal.

<!-- pagebreak -->

## 9. Possibilidades e limites da versão

**“Implementado localmente” não significa “homologado em produção”.** Nesta edição, a homologação externa RTC está em andamento.

| Cenário | Situação atual |
|---|---|
| Parâmetros manuais por empresa, atividade e vigência | Implementados, com padrões e exceções por produto/serviço. |
| NF-e SN com IBS total e CBS | Cálculo, memória e payload conectados nos tratamentos suportados; falta homologação externa do caso real. |
| NF-e com produtos de tratamentos diferentes | Permitida nos tratamentos implementados, com tributação individual. Não implica suporte a todos os CST. |
| NF-e regular avulsa ordinária | Caminho local conectado, com políticas e conciliação explícitas; depende de homologação. |
| NF-e regular por fora positivo na fatura | Bloqueado quando excede a parcela comercial faturada. |
| Regime misto na NF-e | Cálculo local disponível; transmissão depende de representação contratual verificada. |
| Devolução parcial com memória RTC de origem | Calcula proporcionalmente preservando tratamento/percentuais originais; origem sem memória não é reconstruída com taxas atuais. |
| NFS-e nacional regular ordinária 000001 | DPS, cálculo/memória local e conferência parcial conectados; falta confronto integral e homologação externa. |
| NFS-e SN ou mista | Cálculo/memória local disponíveis; transmissão bloqueada por campos/mapeamentos pendentes. |
| Serviços de várias OS na mesma NFS-e | Somente quando compatíveis. Divergência exige correção/separação de faturas. |
| Municipal/IPM RTC, exterior e ajustes especiais | Sem liberação para os cenários RTC pendentes. O fluxo legado não comprova suporte RTC. |
| Reduções/diferimentos, monofasia, crédito/ST e IPI tributado | Não presumir suporte; tratamentos não implementados continuam bloqueados. |

### O que este módulo não faz

Não consulta/importa automaticamente alíquotas ou regimes, não integra com PGDAS-D e não apura DAS, RBT12, folha ou Fator R. Split payment não faz parte desta entrega. Não determina o enquadramento jurídico da empresa sozinho nem transforma uma configuração incompleta em alíquota zero.

O foco inicial é ME/EPP do Simples, com caminhos regulares delimitados. Não estender automaticamente as conclusões a MEI ou a outro cenário não habilitado.

<!-- pagebreak -->

## 10. Exemplos para entender a conferência

> DADOS FICTÍCIOS — Os percentuais a seguir servem apenas para explicar o sistema. Não são alíquotas recomendadas, não representam apuração do DAS e não autorizam emissão.

### Exemplo A — produto no SN

Suponha que o contador tenha confirmado uma operação suportada com base de R$ 900,00 após os descontos e exclusões cabíveis. Percentuais fictícios: IBS total 0,1000% e CBS 1,0000%.

| Conta | Resultado |
|---|---|
| IBS = 900,00 × 0,1000 ÷ 100 | R$ 0,90 |
| CBS = 900,00 × 1,0000 ÷ 100 | R$ 9,00 |

No grupo SN, o IBS é total, sem divisão artificial entre estadual e municipal. Esses destaques não aumentam automaticamente o preço ou o recebível da fatura.

### Exemplo B — duas OS com deslocamento

Considere serviços de R$ 100,00 e R$ 200,00, deslocamento de R$ 20,00 em uma OS e desconto combinado já apurado de R$ 30,00. As OS são compatíveis e o deslocamento foi confirmado como parte do serviço.

| Componente | Valor |
|---|---|
| Bruto comercial dos serviços e deslocamento | R$ 320,00 |
| Desconto combinado | R$ 30,00 |
| Líquido do serviço | R$ 290,00 |
| ISS fictício de 5% sobre o líquido | R$ 14,50 |
| Base/receita SN neste exemplo, sem deduzir ISS | R$ 290,00 |
| Base regular no cenário NT 009 implementado: 290,00 − 14,50 | R$ 275,50 |

Com IBS total fictício de 0,1000% e CBS de 1,0000%, a expectativa SN seria R$ 0,29 e R$ 2,90. A memória SN pode ser calculada, mas a transmissão NFS-e SN continua bloqueada. No regular, cada tributo utiliza o percentual e a base aplicáveis; os valores finais autorizados precisam ser confrontados com o XML.

### Exemplo C — mudança de percentual

Se o contador alterar uma alíquota vigente, a nota já autorizada conserva os dados originais. Em um rascunho permitido, a tela pode indicar diferença entre memória e proposta; só **Aplicar recálculo do rascunho** grava a revisão. Não editar impostos de uma nota autorizada para acompanhar o novo cadastro.

<!-- pagebreak -->

## 11. Obrigações e responsabilidades

### 11.1 Quem responde por cada parte

| Responsável | O que precisa garantir |
|---|---|
| Empresa / responsável fiscal | Veracidade dos cadastros e operações, documentos aplicáveis, revisão das pendências, acompanhamento de rejeições e organização das evidências e arquivos fiscais. |
| Contador | Confirmar regime/opções e vigências legalmente aplicáveis, classificação, base, percentuais efetivos, retenções, exclusões, transição e obrigações tributárias da empresa. Validar os cenários e resultados. |
| Operador / faturamento / BPO | Selecionar empresa e cliente corretos; informar origens/datas/valores; respeitar compatibilidade das OS; conferir memória, solicitar envio e acompanhar o resultado final dentro de suas permissões. |
| Administrador do sistema | Configurar acesso e integração por empresa, ambiente/credenciais/séries, implantação do esquema, filas/retornos, backups e manutenção da instalação. |
| IntegraNotas / autorizador | Processar o contrato/rota suportados e devolver a situação efetiva. Na NFS-e nacional regular, os cálculos finais do autorizador devem ser confrontados com a memória local. |

### 11.2 Obrigações fiscais fora da automação RTC

- Emitir o documento fiscal aplicável à operação e observar as regras do ente/ambiente competente.
- Manter enquadramento, dados, datas, bases, percentuais e retenções compatíveis com a realidade e com as normas aplicáveis.
- Acompanhar rejeições, cancelamentos e demais eventos por seus fluxos próprios; uma rejeição não justifica alterar o enquadramento sem fundamento.
- Guardar XML, protocolos, eventos e demais evidências pelo prazo legal aplicável, definido com o contador. O documento auxiliar não substitui o arquivo fiscal exigido.
- Apurar, declarar e recolher os tributos e entregar obrigações acessórias aplicáveis. PGDAS-D, DAS e demais declarações/recolhimentos não são executados por este módulo RTC.

### 11.3 Regras do sistema não são calendário legal

O corte de 2027 e os tratamentos disponíveis descrevem a implementação, não um calendário universal de exigências. Início de obrigação, opção pelo regime, prazos, dispensas e efeitos da transição precisam ser confirmados para a empresa, modelo e período. Selecionar uma opção na tela não prova a opção fiscal perante o Fisco.

**Orientação prática:** registre a instrução do contador nas observações/fundamentos e revise-a a cada mudança relevante. Não há escolha automática do “menor imposto” nem substituição da responsabilidade fiscal pelo software.

<!-- pagebreak -->

## 12. Resolva as pendências mais comuns

| Mensagem ou situação | Onde agir |
|---|---|
| Sem regime/vigência na data | Perfil Fiscal: cadastrar o período correto com o responsável. Não usar uma data artificial para encontrar um percentual. |
| Alíquota ausente ou vencida | Enquadramentos tributários: revisar período do regime, aplicação e percentuais. Vazio não é zero. |
| Enquadramento inválido/inativo | Cadastro do item ou padrão do Perfil Fiscal: corrigir a seleção ou remover explicitamente a exceção para herdar. |
| Classificação/regra incompatível | Regras Fiscais e exceção cClassTrib: conferir CST, modelo, data, atividade e regime. Não substituir por código genérico sem orientação. |
| Conflito entre regras RTC | Revisar critérios de correspondência e prioridades. Uma regra mais específica pode prevalecer antes do desempate. |
| Serviços incompatíveis na fatura | Conferir todos os itens indicados. Corrigir dentro da OS ou separar OS em faturas compatíveis. |
| Datas de prestação/competência inválidas | OS e documento fiscal: informar as datas reais; o cenário ordinário exige a combinação suportada. |
| Destinatário/tomador sem endereço válido | Cadastro do cliente e endereço vinculado à empresa da nota. |
| Formas de pagamento não conciliadas na NF-e | Documento fiscal: declarar as formas corretas e conferir o total fiscal. Sem pagamento só quando explicitamente aplicável. |
| Memória desatualizada | Corrigir a origem, revisar a proposta e aplicar recálculo apenas em rascunho permitido. |
| Sem ação de recálculo | Conferir estado do documento, comunicação/efeitos e permissões. Autorizado/finalizado é histórico. |
| Pendência de schema/contrato SN ou misto | Provedor/equipe técnica: não inventar campos nem preencher tributo inaplicável com zero para forçar envio. |
| Envio incerto / RPS em conciliação | Consultar a situação e seguir o tratamento fiscal da pendência. Não gerar outra nota para a mesma operação sem conciliar. |
| XML com identidade ou valores divergentes | Conferir emitente, DPS/RPS, série, base, tributos e retorno efetivo; encaminhar ao contador/provedor. Não importar taxas do XML nem refazer a nota autorizada. |

**Ordem de correção:** origem da operação → cadastro/parâmetro → simulação → aplicação explícita no rascunho → nova conferência → envio no cenário validado.

<!-- pagebreak -->

## 13. Faça a primeira homologação

### 13.1 Sequência prática

1. Identifique a empresa e a instalação destinadas aos testes. Confirme **Ambiente Ativo = Homologação**, credenciais, séries e modelo/rota.
2. Prepare os cadastros pela página de preparação fiscal e obtenha do contador os parâmetros e valores esperados do cenário escolhido.
3. Escolha primeiro um cenário implementado e com contrato disponível. Os cenários bloqueados continuam sem envio até adequação verificável.
4. Gere um rascunho, confira a composição e a memória e registre o payload efetivamente enviado sem credenciais.
5. Envie, acompanhe consulta/webhook e obtenha a situação final, protocolo, XML e documento auxiliar.
6. Compare origens, descontos, deslocamento, bases, percentuais, valores, totais e pagamentos. Confira também a ausência de duplicação de efeitos.
7. Registre o resultado com o contador e o provedor. Liberar um cenário validado não homologa automaticamente todos os demais.

### 13.2 O que a conferência XML comprova

A conferência NFS-e verifica uma única nota, o CNPJ e número/série da DPS em relação ao RPS local antes de comparar valores. Ausência não é zero; outro documento do mesmo emitente não deve ser aceito apenas porque os valores coincidem.

O diagnóstico é de expectativas numéricas locais: não valida assinatura digital, XSD ou protocolo, nem altera a autorização. No regular, bases/ISS correspondentes ainda deixam a conferência pendente até o confronto completo dos totais com XML verificável.

### 13.3 Registro mínimo da empresa

Empresa / ID: ____________________  Responsável: ____________________

Contador: ________________________  Data da revisão: ________________

Regime / vigência: ________________  Cenário / modelo: _______________

Resultado / protocolo / evidências: __________________________________

### Referências e atualização

- Manual baseado nos formulários e serviços do Tornedon; fases 09/10 em `2c67cbb5`, fase 11 em desenvolvimento nesta edição.
- Continuidade técnica: `plans/reforma-tributaria-2027-status.md` e matriz `plans/reforma-tributaria-2027-fase-11.md`.
- [IntegraNotas — NF-e](https://integranotas.com.br/doc/nfe) e [NFS-e](https://integranotas.com.br/doc/nfse).
- [Portal Nacional da NF-e](https://www.nfe.fazenda.gov.br/portal/) e [documentação RTC da NFS-e nacional](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc).
- [LC 214/2025, texto compilado](https://www.planalto.gov.br/ccivil_03/leis/lcp/lcp214compilado.htm) e [LC 123/2006, texto compilado](https://www.planalto.gov.br/ccivil_03/leis/lcp/lcp123.htm): consultar com o contador a redação e os atos aplicáveis ao caso concreto.

**Revise este manual quando houver mudança de contrato, implementação ou norma. A versão atual ainda não declara homologação externa RTC concluída.**
