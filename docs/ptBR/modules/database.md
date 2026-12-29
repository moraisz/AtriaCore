# Banco de dados e migrations

`Atria\Database` contém os contratos de banco de dados, as abstrações do query builder, o schema
builder, os models e o migrator. O registro `Drivers` associa cada nome de driver a uma
conexão, um query builder e uma gramática de schema:

| Driver | Conexão | Extensão PHP |
| --- | --- | --- |
| `pgsql` | `PgSqlConnection` (não bloqueante, com pool) | `pgsql` |
| `mysql`, `mariadb` | `MySqlConnection` (queries não bloqueantes, com pool) | `mysqli` |
| `sqlite` | `SqliteConnection` (um arquivo ou um banco em memória; liga as chaves estrangeiras) | `sqlite3` (já vem nas imagens do PHP) |

O conjunto de drivers é fechado. As aplicações usam `DatabaseConnection`, `QueryBuilder`, `Schema`,
`Model` e `Migration`; as classes por trás deles, como as conexões da tabela,
`SqlQueryBuilder` e `SchemaGrammar`, são `@internal` e podem mudar em qualquer versão. Uma
aplicação ainda pode registrar os seus próprios `DatabaseConnection` ou `QueryBuilder`, escritos
sobre o contrato ([Trocar serviços do Core](../02-runtime-lifecycle.md#trocar-serviços-do-core)).

O Atria Core não usa PDO. Cada driver fala com o seu banco de dados pela extensão nativa do
PHP e falha ao ser construído, com uma mensagem clara, quando a extensão não está instalada.

As diferenças de dialeto ficam dentro dos drivers. O MySQL não tem `RETURNING`: um insert de uma
única linha é relido por `lastInsertId()` e supõe uma chave primária `id`, um insert de
várias linhas não retorna nenhuma, e um `returning()` explícito lança uma exceção. O MySQL também
precisa do nome da tabela em `dropIndex()`. `affected()` retorna as linhas encontradas em todos os
drivers, e `transaction()` faz commit, faz rollback em qualquer exceção ou entra em uma transação já
aberta. Os valores são enviados com o seu tipo do PHP, então `false`, `null` e inteiros chegam ao
banco como booleanos, NULL e inteiros.

Só os valores são enviados à parte do SQL. Os nomes de tabelas e colunas entram nele sem escape e
não são validados, porque expressões como `COUNT(*) AS total` são legítimas, então eles nunca podem
vir de dados do usuário. Para ordenar por uma coluna escolhida na URL, associe o valor do request
a uma lista fixa de colunas:

```php
$columns = ['name' => 'name', 'date' => 'created_at'];
$query->orderBy($columns[$sort] ?? 'name', $direction);
```

`orderBy()` aceita só `ASC` e `DESC`, em maiúsculas ou minúsculas, e `join()` e `leftJoin()`
aceitam só `=`, `!=`, `<>`, `<`, `>`, `<=` e `>=`. Qualquer outra coisa, inclusive `LIKE` em um
join e `DESC NULLS LAST` como direção, lança uma `InvalidArgumentException`.

As migrations descrevem tabelas com `$this->schema` em vez do SQL de um dialeto:

```php
$this->schema->create('posts', static function (Blueprint $table): void {
    $table->id();
    $table->foreignId('user_id')->references('users')->cascadeOnDelete();
    $table->string('title', 120);
    $table->boolean('published')->default(false);
    $table->timestamps();
    $table->index(['user_id']);
});
```

As colunas são `NOT NULL`, a menos que usem `nullable()`. `$this->queryBuilder->createTable()` ainda
aceita definições de colunas em SQL puro, para o que é específico de um dialeto.

Uma migration pode verificar o banco de dados antes que o comando mude qualquer coisa. O `checkUp()`
de todas as migrations pendentes roda antes do primeiro `up()`, e o `checkDown()` de todas as
migrations a reverter, antes do primeiro `down()`; uma exceção interrompe o comando.
`$this->schema->columns('posts')` lista as colunas de uma tabela, ou nada quando ela não existe.

`config/database.php` escolhe o driver, as opções de conexão e os diretórios das
migrations ([Configuração](../05-configuration.md#configdatabasephp)). Para as migrations pela CLI,
`Config` registra o `Migrator` e adiciona as migrations do módulo Auth quando a aplicação tem um `config/auth.php`.

A conexão é um singleton que continua aberto entre os requests do worker e é `Resettable`:
depois de cada request, inclusive os que falham, ela faz rollback de qualquer transação deixada
aberta e fecha as conexões mais velhas que `max_lifetime`, quando ele está definido. Um comando SQL executado fora de uma transação é repetido uma vez em uma conexão nova quando o servidor
derrubou a antiga; dentro de uma transação, o erro é relançado.

`DatabaseConnection::execute()` retorna um `Atria\Database\Result` com `rows` e
`affectedRows`. Todos os drivers lançam `Atria\Database\Exceptions\QueryException`, uma
`RuntimeException` cujo `sqlState()` guarda o SQLSTATE da falha (a classe `08` significa que
a conexão falhou) e cujo `isUniqueViolation()` reconhece um valor único repetido.
As mensagens do PostgreSQL omitem DETAIL e CONTEXT, que citam os valores da linha. A mensagem
principal de um banco ainda pode citar um, como em `Duplicate entry 'ana@example.com'` do MySQL,
e uma exceção que vira um 500 vai para o log: capture as violações de unicidade em dados pessoais.
Os resultados mantêm os tipos do PHP: inteiros, floats, booleanos (PostgreSQL)
e NULL voltam como tais, enquanto os valores `numeric`/`DECIMAL` continuam strings para manter a
precisão. As queries sempre usam placeholders `?`.

## Queries concorrentes

As conexões do PostgreSQL e do MySQL estendem `PooledConnection`. Fora de `Task::concurrently()`,
elas se comportam como uma única conexão persistente. Dentro de `Task::concurrently()`, cada tarefa
pega emprestada a sua própria conexão de um pool por worker, com até `pool_size` conexões, abertas
sob demanda e mantidas entre requests, então queries independentes rodam ao mesmo tempo
([Async](async.md) explica as tarefas e o que acontece quando uma falha):

```php
use Atria\Async\Task;

[$orders, $stats] = Task::concurrently(
    fn() => Order::forUser($id),
    fn() => Stats::forUser($id),
);
```

Uma transação prende a sua conexão à tarefa, ou ao fluxo principal, que a abriu, e
`lastInsertId()` lê a conexão que executou o último comando SQL de quem o chama. Iniciar
queries concorrentes enquanto o fluxo principal tem uma transação aberta lança uma `LogicException`,
porque as outras conexões não veriam as mudanças ainda sem commit. Depois de cada request, o
pool faz rollback de uma transação esquecida e fecha as conexões que ficaram no meio de uma query.

Dimensione o banco de dados para o pior caso: `worker threads x pool_size` conexões.

- O PostgreSQL (`ext-pgsql`) conecta e executa queries sem bloquear a thread. As queries passam
  por `pg_send_query_params` com statements sem nome, o que também funciona atrás do
  PgBouncer em modo transaction. `?` é reescrito como `$1..$n` fora de literais,
  identificadores e comentários; `??` é um `?` literal, por exemplo para o operador `?` do jsonb.
  A única exceção é a query que identifica o login de cada request: o servidor
  a mantém preparada em cada conexão, porque planejá-la custa várias vezes mais do que
  executá-la. Atrás do PgBouncer em modo transaction, isso usa o suporte dele a prepared
  statements (`max_prepared_statements`). Quando o servidor não encontra a query preparada
  (sem esse suporte, ou depois de `DISCARD ALL`) ou uma migration mudou as colunas dela, o
  request a repete do jeito comum, e a conexão deixa de prepará-la até ser
  aberta de novo. Não há nada para configurar; o log do PostgreSQL mostra um erro na primeira
  vez em cada conexão.
- O MySQL (`ext-mysqli`) usa prepared statements nativos fora das tarefas de `Task::run()`. Dentro de
  uma tarefa, o mysqli só aceita queries assíncronas em texto puro, então os valores entram no SQL
  com escape de `real_escape_string()`, no charset da conexão, e um timer de 1 ms verifica
  as conexões pendentes com `mysqli::poll()`. No mysqli, conectar é bloqueante; o
  pool mantém as conexões abertas entre requests para pagar esse custo uma vez só.
- O SQLite (`ext-sqlite3`) trabalha com um arquivo local, sem API assíncrona: as tarefas dentro de
  `Task::concurrently()` executam as suas queries uma após a outra. As escritas com `RETURNING` rodam
  dentro de um savepoint, porque sem ele a ext-sqlite3 as aplicaria duas vezes. Só uma conexão
  escreve por vez: as outras esperam até 5 segundos e depois falham com uma `QueryException`.

## Migração para a 2.0

- O PDO saiu. Instale a extensão `pgsql`, `mysqli` ou `sqlite3` em vez da
  `pdo_*`. A entrada `options` da conexão (atributos do PDO) não existe mais.
- `DatabaseConnection::execute()` retorna `Result` em vez de `PDOStatement|bool`: leia
  `->rows` e `->affectedRows` em vez de chamar `fetchAll()` ou `rowCount()`.
- Os erros do banco de dados são `QueryException` (uma `RuntimeException`) em vez de `PDOException`;
  atualize os blocos `catch` e leia o SQLSTATE com `sqlState()`.
- `getConnection()` não retorna mais `PDO`: PostgreSQL e MySQL retornam o
  `ConnectionLink` da transação aberta por quem o chama (ou null), e o SQLite, o seu objeto `SQLite3`.
- `PdoConnection` foi removida, e as aplicações não podem mais estender as conexões, os query
  builders e as gramáticas de schema do Core. Uma conexão própria implementa
  `DatabaseConnection`, e um query builder próprio implementa `QueryBuilder`
  ([todas as classes fechadas](../../enUS/upgrading/2.0-classes.md#2-stop-extending-closed-classes)).
- `Migrator::run()` e `rollback()` retornam as migrations que processaram em vez de imprimi-las.
- A sessão do PHP só começa quando é usada: o código que lê `$_SESSION` diretamente precisa passar por
  `Atria\Http\Session` ([Sessões](../02-runtime-lifecycle.md#sessões)).

Para quem migra da camada que só tinha PostgreSQL: `DatabaseConnection` ganhou `inTransaction()`
e `lastInsertId()`, `QueryBuilder` ganhou `affected()` e `transaction()`, e o
`Migrator` agora recebe um `Schema` como segundo argumento do construtor. As migrations que
já rodaram não são afetadas.

## Adicionar um driver

Um driver novo é adicionado no próprio Core. Ele precisa de uma conexão (uma `PooledConnection` com o
seu `ConnectionLink`, quando o banco aceita queries assíncronas), um `SqlQueryBuilder` e uma
`SchemaGrammar`, uma entrada em `Drivers` e um lugar no dataset `drivers` de
`tests/Integration/Database/DriverTest.php` (e no `ConcurrencyTest`, quando tem pool).
