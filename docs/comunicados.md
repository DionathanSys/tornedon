# Comunicados e novidades

## Uso

No painel **management → Atualizações → Comunicados**, usuários com acesso de gestão
podem criar, editar, publicar e excluir comunicados. O cadastro começa como
rascunho. Informe título, resumo, detalhes com o editor visual, tipo e destinos.
Datas vazias significam início imediato e ausência de expiração.

Os detalhes aceitam negrito, itálico, sublinhado, texto riscado, subtítulos,
listas, citações e links. Emojis podem ser digitados ou colados em qualquer campo
de texto, inclusive título e resumo (por exemplo, ✨ 🚀 📋).
A formatação aparece tanto no histórico quanto na janela flutuante. Comunicados
antigos em texto simples continuam exibindo as quebras de linha e podem ser
editados com o novo editor.

Cada destino combina painel e classe da página, apresentada por um nome amigável.
Também é possível escolher todas as telas de um painel. As páginas de recursos
(listagem, criação, edição e detalhes) são destinos independentes. O catálogo de
telas é construído a partir dos recursos e páginas registrados no Filament;
as páginas independentes de carteira e fluxo de caixa do BPO também estão incluídas.
Renomear uma classe exige atualizar os destinos que apontavam para ela.

Um comunicado com vários destinos tem **uma única leitura por usuário**, em todos
os painéis, empresas e dispositivos. Textos diferentes para painéis diferentes
devem ser publicados como comunicados separados. Alterar o texto não reinicia as
leituras: mudanças relevantes devem gerar um novo comunicado.

Os avisos aparecem em uma janela flutuante sobre a página, inicialmente no canto
inferior direito. Arraste pelo cabeçalho para reposicioná-la (também funciona com
toque e com as teclas de direção quando o cabeçalho está focado). O botão de
recolher minimiza a janela sem marcar nada como lido. A janela não bloqueia o uso
da página; sua posição e minimização são mantidas durante a interação na tela,
mas são reiniciadas na próxima navegação/recarga.

Expandir detalhes não confirma leitura;
o botão **Marcar como lido** confirma explicitamente. **Novidades** abre o histórico
do painel, incluindo comunicados lidos e expirados, mas não rascunhos nem publicações
futuras. No BPO, selecione uma empresa para acessar o histórico pela navegação.

## Cache

Configure o store específico em produção:

```dotenv
ANNOUNCEMENTS_CACHE_STORE=redis
```

Sem essa variável, o recurso segue `CACHE_STORE` (o padrão do projeto é `database`).
O store Redis utiliza a conexão `cache` de `config/cache.php`. Depois de alterar
o ambiente, atualize o cache de configuração conforme o processo de deploy.

Os dados definitivos continuam nas tabelas `announcements`,
`announcement_targets` e `announcement_reads`. O Redis guarda, por 900 segundos:

- `announcements:catalog:{panel}`: conteúdo e destinos publicados daquele painel,
  incluindo agendados ainda não expirados. Uma consulta com JOIN preenche a chave.
- `announcements:reads:user:{id}`: lista dos IDs lidos pelo usuário. Um SELECT
  preenche a chave, somente quando há candidatos para a tela atual.

Listas vazias também são cacheadas. Tela, início e expiração são filtrados em memória
a cada leitura. Não existe chave por empresa, ordem ou URL de registro.

Com cache aquecido: uma leitura de catálogo e, se houver candidatos, uma leitura
dos IDs lidos; **nenhum SELECT nas tabelas deste recurso**. Com cache frio: até dois
SELECTs. Essa contagem não inclui autenticação, autorização, tenancy ou consultas
da própria página. O histórico é paginado e consulta o banco ao ser aberto.

Salvar/excluir um comunicado ou destino invalida os catálogos dos painéis após
o commit. Marcar como lido valida o destino e a publicação no banco, faz uma escrita
idempotente e invalida somente as leituras daquele usuário após o commit. A próxima
leitura reconstrói o cache. Não há polling próprio: navegação/recarga carrega novos
avisos. Uma tela já aberta em outro dispositivo atualiza na próxima navegação/recarga.

Não use atualizações SQL diretas para editar publicações sem invalidar os catálogos:
os observers são acionados pelas gravações via Eloquent utilizadas no management.

## Instalação e verificação

```sh
php artisan migrate
php artisan test tests/Feature/AnnouncementsTest.php
```
