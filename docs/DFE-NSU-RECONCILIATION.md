# DF-e: identidade, NSUs e reconciliação

## Operação

- Acesse **Financeiro → NSUs da SEFAZ** (também disponível pela lista de DF-es).
- **Buscar NSU específico** aceita NSU com até 15 dígitos, inclusive ainda não cadastrado. A fila executa `consNSU` com o certificado da empresa ativa. Não altera o cursor da distribuição incremental.
- **Buscar XML** repete a consulta do NSU da linha. Não garante XML completo: o NSU identifica um recebimento, que pode ser resumo. Um XML completo distribuído em outro NSU será associado ao mesmo DF-e pela chave.
- A tela exibe o documento associado, schema, recebimentos, erro e estado da última consulta. O histórico no detalhe do DF-e preserva NSUs diferentes e uploads sem NSU.
- Somente superadministrador ativo com acesso à empresa pode usar **Editar DF-e**. Exige motivo, registra diferenças e valida chave contra o XML e a nota vinculada. Não permite trocar empresa, arquivos, manifestações ou vínculos financeiros por formulário.
- Repetir NSU/schema/hash não repete efeitos. Conteúdo diferente para o mesmo NSU é preservado e rejeitado para atualização automática.

## Desempenho das listagens

- A lista de DF-es mantém projeção reduzida, sem itens JSON, payload da distribuição, auditorias ou parcelas financeiras. O histórico de NSUs não é carregado nessa listagem.
- A lista de NSUs carrega somente as colunas da tabela e os campos `id`, `company_id`, `document_key` e `document_number` dos DF-es em uma consulta agrupada. A quantidade de recebimentos usa `withCount` com subconsulta SQL apoiada no índice da FK; não há um `count()` separado por linha.
- O histórico completo de recebimentos é buscado somente ao abrir a ação correspondente ou o detalhe do documento.
- Autorizações de edição, busca e links de visualização são calculadas por instância da tabela, com conferência da empresa de cada linha. Não há cache persistente de permissões: cada requisição Livewire revalida os acessos.
- A atualização automática de 15 segundos ocorre apenas se a página visível contém consultas na fila ou em execução.
- O índice `(company_id, query_status, nsu)` atende a filtragem por situação com ordenação por NSU. A ordenação sem filtro utiliza o índice único `(company_id, nsu)`.
- `SefazListingPerformanceTest` compara páginas com 1 e 20 registros, tanto para superadministrador quanto para usuário com papel da empresa, e verifica projeção de dados, renovação de permissões e polling.

## Implantação

1. Executar as migrations e reiniciar workers após publicar o código.
2. Manter a distribuição incremental ativa: consultar um resumo por NSU não substitui a descoberta dos novos NSUs.
3. Levantar os XMLs antigos por empresa; não alterar o cursor para tentar reparar documentos antigos.

## Diagnóstico histórico (somente leitura)

```sh
php artisan sefaz:diagnose-identities ID_EMPRESA --json
php artisan sefaz:backfill-nsu-history ID_EMPRESA
```

O diagnóstico compara a identidade armazenada com resumo, XML completo e nota vinculada; aponta o candidato canônico na mesma empresa. Retorna código 1 quando encontra inconsistências. Não consulta a SEFAZ nem grava registros.

O backfill simula por padrão. Para registrar somente evidências recuperáveis:

```sh
php artisan sefaz:backfill-nsu-history ID_EMPRESA --apply
```

O backfill não modifica identidade/status/vínculos dos documentos. Usa o NSU contido no nome preservado do arquivo, quando comprovável. Não atribui o último NSU do registro a arquivos históricos arbitrários. Marca XML divergente como rejeitado. Evidências não preservadas em arquivos não podem ser reconstruídas por suposição.

## Estratégia de correção dos registros existentes

Antes de alterar dados, preservar backup do banco e dos XMLs, gerar o relatório por empresa e revisar os vínculos e manifestações dos candidatos.

1. **Chave errada sem registro canônico:** validar protocolo/Id/destinatário e conferir nota/conta vinculadas. A edição administrativa pode corrigir a identidade se os invariantes forem satisfeitos. Registrar o motivo.
2. **Resumo correto e completo em outro registro:** consolidar no ID do resumo apenas após comparar os dois históricos. Transferir evidências e mapeamentos compatíveis, preservar manifestações e seus protocolos, e reaproveitar nota/conta existentes. Registrar snapshots integrais e mapeamento dos IDs de origem. Não executar uma nova importação para obter esse resultado.
3. **Registro de uma nota referenciada contaminado:** separar recebimentos pela identidade real dos XMLs; não assumir que todo o histórico do registro pertence ao XML completo mais recente.
4. **Notas/contas distintas, pagamentos, manifestações conflitantes ou XMLs discordantes:** revisão individual. Não unificar contas, recalcular parcelas, excluir notas, estornar movimentos ou reenviar manifestação automaticamente.
5. **XML ausente/inválido:** manter pendência para obtenção da evidência. Número, série e valor não autorizam consolidação.

A consolidação histórica não é automática nesta entrega: os casos de colisão exigem decisão com os dados reais. O diagnóstico e o backfill são repetíveis e permitem preparar essa decisão sem destruir informação. Nenhuma rotina apaga documentos fiscais ou financeiros para resolver duplicidade.

## Concorrência

A primeira inserção é serializada por empresa em transação, seguida de bloqueio do DF-e. O índice único `(company_id, document_key)` é preservado. Manifestação e falha de atualização releem o registro com bloqueio. A importação valida XML/empresa/chave após bloquear o documento.

O teste MySQL de concorrência exige banco de teste dedicado, extensão `pcntl` e configuração `phpunit.dfe-mysql.xml`. Não executar contra banco operacional.

```sh
php artisan test --configuration=phpunit.dfe-mysql.xml
```

A configuração fixa o banco `tornedon_dfe_test`; as credenciais/host vêm do ambiente. O teste executa migrations nesse banco e cria seus próprios registros, sem limpar tabelas operacionais.
