# Ciclo de vida do runtime

## Boot

Uma aplicação HTTP começa com `Atria\System\App` e o diretório de configuração da
aplicação:

```php
$app = new Atria\System\App(__DIR__ . '/../config');
$app->run();
```

`App::run()` cria um `Container` e um `Router` e depois pede ao `Config` que os configure.
O carregador de configuração lê os arquivos PHP que pertencem à aplicação para o container, o banco
de dados, o FrankenPHP, o Mercure, as rotas e as views. `config/auth.php` e `config/vite.php` são
opcionais: os módulos Auth e Vite só são registrados quando o arquivo deles existe.
[Configuração](05-configuration.md) lista todas as chaves de todos os arquivos.

O ponto de entrada da CLI segue o mesmo modelo de configuração. `bin/atria` cria um `App`
com o diretório `config/` do projeto atual e chama `App::handleCommand()`, que
configura o container para a CLI e entrega os argumentos a `Atria\Cli\CommandRunner`
(veja [CLI](../enUS/modules/cli.md)).

### Variáveis de ambiente na configuração

Os arquivos de configuração leem o ambiente com `Atria\Helpers\Env`:

```php
'worker_mode' => Env::bool('WORKER_MODE', true),
'max_requests' => Env::int('MAX_REQUESTS', 1000),
```

- `get()` retorna a variável como string, sem verificá-la.
- `int()` e `bool()` retornam um valor tipado. Um valor inválido interrompe o boot com um erro que
  diz o nome da variável e nunca mostra o valor.
- `bool()` aceita o que o `FILTER_VALIDATE_BOOL` do PHP aceita: `1`, `true`, `on` e `yes`, ou
  `0`, `false`, `off`, `no` e uma string vazia.
- Os três só retornam o padrão, que é `null` quando omitido, se a variável não está definida. Uma
  variável vazia está definida: `get()` retorna `''`, `bool()` retorna `false` e `int()` falha.

## Fluxo de um request HTTP

Para cada request, o runtime segue esta sequência:

1. Monta um `Atria\Http\Request` a partir das variáveis globais do PHP.
2. Compara o método e o caminho do request com as rotas registradas.
3. Responde 403 quando o request altera estado e vem de outro site
   (veja [CSRF](../enUS/modules/http.md#csrf)).
4. Envia os Early Hints, quando estão ligados e o request se qualifica.
5. Resolve os middleware da rota e o controller pelo container.
6. Executa os middleware em volta do callback da rota.
7. Envia o `Atria\Http\Response` resultante.
8. Encaminha qualquer exceção ao [handler de exceções](#handler-de-exceções). Com o
   padrão, `HttpExceptionHandler`, um 5xx é gravado com `error_log()` (classe, mensagem, arquivo,
   linha, trace sem os argumentos e causas) e o cliente recebe só uma mensagem
   genérica, mesmo depois de um formulário; um 4xx não vai para o log, e a sua mensagem é enviada, ou
   guardada na sessão quando um formulário é devolvido à sua página. O log tem a mensagem como ela
   é, então as exceções não podem conter dados pessoais nem segredos.
9. Fecha a sessão, se o request abriu uma, e libera o estado com escopo de request em um
   bloco `finally`.

## Handler de exceções

Uma aplicação controla as suas respostas de erro, como uma página 500 ou um aviso a um serviço
externo, com o seu próprio `Atria\Http\Contracts\ExceptionHandler`. Ele pode receber
`Atria\Http\HttpExceptionHandler`, o padrão, no construtor e delegar o que
não quer mudar:

```php
namespace App\Exceptions;

use Atria\Http\Contracts\ExceptionHandler;
use Atria\Http\Exceptions\HttpException;
use Atria\Http\HttpExceptionHandler;
use Atria\Http\Request;
use Atria\Http\Response;

final class AppExceptionHandler implements ExceptionHandler
{
    public function __construct(private readonly HttpExceptionHandler $default) {}

    public function handle(\Throwable $exception, ?Request $request): Response
    {
        // Logs a 5xx and builds the usual response
        $response = $this->default->handle($exception, $request);

        if ($exception instanceof HttpException || !$request?->acceptsHtml()) {
            return $response;
        }

        return new Response()->html('<h1>Something went wrong</h1>', $response->getStatusCode());
    }
}
```

Registre-o em `config/container.php`:

```php
'singletons' => [
    ExceptionHandler::class => AppExceptionHandler::class,
],
```

- Declare o parâmetro do construtor com o tipo `HttpExceptionHandler`. `ExceptionHandler` é o
  handler da própria aplicação, que precisaria de si mesmo para ser criado.
- `$request` é null quando o próprio request não pôde ser lido.
- Um handler da aplicação que não delega também decide o que vai para o log. O trace
  retornado por `getTraceAsString()` pode incluir argumentos de chamadas, como senhas e tokens:
  não o grave no log nem o envie a outro serviço. O handler padrão omite os argumentos.
- Se o handler lançar uma exceção ou não puder ser criado, o padrão responde à exceção original,
  e as duas exceções vão para o log, mesmo quando a original é um 4xx. Se o padrão também falhar,
  por exemplo porque não consegue guardar na sessão a mensagem de um formulário recusado, o cliente
  recebe um 500 genérico em JSON, e essa falha também vai para o log. O worker continua com o
  próximo request.
- Uma sessão que não pode ser salva no fim do request só vai para o log, porque a resposta
  já foi enviada.

## Sessões

A sessão do PHP só começa quando é usada. `Atria\Http\Session` a abre no primeiro `get()`,
`put()`, `pull()` ou `forget()`; a mensagem flash do handler de exceções passa por ela.
Os requests que nunca tocam na sessão não criam arquivo de sessão, não enviam
cookie e não obtêm o lock da sessão. Iniciar a sessão em todo request fazia cada
request sem cookie (APIs, health checks, primeiras visitas e todo request por HTTP puro
com `session.cookie_secure` ligado) gravar um arquivo novo, e o GC de sessões do PHP depois varria
o diretório cada vez maior: remover isso multiplicou a vazão por 4 a 12 nos benchmarks
do Atria.

As leituras nunca seguram o lock da sessão. `get()`, e `pull()` de uma chave ausente, retornam o
padrão sem criar uma sessão quando o visitante não envia cookie de sessão (com
`session.use_cookies` ligado, o padrão do PHP). Com um cookie, eles carregam a sessão com
`read_and_close`, que libera o lock na hora, então requests do mesmo usuário que só
leem rodam em paralelo em vez de esperar em fila uns pelos outros. `put()`, `forget()` e
`pull()` de uma chave existente abrem a sessão para escrita, releem os dados guardados e
seguram o lock até o fim do request.

Uma aplicação sem configurações próprias no `php.ini` tem sessões seguras: modo estrito e um
cookie `HttpOnly`, `SameSite=Lax` e, quando o request chega por HTTPS
(`Request::isSecure()`), `Secure`. `session.cookie_samesite = "Strict"` e
`session.cookie_secure = 1` no `php.ini` são respeitados; valores mais fracos, não. Isso inclui
`SameSite=None`, então uma aplicação exibida dentro de outro site não consegue usar a sessão ali.
Com `cookie_secure = 1`, os navegadores não mantêm a sessão por HTTP puro.

Com o handler `files` do PHP, um cookie de sessão cujo arquivo não existe mais é lido como uma
sessão vazia: não cria arquivo nem cookie novo. Com outros handlers, o modo estrito pode responder
a essa leitura com um cookie novo.

O código deve usar `Session` em vez de ler `$_SESSION` diretamente: depois de cada request,
`Session::close()` grava a sessão e esvazia `$_SESSION`, para que um worker nunca exponha
a sessão de um usuário ao próximo request.

Os parâmetros de rota usam placeholders com nome, como `/users/{id}`. O callback de uma rota pode ser
um callable ou um par `[ControllerClass::class, 'method']`. Os middleware são executados na
ordem declarada pela rota. O parâmetro opcional `earlyHints` muda os
[Early Hints](#early-hints) da rota.

Quando nenhuma rota corresponde, o router retorna uma resposta 404 em JSON para requests JSON. Para
os outros requests, ele renderiza `pages/errors/404` pelo `ViewManager`.

## Tempos de vida no container

`Atria\System\Container` resolve as dependências do construtor por reflection. Ele oferece
três tempos de vida:

| Registro | Comportamento |
| --- | --- |
| `bind()` | Cria uma instância nova a cada resolução. |
| `singleton()` | Cria uma instância para toda a vida do container da aplicação. |
| `scoped()` | Compartilha uma instância durante um request e depois a descarta. |

Use `scoped()` para o estado do request. O `ViewManager` usa esse tempo de vida porque guarda
o estado de dados, layout e seções enquanto renderiza. Use `singleton()` só para serviços que são
seguros de manter por toda a vida do worker.

### Trocar serviços do Core

A aplicação registra os seus próprios serviços em `config/container.php`. Para estes contratos
do Core, o registro dela vence o padrão, em HTTP e na CLI:

| Contrato | Registre em | Usado por |
| --- | --- | --- |
| `Atria\Http\Contracts\ExceptionHandler` | `singletons` | Respostas de erro ([Handler de exceções](#handler-de-exceções)). |
| `Atria\Modules\Auth\Contracts\PasswordHasher` | `singletons` | O módulo Auth. |
| `Atria\Database\Contracts\DatabaseConnection` | `singletons`, ou cada query abriria outra conexão | O query builder padrão, o schema builder e as migrations. |
| `Atria\Database\Contracts\QueryBuilder` | `bindings`, porque um builder guarda o estado de uma query | Models, o módulo Auth e as migrations. |

`config/database.php` continua obrigatório: o driver em `default` escolhe o dialeto SQL do
schema builder, e o do query builder quando a aplicação não registra nenhum.

Registrar qualquer outro serviço que o Core registra, como `Session`, `HttpClient` ou
`AuthManager`, interrompe o boot com um erro que diz o nome do serviço e lista os contratos.
A regra não depende do que está ativo: `AuthManager` também é recusado sem `config/auth.php`.
Já um `Output` é passado a `App::handleCommand()`.

Com o seu próprio `QueryBuilder`, uma aplicação não tem a query preparada que identifica o
login no PostgreSQL ([Queries concorrentes](../enUS/modules/database.md#concurrent-queries)). O módulo
Auth então executa essa query do jeito comum, com os mesmos resultados.

Dentro do Core, `Atria\System\CoreServices` guarda as duas listas. Um serviço que `App` ou `Config`
passe a registrar precisa ser adicionado ali, e o `ContainerPrecedenceTest` falha até que isso seja feito.

## Modo worker do FrankenPHP

Quando `config/franken.php` liga o `worker_mode`, o mesmo container da aplicação atende
vários requests. O `App` delega o loop de requests ao `WorkerRuntime`, que é interno e cuja
implementação de produção chama `frankenphp_handle_request()`.

Depois de cada request, inclusive quando há uma exceção, o container chama
`flushRequestScope()`:

- Todas as instâncias com escopo de request são removidas.
- Cada serviço singleton ou scoped já resolvido que implementa `Resettable` recebe uma
  chamada a `reset()`.
- A sessão é fechada, e `$_SESSION`, esvaziada.
- A coleta de ciclos do PHP roda antes do próximo request. O custo dela ficou dentro do ruído do
  benchmark, então ela permanece em todos os requests.

Todo serviço persistente que guarda dados do request precisa ser registrado como scoped ou
implementar `Atria\System\Contracts\Resettable`. Isso é necessário para evitar que estado e
memória vazem entre requests no modo worker.

## Early Hints

O Core pode enviar os assets que todas as páginas carregam em uma resposta `103 Early Hints`, para
que o navegador comece a baixá-los enquanto a aplicação ainda monta a página. Liste-os em
`config/franken.php`:

```php
'early_hints' => [
    'enabled' => Env::bool('EARLY_HINTS', false),
    'assets' => [
        '/assets/style.css' => 'style',
        '/assets/main.js' => 'module',
    ],
],
```

- `assets` associa um caminho, que começa com `/`, ou uma URL `http(s)` a `style`, `script`, `font`
  ou `module`. `module` é enviado como `modulepreload`, e as fontes incluem `crossorigin`. Um
  caminho ou tipo inválido interrompe o boot, mesmo com o recurso desligado.
- O caminho precisa ser o mesmo usado pela página, inclusive a query string. Caso contrário, o
  navegador baixa o asset duas vezes.
- O 103 é enviado depois que a rota é encontrada e antes dos middleware dela, então pode preceder um
  redirecionamento ou um erro. Um request sem rota não recebe hints.
- Só o recebem requests `GET` por HTTP/2 ou HTTP/3, de clientes cujo header `Accept` cita
  `text/html`.
- Funciona com e sem o modo worker. Fora do FrankenPHP, não faz nada.
- A resposta final mantém o seu status e os seus próprios headers `Link`, sem os hints.

Uma rota pode somar os seus próprios assets com o parâmetro `earlyHints` de `get()`, `post()`, `put()`
e `delete()`, ou desligar os hints com uma lista vazia:

```php
$router->get('/', [HomeController::class, 'index']);

$router->get('/reports', [ReportController::class, 'index'], earlyHints: [
    '/assets/chart.js' => 'module',
]);

$router->get('/feed', [FeedController::class, 'index'], earlyHints: []);
```

- Sem `earlyHints`, a rota envia só os assets de `config/franken.php`, os hints globais.
- Com uma lista, a rota envia os hints globais e os seus. Um asset presente nas duas listas é enviado
  uma vez, com o tipo informado na rota.
- A lista segue as regras acima: um caminho ou tipo inválido interrompe o boot, e nada é
  enviado com o recurso desligado ou quando o request não é um `GET`.

O FrankenPHP descarta, junto com o 103, os headers que o Caddyfile definiu antes de o PHP rodar:
eles faltam na resposta final. Defina-os com o prefixo `>`, que os aplica
quando a resposta final é escrita:

```caddyfile
header >Strict-Transport-Security "max-age=31536000"
```

Os headers `Server` e `Alt-Svc` (que anuncia o HTTP/3) do próprio Caddy se perdem da mesma forma. A
aplicação Atria os repõe com o snippet `keep_server_headers` do seu
`docker/caddy/common.caddy`.

Ao migrar para a 2.0:

- `early_hints` não é mais um booleano: use o array acima. O formato antigo interrompe o boot.
- `Request::startEarlyHints()` e o parâmetro `earlyHints` de
  `Request::createFromGlobals()` foram removidos, junto com os seus caminhos fixos de assets.
- `WorkerRuntime` agora é interno ao Core: uma aplicação não o implementa mais nem passa
  um ao `App`.

## Threads e concorrência

O FrankenPHP executa cada request em uma thread do PHP, do início ao fim; uma thread de worker só
pega o próximo request depois que o handler retorna. A vazão entre requests, portanto,
depende do número de threads, não de Fibers. Os Caddyfiles do Atria leem as configurações
de threads do ambiente (`FRANKENPHP_NUM_THREADS`, `FRANKENPHP_WORKERS`,
`FRANKENPHP_MAX_THREADS`, `FRANKENPHP_MAX_WAIT_TIME`; `0` mantém o dimensionamento automático
do FrankenPHP, de duas threads por CPU). Requests que esperam I/O escalam com mais threads de worker
do que CPUs; requests limitados por CPU, não. Cada thread de worker mantém as suas próprias conexões
com o banco de dados, então dimensione `FRANKENPHP_WORKERS` de acordo com o `max_connections` do banco.

Dentro de um request, operações de I/O independentes podem se sobrepor com `Atria\Async`:

```php
use Atria\Async\Task;

[$user, $orders] = Task::concurrently(
    fn() => User::findById($id),
    fn() => Order::forUser($id),
);
```

`Atria\Async\EventLoop` é um pequeno loop de Fibers sobre `stream_select()`, sem nenhuma
dependência externa. Há um loop por thread do PHP, registrado no container como um
singleton `Resettable`: depois de cada request, inclusive os que falham, os callbacks pendentes,
timers, observadores de streams e tarefas suspensas são descartados. O código fora de `Task::run()`
bloqueia enquanto espera, exatamente como código síncrono, então o loop é invisível até que um request
opte por `Task::concurrently()` ou `Task::run()`. Só I/O não bloqueante se sobrepõe: os drivers
PostgreSQL e MySQL suspendem a tarefa enquanto esperam o servidor, já o SQLite executa as tarefas uma
após a outra. [Async](../enUS/modules/async.md) explica o loop, as tarefas e as suas falhas.

## Testar o ciclo de vida

O Core testa o comportamento dos workers sem exigir o FrankenPHP. Os seus testes de feature fornecem
um `WorkerRuntime` falso, definem as variáveis globais do request e invocam o handler repetidas vezes.
Siga esse padrão ao adicionar um comportamento que difere entre um único request e um worker
persistente.
