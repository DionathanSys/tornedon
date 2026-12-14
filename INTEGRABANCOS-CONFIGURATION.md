# Integra Bancos — configuração da softhouse, emitentes e bancos

## Estrutura

- O catálogo de bancos continua no Resource **Bancos**, no Management.
- **Integra Bancos — Softhouse** guarda uma configuração OAuth por ambiente.
- **Emitentes Integra Bancos** vincula uma empresa local ao emitente remoto e guarda seu `x-api-key` criptografado.
- **Bancos integrados**, no Admin, utiliza o catálogo existente e `BankAccountConnection`. Há uma única conexão por empresa, banco e ambiente, com credenciais separadas para boleto e PIX.

O catálogo não é recriado nem duplicado. Não existe lista fixa de bancos para o cadastro de credenciais: a disponibilidade e os campos são definidos no cadastro do banco no Management, a partir da documentação sincronizada da Integra Bancos e dos ajustes manuais feitos pelo administrador.

Essa habilitação se refere ao cadastro de credenciais. As capacidades de emissão do adaptador continuam descritas em `config/integrabancos-contracts.php`; sincronizar um banco não implementa automaticamente novas operações de cobrança. Por exemplo, a emissão PIX do Banco do Brasil continua não habilitada nesse snapshot operacional.

## Preparação

Aplicar a migration:

```sh
php artisan migrate
```

A migration verifica previamente duplicidades em `bank_account_connections` por empresa/banco/ambiente. Caso existam, interrompe antes de criar as novas tabelas. É necessário revisar os vínculos e históricos para resolver as duplicidades; a migration não exclui registros.

O OAuth é coordenado por locks do cache. Em múltiplos servidores/workers, use um cache compartilhado com suporte a locks, como Redis ou o database compartilhado.

## Management — Super Admin ativo

### Catálogo de bancos e exigências de credenciais

Acesse **Configurações → Bancos**, o Resource já existente:

1. Execute **Sincronizar Integra Bancos** para consultar os schemas publicados em `/api/docs`.
2. A sincronização concilia pelo código bancário (por exemplo, `001` e `1`), mantendo o ID, código, nome local, situação e demais metadados de bancos existentes. Bancos ausentes são cadastrados com a integração inicialmente desabilitada.
3. Edite o banco desejado, como **Bradesco**.
4. Confira as listas **Credenciais de boleto** e **Credenciais de PIX**. Para cada campo, é possível definir nome na API, rótulo, orientação, tipo, obrigatoriedade, envio de arquivo em Base64, limites de tamanho, expressão regular e valores permitidos.
5. Marque **Habilitar integração para as empresas** e salve. O banco ativo passa a aparecer no Admin, sem alterar código PHP ou fazer novo deploy.

O formulário e o backend de envio no Admin exigem os campos conforme esse cadastro. Campos opcionais vazios não são enviados. Os schemas e as substituições manuais ficam em `banks.metadata.integrabancos`, não em um arquivo de configuração fixo. Não é necessária uma migration adicional para essas definições.

Alterar somente o nome, situação ou habilitação não converte os campos importados em definições manuais. Alterações nas listas de credenciais criam uma substituição manual da modalidade, preservada em novas sincronizações. A ação **Usar campos do provedor** remove essas substituições e restaura as últimas definições sincronizadas.

O resultado da sincronização informa novos bancos, atualizações e mudanças nos campos e na disponibilidade. **Ver contrato sincronizado** mostra os schemas, capacidades publicadas e caminhos alterados. Bancos ausentes em uma resposta posterior não são excluídos/desabilitados automaticamente; respostas inválidas ou códigos locais ambíguos interrompem a sincronização sem aplicar alterações parciais.

### 1. Configurar a softhouse

Acesse **Configurações → Integra Bancos — Softhouse**:

1. Cadastre o ambiente: homologação (`sandbox`) ou produção (`production`).
2. Informe Client ID, Client Secret, e-mail/senha OAuth e chave de criptografia de exatamente 32 bytes fornecidos para aquele ambiente.
3. Execute **Verificar autenticação**. A ação obtém ou reutiliza uma sessão válida; os tokens não são exibidos.

Os campos de credenciais ficam vazios na edição. Vazio preserva o valor existente. Alterar Client ID, Client Secret, usuário ou senha invalida o par de tokens anterior. A renovação utiliza apenas `grant_type=refresh_token` e `refresh_token`, conforme a documentação atual.

### 2. Cadastrar ou vincular o emitente

Acesse **Configurações → Emitentes Integra Bancos**:

1. Selecione a empresa e a integração/ambiente.
2. Confira os dados pré-preenchidos da empresa e complete os campos exigidos, incluindo bairro e código IBGE.
3. Salve o registro local.
4. Execute **Cadastrar no provedor** para enviar o cadastro à Integra Bancos.

O CPF/CNPJ é obtido da `Company`; não é um documento livre no formulário. O token retornado no campo `token` é armazenado como `x-api-key` do emitente.

Para emitentes já cadastrados no provedor, informe **Chave de emitente já existente**. Esse vínculo não cria outro emitente remoto. Depois execute **Atualizar no provedor / webhook** para atualizar os dados e a configuração do callback.

Salvar a edição altera os dados locais; a atualização remota é feita pela ação explícita. Empresa e integração de um emitente existente são imutáveis.

Timeout, resposta inválida, erro de servidor ou resultado ambíguo durante o cadastro deixa a situação **Conferir no provedor**. O sistema não repete a criação automaticamente: confira o emitente e vincule sua chave existente. Uma rejeição explícita permite corrigir e tentar novamente.

## Admin — empresa atual

Acesse **Financeiro → Bancos e Conciliação → Bancos integrados**. O usuário precisa da permissão `settings.manage`, seguindo o mecanismo de acesso da empresa.

1. Clique em **Integrar banco**.
2. Selecione o emitente/ambiente provisionado pelo Management.
3. Selecione o banco existente no catálogo e a conta financeira da empresa.
4. Configure os parâmetros operacionais de boleto e PIX, como conta, convênio, carteira e chave PIX, conforme o banco.
5. Salve e abra **Credenciais boleto** ou **Credenciais PIX**.
6. Preencha os campos exigidos pelo banco e envie os certificados/chaves quando solicitados.
7. Após a API aceitar o cadastro, homologue emissão e recebimento e ative a conexão.

Os formulários de autenticação usam as definições persistidas no cadastro do banco pelo Management. O uso no Admin não consulta o site de documentação nem depende da sua disponibilidade.

Os arquivos são convertidos para Base64 no backend. As credenciais são enviadas em payload AES-256-GCM usando a chave da softhouse. Senhas e certificados bancários não são persistidos no cadastro local: somente a situação e a data da tentativa por modalidade. Novos envios exigem preencher novamente o conjunto completo de campos. Arquivos utilizam o mecanismo temporário de uploads do Livewire.

**Aceitas** significa que a API aceitou o cadastro das credenciais, não que uma emissão bancária foi homologada. Rejeição e resultado incerto possuem situações distintas. A interface não apresenta credenciais locais como confirmadas antes da resposta da API.

## Operações e webhooks

As operações combinam o Bearer da integração da softhouse com o `x-api-key` do emitente da conexão. Boleto e PIX compartilham a sessão OAuth. O transporte preserva os builders/criptografia do SDK e usa HTTP com validação TLS em ambos os ambientes, sem modificar `vendor/`.

O callback por emitente é:

```text
POST /webhook/integrabancos/emitentes/{issuer}
```

Ele é configurado nas ações de cadastro/atualização do emitente. A URL pública é gerada a partir da configuração de URL da aplicação e precisa estar acessível à Integra Bancos. Valida `X-Webhook-Token`, documento, assinatura e timestamp. O evento `TESTE` funciona mesmo antes de cadastrar um banco. Eventos de cobrança são direcionados à conexão vinculada ao emitente e seguem o processamento durável existente. Identificações desconhecidas ou ambíguas são rejeitadas.

## Transição das conexões existentes

Conexões antigas sem emitente vinculado continuam usando suas credenciais anteriores. Não há agrupamento automático de segredos, alteração de histórico nem envio remoto durante a migration.

Para migrar uma conexão:

1. Configure a integração da softhouse no ambiente correto.
2. Vincule/cadastre o emitente da empresa.
3. No Resource existente **Conexões bancárias** do Management, selecione **Emitente Integra Bancos (novo fluxo)** na conexão correspondente.
4. Confirme que empresa e ambiente são os mesmos. O model rejeita vínculos incompatíveis.
5. Configure o callback por emitente pela ação de atualização no Management.

Após o vínculo, o transporte usa as credenciais centralizadas; os campos OAuth legados deixam de aparecer na edição dessa conexão. Os valores antigos não são apagados automaticamente. O emitente de uma conexão já vinculada não pode ser substituído.

## Referências

- https://app.integrabancos.com.br/docs
- https://app.integrabancos.com.br/api/docs
- `tests/Feature/Services/Financial/IntegraBancosProvisioningTest.php`

Os testes usam respostas HTTP simuladas e não substituem a homologação de uma conta bancária real.
