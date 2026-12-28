# Fase 10 — preparação das empresas existentes

## Ponto de entrada

No painel administrativo, abrir **Configurações → Preparação fiscal 2027**. A página exige `settings.manage`, vínculo ativo e usuário/empresa ativos. O diagnóstico inicial consulta 01/01/2027 automaticamente. Para outra data a partir dessa, clicar em **Atualizar diagnóstico**. A referência não grava vigências. O percentual mede apenas enquadramentos resolvidos. **Revisar pendências** abre o catálogo autorizado com filtro pela data consultada.

O relatório é um inventário somente leitura:

- perfil ativo e cobertura do histórico de regimes na data;
- padrões por atividade e validade dos enquadramentos selecionados;
- produtos ativos faturáveis e serviços ativos com enquadramento resolvido por padrão ou exceção;
- contagens agregadas das pendências de atividade/enquadramento/classificação específica;
- categorias utilizadas cujos percentuais precisam de revisão por vigência, sem transformar ausência em zero nem exigir percentuais de um tratamento que dispense cálculo;
- quantidade de regras RTC ativas por modelo/perfil/data, sem presumir cobertura de todas as operações.

O serviço `FiscalCompanyPreparationService` usa os resolvedores e o carregamento fiscal já existentes, em lotes de até 500 cadastros. Não cria documentos nem modifica empresas, perfil, regimes, produtos, serviços, percentuais, preços ou histórico. O relatório não contém nomes/IDs dos produtos e serviços; as informações individuais continuam nos cadastros e espaços sujeitos às permissões próprias.

## Preparar uma empresa

1. **Perfil Fiscal:** conferir o regime cadastral e registrar as vigências reais de IBS/CBS. Não usar o regime de hoje para inventar períodos anteriores.
2. **Enquadramentos tributários:** criar categorias por tipo/atividade e registrar percentuais e vigências informados pelo responsável/contador. Zero deve ser informado explicitamente. Não duplicar datas de uma competência antiga para a nova sem revisão.
3. **Perfil Fiscal → padrões:** selecionar categorias para revenda, fabricação própria, encomenda e serviços conforme as atividades efetivamente utilizadas. Campos sem aplicação podem permanecer sem padrão. A gravação existente é explícita e auditada; não regrava cada produto/serviço.
4. **Produtos/serviços:** revisar exceções e classificações. Utilizar as atribuições em lote existentes somente sobre seleção explícita. Uma exceção inativa/incompatível precisa ser corrigida no cadastro, não é apagada pelo diagnóstico. O indicador legado `is_custom_manufacturing` representa fabricação própria; não converter em encomenda automaticamente.
5. **Regras fiscais:** revisar modelo, CST/cClassTrib, origem dos parâmetros, validade, prioridade, políticas/fundamento de bases e transição. Criar regras NFS-e próprias: regras NF-e/legadas não são reinterpretadas. Nenhuma regra ou percentual é copiado de outra empresa.
6. **Nova consulta:** executar novamente o inventário na data desejada e usar a prontidão da fatura/documento para conferir o cenário real. Cliente, origem produtiva, tributos legados, município, datas de prestação/competência e compatibilidade das OS dependem da operação; o inventário não os resolve por suposição.
7. **Rascunhos existentes:** abrir a memória e revisar o recálculo explícito entregue na fase 09. Alterar o cadastro não atualiza silenciosamente os impostos do rascunho. Documentos autorizados/finalizados/importados/com comunicação ou efeitos continuam protegidos pelo fluxo de recálculo.

## Implantação do esquema

As migrations fiscais das fases anteriores são aditivas e devem seguir o processo normal de implantação, com backup e conferência do ambiente pelo operador. Esta implementação não executou migrations na base operacional nem criou um comando de atualização automática de empresas.

Comandos de inspeção para o operador, no ambiente de implantação:

```sh
php artisan migrate:status
php artisan migrate --pretend
```

Conferir as migrations fiscais listadas no arquivo de status e quaisquer outras migrations pendentes do checkout: `migrate --pretend` inclui todas as pendências, não apenas esta reforma. A execução efetiva da implantação fica no procedimento operacional da instalação. Não executar rollback como mecanismo de desfazer parâmetros manuais/histórico; revisar dados com os serviços existentes.

## Aceite e limites

- Diagnóstico não realiza escrita ou transmissão; consultas por lote não crescem por produto.
- Empresas/cadastros legados incompletos geram pendências, não backfill de taxas/vigências.
- Padrões manuais alcançam cadastros antigos sem regravá-los; exceções inválidas não recebem fallback.
- Isolamento por empresa e autorização são rechecados pelo serviço, mesmo com ator previamente carregado.
- Texto do cadastro é escapado na página; relatório permanece somente leitura e não é usado como entrada de uma ação de gravação.
- Não existe estado global “empresa homologada/pronta para emitir”. Cálculo, payload e homologação são distintos. Os bloqueios SN/misto/especiais documentados nas fases 07/08 permanecem até confirmação contratual e homologação da fase 11.

Próxima etapa: fase 11, com provedor/contador e ambiente de homologação, usando cenários e XML efetivos. Os testes locais não equivalem a autorização fiscal.
