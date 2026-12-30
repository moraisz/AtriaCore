# Async

`Atria\Async` sobrepõe operações de I/O independentes dentro de um request. Ele não executa código
PHP em paralelo: as tarefas dividem uma única thread do PHP e se revezam enquanto esperam. Como os
requests são distribuídos entre as threads está em
[Threads e concorrência](../02-runtime-lifecycle.md#threads-e-concorrência).

As aplicações usam `Task` e o `Future` que ela retorna. `EventLoop` e `Suspension` são
`@internal`: só o cliente HTTP e os drivers de banco de dados os usam.

## Executar tarefas juntas

`Task::concurrently()` inicia cada closure como uma tarefa, espera todas e retorna os seus
resultados. Os resultados mantêm as chaves dos argumentos, então argumentos nomeados dão resultados
nomeados:

```php
use Atria\Async\Task;

$page = Task::concurrently(
    weather: fn() => $http->get('https://api.example.com/weather')->json(),
    orders: fn() => Order::forUser($id),
);

// $page['weather'], $page['orders']
```

Uma tarefa também pode chamar `Task::concurrently()`: só essa tarefa espera as internas.

## Executar uma tarefa

`Task::run()` retorna um `Future` na hora. `await()` espera a tarefa e retorna o seu valor,
e pode ser chamado de novo; `isComplete()` diz se a tarefa já terminou, sem esperar:

```php
$weather = Task::run(fn() => $http->get('https://api.example.com/weather')->json());

$orders = Order::forUser($id);

$forecast = $weather->await();
```

A tarefa não começa dentro de `Task::run()`. Ela só começa, e só avança, enquanto algo
executa o event loop: um `await()`, um `Task::concurrently()` ou uma query do PostgreSQL que espera
o servidor. No exemplo, o request HTTP só se sobrepõe à query no PostgreSQL. Para
sobrepor o trabalho em qualquer driver, coloque os dois lados em `Task::concurrently()`.

Sempre espere a tarefa com `await()`. Ela não é um job em segundo plano: o que não terminou quando o
request acaba é descartado, e uma tarefa que ninguém esperou pode nunca ter começado.

## Quando uma tarefa falha

Uma tarefa que lança uma exceção não afeta as outras, e nada cancela uma tarefa no meio.

- `Task::concurrently()` espera até que todas as tarefas terminem, e só então lança a exceção. Com
  mais de uma falha, lança a primeira na ordem dos argumentos, não no tempo. As outras
  exceções e todos os resultados se perdem.
- `await()` lança a exceção da sua tarefa toda vez que é chamado.
- A exceção de uma tarefa que ninguém espera se perde: ela não é lançada nem vai para o log.

O que as outras tarefas fizeram, como gravar no banco de dados, continua feito. Para manter os
resultados das tarefas que funcionaram, trate a falha dentro da tarefa:

```php
use Atria\Http\Client\Exceptions\HttpClientException;

[$weather, $orders] = Task::concurrently(
    function () use ($http): mixed {
        try {
            return $http->get('https://api.example.com/weather')->json();
        } catch (HttpClientException) {
            return null;
        }
    },
    fn() => Order::forUser($id),
);
```

## O que se sobrepõe

Uma tarefa só cede a vez às outras quando espera em uma destas operações:

| Operação | Dentro de uma tarefa |
| --- | --- |
| [Cliente HTTP](http.md#cliente-http) | Suspende a tarefa até a resposta chegar. |
| PostgreSQL | Suspende a tarefa ao conectar e ao executar queries. |
| MySQL e MariaDB | Suspende a tarefa ao executar queries; conectar bloqueia a thread. |
| SQLite | Bloqueia a thread. |
| Qualquer outra coisa, como `sleep()`, arquivos, `curl_exec()` ou um cálculo longo | Bloqueia a thread, e todas as tarefas com ela. |

As tarefas que usam o mesmo banco de dados também dividem o pool de conexões dele e têm regras para
transações: veja [Queries concorrentes](database.md#queries-concorrentes).

As tarefas dividem a memória e o container, então recebem a mesma instância de um serviço
`singleton()` ou `scoped()`. Não deixe duas tarefas mudarem o estado do mesmo objeto: a ordem em
que elas fazem isso depende de qual resposta chega primeiro.

## O event loop

O `EventLoop` executa cada tarefa em uma Fiber. Há um loop por thread do PHP, e cada iteração
(`tick()`):

1. Executa os callbacks adiados para esta iteração, que iniciam tarefas novas e retomam aquelas cuja
   espera acabou.
2. Espera os streams observados com `stream_select()`, no máximo até o próximo timer, e executa
   os callbacks dos que estão prontos.
3. Executa os timers que já venceram.

O código que precisa esperar pede ao loop uma `Suspension` e chama `suspend()`:

- Em uma Fiber criada pelo loop, ele suspende essa Fiber. `resume()` ou `throw()` na
  `Suspension` a agenda para continuar na próxima iteração.
- Em qualquer outro lugar, inclusive em uma Fiber criada por outro código, ele executa o loop até o
  valor chegar. Quem chama fica bloqueado, como em código síncrono.

Dois erros lançam uma `LogicException` em vez de bloquear para sempre: bloquear dentro de um callback
do loop, e esperar fora de uma tarefa por algo que nenhum callback, timer ou stream pode retomar.

Um driver sem um stream para observar faz verificações com um timer curto: o cliente HTTP e o MySQL
verificam as suas operações pendentes a cada milissegundo enquanto uma tarefa espera por elas.

Depois de cada request, inclusive os que falham, `reset()` descarta os callbacks, timers e
observadores que restaram. As tarefas ainda suspensas são destruídas, o que executa os seus blocos
`finally`.
