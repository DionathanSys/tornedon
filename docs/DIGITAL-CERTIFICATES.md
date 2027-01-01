# Certificados digitais A1: operação e implantação

## O que muda

Uma ação em **Configurações → Identidade da Empresa → Atualizar certificado digital** recebe PFX/P12 (até 1 MB) e senha. Exige novamente a senha de acesso do usuário. A mesma versão é enviada à IntegraNotas e ativada para consulta DF-e/manifestações diretamente na SEFAZ.

- Novos envios exigem CNPJ completo do emitente, extraído exclusivamente do SAN `otherName` OID `2.16.76.1.3.3`. Não se presume que a IntegraNotas aceita matriz/filial apenas por CNPJ-base. A importação de certificados já utilizados na SEFAZ preserva a regra anterior de CNPJ-base.
- A cadeia deve validar até raízes ICP-Brasil provisionadas pelo operador. São conferidos período de validade, uso para assinatura e TLS cliente e correspondência da chave privada. O fluxo exige chave RSA de pelo menos 2048 bits (compatibilidade com o XMLDSIG RSA-SHA256 das manifestações); certificados EC e assinaturas MD5/SHA-1 são rejeitados. Não há consulta online CRL/OCSP: verificação automática de revogação não faz parte desta entrega.
- Material privado vai exclusivamente ao disco `r2`, já criptografado com Sodium XChaCha20-Poly1305, nonce aleatório e chave individual. Chave individual protegida por uma chave mestra dedicada, com AAD vinculando empresa/UUID/finalidade/versão do envelope.
- Senha e PFX originais não são persistidos pelo serviço. O upload HTTP/Livewire ainda usa arquivos temporários **privados** até o processamento; são removidos após a tentativa e os abandonados seguem a limpeza do Livewire. Não há download/preview do A1 na interface. Uploads temporários do Livewire usam agora o disco `private-uploads` para evitar exposição de originais.
- SEFAZ usa `CURLOPT_SSLCERT_BLOB` / `CURLOPT_SSLKEY_BLOB`. Nunca grava chave privada PEM em arquivo. A validação de cadeia escreve apenas intermediárias **públicas** em temporário, removido em `finally`.
- Comunicação de certificados com a IntegraNotas usa HTTP Client Laravel: HTTPS com verificação TLS, destinos fixos, sem redirects/retries automáticos, timeouts e respostas sanitizadas. Não usa o transporte do SDK instalado, que desabilita a verificação TLS.
- O loader operacional não lê `companies.certificate`, senha de preferência, arquivos locais, discos padrão/public ou `openssl -legacy`.

## Acompanhamento no painel Management

Em **Management → Empresas**, a listagem mostra a situação do A1, sua validade (ordenável) e se existe atualização pendente. O filtro **Situação do certificado** permite localizar empresas sem certificado ativo, certificados vencidos, ainda não vigentes, com vencimento em até 60 dias, válidos por mais de 60 dias ou com atualização pendente.

Ao editar uma empresa, a seção **Certificado digital A1** mostra titular, CNPJ, emissor, início/fim de validade, prazo restante, ativação, último envio confirmado à IntegraNotas e a última versão/tentativa. Uma versão pendente ou rejeitada é apresentada separadamente do certificado ativo: a falha de uma troca não faz a tela declarar que o A1 anterior deixou de ser válido. Migração sem envio remoto não aparece como sincronização confirmada.

Esse acompanhamento segue o acesso administrativo já existente ao cadastro de empresas do Management e utiliza somente metadados. A relação do certificado ativo confere também a empresa proprietária; um ponteiro inconsistente não expõe metadados de outra empresa. A página não faz consulta automática ao R2, à SEFAZ ou à IntegraNotas; validade local e histórico de envio não substituem o diagnóstico operacional. Segredos e referências privadas de armazenamento não são exibidos.

## Configuração de produção — corrigir antes do deploy

No `.env` efetivamente utilizado pelo PHP-FPM e CLI (os exemplos do Supervisor usam `/var/www/tornedon`):

```dotenv
APP_ENV=production
APP_DEBUG=false
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
SESSION_ENCRYPT=true

FILESYSTEM_DISK=local
ATTACHMENTS_DISK=r2
COMPANY_LOGO_DISK=r2

# Preservar as credenciais R2 atuais, já testadas no servidor:
R2_ACCOUNT_ID=...
R2_ACCESS_KEY_ID=...
R2_SECRET_ACCESS_KEY=...
R2_BUCKET=...
R2_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com

# Nova configuração:
DIGITAL_CERTIFICATES_ENABLED=false
DIGITAL_CERTIFICATE_KEY_VERSION=v1
DIGITAL_CERTIFICATE_ENCRYPTION_KEY=<32 bytes aleatorios em base64>
DIGITAL_CERTIFICATE_CA_BUNDLE=/caminho/protegido/icp-brasil-roots.pem
```

Gerar a chave **no servidor**, copiar diretamente para o gerenciador de segredos/`.env` protegido e guardar backup seguro separado do banco e do R2:

```bash
php -r 'print base64_encode(random_bytes(32)).PHP_EOL;'
```

A saída é um segredo: não enviar em tickets/chat, gravar em logs de CI ou commitar. Não regenerar a cada deploy. Não alterar a `APP_KEY` existente: tokens/webhook usam `Crypt`/APP_KEY; certificados usam a chave dedicada. Perder a chave dedicada impede recuperar o material no R2. O processo web/worker que usa todos os segredos continua sendo uma fronteira de confiança.

Provisionar um PEM contendo **somente raízes ICP-Brasil confiáveis**, obtidas no [repositório oficial ITI](https://www.gov.br/iti/pt-br/assuntos/repositorio) e com fingerprints conferidos por canal confiável. Não confiar na raiz que vier no PFX nem usar todo o bundle genérico do sistema como raízes fiscais. Certificados DER públicos devem ser convertidos para PEM. O pacote de confiança é um pré-requisito operacional deliberado: sem ele a importação/envio é bloqueada. Se faltarem intermediárias no PFX, reexportar incluindo a cadeia.

R2: manter bucket privado, sem domínio público/`r2.dev`/CDN. As credenciais devem ter somente acesso ao bucket necessário. Preferir bucket/credencial exclusivos para certificados quando houver separação de storage; a aplicação utiliza o disco `r2` já existente, portanto a separação deve considerar também anexos/logos que o utilizam. Não é preciso mudar `FILESYSTEM_DISK`.

Permissões: `.env`, bundle de confiança e diretórios privados não devem ser graváveis por usuários não autorizados. O deploy restringe `storage/app/private/certificates` e `storage/app/private-uploads` a proprietário/grupo web e remove ACLs amplas nesses caminhos. Pré-criar `storage/app/private-uploads` com grupo web e sem ACL herdada antes de liberar uploads caso ele ainda não exista; o adapter cria arquivos privados `0600` e subdiretórios `0700`. Conferir usuários/grupos de FPM/CLI no servidor.

`SESSION_ENCRYPT=true` pode exigir novo login das sessões antigas. Confirmar cookie `Secure` no navegador e reconhecimento de HTTPS pelo proxy Cloudflare. Não é possível comprovar a configuração do FPM só pelo diagnóstico CLI.

## Janela de implantação / cutover

**Esta versão remove a leitura antiga operacionalmente. Não executar um deploy convencional que reabra o tráfego antes da migração.** Reserve janela controlada, suspenda scheduler/consumidores de sincronização e mantenha a aplicação em manutenção até validar os certificados recuperáveis. O script de deploy normalmente retira manutenção ao terminar; coordenar essa etapa explicitamente.

1. Corrigir ambiente/debug em produção e preparar backup protegido. Não colocar certificados/senhas nos relatórios de implantação.
2. Distribuir o código e configurar chave + roots; manter `DIGITAL_CERTIFICATES_ENABLED=false`.
3. Executar migrations (`php artisan migrate --force`). A estrutura é aditiva; a coluna antiga é preservada apenas para migração/limpeza.
4. Recarregar configuração (`php artisan config:cache`) e reiniciar FPM quando necessário. Validar chaves e acesso R2:

```bash
php artisan certificates:health --storage
```

O `--storage` grava/lê/exclui somente um objeto aleatório de diagnóstico. O comando pode retornar falha por empresas ainda não migradas: analisar as linhas individualmente. Não imprime tokens/chaves/certificados. Confirme privacidade do bucket no painel Cloudflare; o teste de acesso não prova ausência de publicação.

5. Criptografar os segredos fiscais existentes (com compatibilidade de leitura dos valores antigos durante a transição):

```bash
php artisan certificates:encrypt-fiscal-secrets --dry-run
php artisan certificates:encrypt-fiscal-secrets
```

Tokens de produção/homologação e segredo do webhook são criptografados com `Crypt` autenticado e vinculados a empresa/chave de preferência. Novas gravações já são protegidas; leituras não usam cache de 24h. O comando invalida entradas antigas do Redis, sem flush global. Campos da tela NF-e ficam vazios e só substituem o segredo quando preenchidos; em branco preserva o existente. Segredos são omitidos de serialização genérica e de `getAll()`. Backups históricos podem continuar contendo valores antigos.

6. Diagnosticar e importar certificados. Comandos idempotentes, um lock por empresa; simulação não grava banco/objeto R2, mas usa lock temporário e validação de cadeia:

```bash
php artisan certificates:migrate-to-r2 --dry-run
php artisan certificates:migrate-to-r2 --company=5
php artisan certificates:migrate-to-r2 --company=7
php artisan certificates:migrate-to-r2 --company=2 --import-legacy --dry-run
php artisan certificates:migrate-to-r2 --company=2 --import-legacy
php artisan certificates:migrate-to-r2 --company=13 --import-legacy --dry-run
php artisan certificates:migrate-to-r2 --company=13 --import-legacy
```

Esses IDs refletem o diagnóstico informado pelo operador: 5/7 abriam normalmente; 2/13 requeriam compatibilidade; 4/10 não tinham arquivo nos caminhos verificados. Validade e titularidade ainda serão conferidas na importação real. O comando sem filtro continua pelas demais empresas e retorna falha se qualquer uma não puder ser migrada.

Importação antiga aceita somente `storage/app/private/certificates/{id}/arquivo.pfx|p12`, sem traversal, links que escapem da origem ou busca automática em outros discos. Outros formatos devem ser tratados individualmente fora da operação normal. **Não utilizar o comando genérico `storage:migrate-to-r2` para certificados.**

`--import-legacy` autoriza um processo OpenSSL isolado com timeout de 20s. Senha em stdin; caminho do PFX criptografado como argumento; chave privada sai somente em stdout e não é logada. Não muda providers globais nem cria PEM privado temporário. O importador nunca é chamado pelo loader/serviços SEFAZ ou pela interface de upload. Remover a ferramenta após encerrar a migração é possível sem alterar o loader.

Cada importação valida, criptografa, grava e relê do R2 antes de ativar. Preserva PFX/senha antigos até a limpeza. **Não envia nem substitui certificado na IntegraNotas**, para não sobrescrever remotamente uma versão mais nova. A validade remota pode ser conferida sem substituir:

```bash
php artisan certificates:remote-status --company=5
```

O contrato GET documentado retorna validade, sem fingerprint. Por isso, esse GET não marca uma versão local como sincronizada, mesmo que as datas sejam iguais. Há também ação de consulta na interface.

7. Resolver empresas 4/10 por recuperação de backup/volume autorizado ou novo upload após habilitar a gestão. Sem versão ativa elas não entram na fila automática de DF-e. Emissões que dependem exclusivamente do certificado já cadastrado na IntegraNotas não são bloqueadas por ausência local. Não se recupera chave privada via GET da IntegraNotas.
8. Concluir conferência das empresas que utilizarão DF-e; definir `DIGITAL_CERTIFICATES_ENABLED=true`, executar novamente `config:cache` e reiniciar workers/Horizon/scheduler (por exemplo `php artisan horizon:terminate`, se gerenciado pelo Supervisor). Reabrir tráfego somente após verificar a versão implantada/configuração nos processos web e de fila.
9. Fazer consulta DF-e e manifestação controladas, respeitando intervalo/limites SEFAZ e eventos reais. Estes testes não são executados automaticamente nem utilizam credenciais reais na suíte.
10. Após validação operacional, limpar as origens migradas:

```bash
php artisan certificates:cleanup-legacy --company=5 --dry-run
php artisan certificates:cleanup-legacy --company=5
```

Repetir para 7/2/13. Limpeza exige versão ativa íntegra no R2 e origem com SHA-256 idêntico ao registrado na migração, com proteção de retomada se houver interrupção. Não exclui arquivo substituído externamente. Remove referência antiga, preferência de senha e sua entrada de cache. A senha órfã da empresa 3 não é removida em massa: após confirmar que não será recuperado nenhum certificado, um administrador pode removê-la explicitamente com `CompanyPreference::remove('sefaz.a1_password', 3)` no Tinker. Referências ausentes de 4/10 também exigem tratamento individual após recuperar/substituir e verificar a nova versão, pois não há comprovante de migração de um arquivo inexistente.

Não fazer rollback de código para uma versão que espera senha/PFX local depois da limpeza. Preservar backups da chave mestra e do banco. Em necessidade de rollback antes da limpeza, pausar consumidores, conferir fontes preservadas e avaliar alterações remotas já confirmadas; uma alteração de API externa não é desfeita pelo rollback do banco.

## Ambiente, permissões e retomada

O destino fiscal é **Integração NF-e → Ambiente Ativo**, preferência `integranotas.ambiente` por empresa (`1` produção, `2` homologação), e o token correspondente. É independente de `APP_ENV`. Novos envios exigem ambiente explícito, token preenchido e confirmação do destino no modal. Nunca se tenta o outro ambiente.

Permissões novas: `digital_certificate.view` e `digital_certificate.update`. Conceder pelo editor e atribuir o papel ativo ao usuário da empresa: editar as permissões de um papel não o atribui automaticamente. As permissões explícitas são reconhecidas também quando o vínculo ainda está no modo antigo (`legacy`). A página admite essas permissões sem conceder edição do cadastro geral; o salvamento do cadastro continua seguindo a regra de `company.update`. Na ausência de permissão explícita, apenas o proprietário (`owner`) de um vínculo legado mantém o acesso de compatibilidade; vínculos gerenciados por papéis e o painel BPO exigem a permissão. Todas as decisões conferem vínculo ativo, empresa, papel e atribuição; não há bypass global. Atualizações/retomadas exigem senha de acesso e têm limitação de tentativas. MFA continua sendo a configuração de autenticação do painel; esta entrega não cadastra MFA obrigatório novo.

Estados: `pending`, `reconciliation_required`, `active`, `replaced`, `failed`, `pruned`.

- A versão anterior só é substituída após sucesso explícito (`HTTP 200`, `sucesso=true`, `codigo=200`). HTTP 200 com erro de negócio não ativa o A1.
- Estado de reconciliação é persistido **antes** da chamada. Timeout, resposta inválida ou falha de banco após aceite preservam material criptografado para retomada. Uma pendência impede outro upload concorrente.
- **Retomar atualização pendente** reenvia explicitamente a mesma identidade, empacotada em novo PFX em memória com senha aleatória descartável. Não presume rollback remoto nem sucesso pelo GET de validade. Verificar a situação remota antes de retomar se houve alteração manual pelo provedor.
- Token e ambiente precisam corresponder aos usados na preparação. Mudanças exigem restaurar a configuração original e conferir a pendência. Se o token tiver sido revogado, tratar com o administrador/provedor antes de liberar nova operação; não há descarte automático de operação remota incerta.
- Auditoria específica registra empresa, certificado, usuário, IP (web), evento e data. Fingerprints/metadados identificam a versão; nenhum payload, senha, PFX ou PEM privado é armazenado na auditoria.
- Alertas de vencimento em notificações do painel: faixas 60/30/15/7 dias e vencido, uma vez por faixa/versão, para proprietários/usuários autorizados. Scheduler: `certificates:alert-expiry` diariamente às 08h.

## Retenção e rotação de chaves

Material substituído/rejeitado pode ser removido após 30 dias, preservando metadados/auditoria. Não apaga pendências ou a versão ativa:

```bash
php artisan certificates:prune --days=30 --dry-run
php artisan certificates:prune --days=30
```

Para rotacionar a chave mestra: gerar uma nova chave, provisionar `DIGITAL_CERTIFICATE_ENCRYPTION_KEY_V2` **em todos os processos**, preservar a v1, definir `DIGITAL_CERTIFICATE_KEY_VERSION=v2`, atualizar cache/reiniciar e executar:

```bash
php artisan certificates:rotate-key --to=v2 --dry-run
php artisan certificates:rotate-key --to=v2
php artisan certificates:health
```

O comando reprotege somente as chaves individuais, sem regravar os objetos R2. Só retirar v1 após confirmar ausência de registros que a referenciam e definir uma estratégia para restauração de backups antigos. Manter cópias históricas das chaves de forma protegida. Versões futuras podem ser adicionadas ao keyring em `config/digital-certificates.php`.

## Achados e limites da correção

Corrigidos neste fluxo: busca local/public arbitrária, caminho editável, senha A1 persistida para novos usos, senha/token retornados pelo mount, cache genérico de segredos, exclusão prematura da versão ativa, ausência de validação de documento/cadeia/validade/chave, TLS desabilitado no transporte de certificados, PEM privado temporário, falta de controle de concorrência e ausência de trilha de troca.

O diagnóstico de produção mostrou `APP_ENV=local`, `APP_DEBUG=true` e PFX com modo `0664`: a correção efetiva do `.env`/processos é operacional, não feita no servidor por esta alteração. O transporte do SDK fiscal instalado **continua com TLS desabilitado nas outras operações fiscais que já o utilizavam**; esta entrega isola envio/consulta de certificados com cliente seguro e não modifica `vendor`. Isso requer correção específica nas demais integrações fiscais. Criptografar tokens em disco não corrige o transporte dessas outras operações.

Não há alegação de inviolabilidade: comprometimento do processo web/root, captura de memória, logging HTTP por ferramentas externas, backups históricos e controle dos segredos continuam requerendo proteção operacional. Não habilitar captura de bodies/headers dessas rotas em APM/proxy/Telescope. Bucket privado e configuração de FPM/proxy precisam de conferência real. A suíte usa certificados sintéticos e HTTP/storage falsos; não substitui homologação com SEFAZ e IntegraNotas.
