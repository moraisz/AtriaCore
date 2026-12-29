# Configuração

Todas as chaves que o Core lê do diretório `config/` de uma aplicação. A aplicação
passa o diretório a `Atria\System\App`, e cada arquivo retorna um array PHP.

| Arquivo | Obrigatório | O que faz |
| --- | --- | --- |
| [`container.php`](#configcontainerphp) | Sim | Registra os serviços da aplicação. |
| [`database.php`](#configdatabasephp) | Sim | Escolhe o banco de dados e os diretórios das migrations. |
| [`franken.php`](#configfrankenphp) | Só em HTTP | Define o modo worker e os Early Hints. |
| [`mercure.php`](#configmercurephp) | Sim | Configura o Mercure, que a chave `enabled` liga. |
| [`routes.php`](#configroutesphp) | Só em HTTP | Lista as classes que registram rotas. |
| [`view.php`](#configviewphp) | Sim | Define o diretório das views. |
| [`auth.php`](#configauthphp) | Não | A sua existência liga o módulo Auth, em HTTP e na CLI. |
| [`vite.php`](#configvitephp) | Não | A sua existência liga o módulo Vite. |
| [`commands.php`](#configcommandsphp) | Não | Adiciona comandos ao `atria`. O HTTP não o lê. |

Sem um arquivo obrigatório, a aplicação não inicia. O `atria` não lê `franken.php` nem
`routes.php`, então roda sem eles e não encontra os erros deles.

Nas tabelas abaixo:

- **Padrão** é o que o Core usa quando a chave está ausente. "Obrigatória" significa que não há padrão.
- **Recusados** lista os valores que interrompem o boot, a menos que o texto diga que eles falham depois.
- O Core ignora as chaves que não estão nesta página. A exceção são as opções da 1.x em
  `auth.php`, que ele recusa.

Os arquivos são lidos uma vez por boot. No modo worker, uma mudança só tem efeito quando os workers
são reiniciados.

## Variáveis de ambiente

O Core lê as chaves, nunca as variáveis: o arquivo da aplicação é que lê o ambiente,
normalmente com [`Atria\Helpers\Env`](02-runtime-lifecycle.md#variáveis-de-ambiente-na-configuração).
Os nomes nesta página são só os convencionais. Uma variável não tem efeito se o arquivo não a
ler, e o seu padrão é o que o arquivo dá.

Use `Env::int()` e `Env::bool()` para números e booleanos. `Env::get()` retorna uma string, que
as chaves inteiras de `auth.php` e `mercure.php` e a `enabled` de `mercure.php` recusam, e que
a `cookies.secure` de `auth.php` interpreta errado.

## `config/container.php`

Registra serviços no container. Em cada seção, a chave é o nome do serviço,
normalmente uma interface ou uma classe, e o valor é a classe a criar, ou um callable que recebe
o container e retorna o serviço. `null` cria a classe que está na chave.

| Chave | Tipo | Padrão | Efeito |
| --- | --- | --- | --- |
| `singletons` | `array<string, string\|callable>` | Obrigatória, pode ser vazia | Uma instância por toda a vida do container, que no modo worker atende muitos requests. |
| `bindings` | `array<string, string\|callable>` | Obrigatória, pode ser vazia | Uma instância nova a cada resolução. |
| `scoped` | `array<string, string\|callable>` | `[]` | Uma instância por request. |

- A falta de `singletons` ou `bindings` não interrompe o boot, mas o PHP emite warnings.
- Um serviço em mais de uma seção fica com o último registro, nesta ordem: `singletons`,
  `bindings`, `scoped`.

Recusados: uma chave que não é string, como em uma lista simples de classes; um valor que não é
string, callable nem `null`; e um serviço do Core, exceto os quatro que uma aplicação pode trocar
([Trocar serviços do Core](02-runtime-lifecycle.md#trocar-serviços-do-core)). Uma classe que
não existe ou não pode ser criada só falha quando o serviço é resolvido.

## `config/database.php`

| Chave | Tipo | Padrão | Efeito | Recusados |
| --- | --- | --- | --- | --- |
| `default` | `string` | Obrigatória | O driver: `pgsql`, `mysql`, `mariadb` ou `sqlite`. | Qualquer outro valor. |
| `connections` | `array<string, array>` | `[]` | As opções de cada driver, pelo nome do driver. Só a entrada indicada em `default` é lida. | Nada no boot. Sem a entrada, a primeira query falha. |
| `migrations_paths` | `list<string>` | Nenhum | Os diretórios das migrations. | Nada: itens que não são strings são ignorados. |
| `migrations_path` | `string` | Nenhum | Um único diretório, lido só quando `migrations_paths` está ausente ou não é um array. | Nada: um valor que não é string é ignorado. |

Variável convencional: `DB_CONNECTION` para `default`.

Só a CLI lê os diretórios das migrations. Ela pega os arquivos `.php` que estão diretamente dentro de
cada um, e um diretório que não existe conta como vazio. Quando `config/auth.php` existe, as
migrations do Auth são adicionadas. Dois arquivos com o mesmo nome em diretórios diferentes são um erro
dos comandos `migrate:*`.

Quando a aplicação registra o seu próprio `DatabaseConnection`, `connections` não é lida, mas
`default` continua obrigatória, porque escolhe o dialeto SQL.

### Opções de conexão

As opções são lidas quando a conexão abre, não no boot. Por isso, um erro aparece na
primeira query, como uma `QueryException`. A extensão PHP do driver também só é verificada quando a
conexão é criada.

`pgsql`, `mysql` e `mariadb`:

| Chave | Tipo | Padrão | Efeito | Recusados |
| --- | --- | --- | --- | --- |
| `host` | `string` | Obrigatória | O endereço do servidor. | Vazio. |
| `port` | `int` ou `string` | Obrigatória | A porta do servidor. | Vazio. |
| `database` | `string` | Obrigatória | O nome do banco de dados. | Vazio. |
| `username` | `string` | Obrigatória | O usuário. | Vazio. |
| `password` | `string` | Obrigatória | A senha. | Vazio: um usuário sem senha não consegue se conectar. |
| `charset` | `string` | `utf8mb4` | O charset da conexão. Só `mysql` e `mariadb` o leem, e um valor vazio dá o padrão. | Um que o servidor ou a extensão não conheça. |
| `pool_size` | `int` | `4` | O máximo de conexões que cada worker abre para [queries concorrentes](../enUS/modules/database.md#concurrent-queries). | Nada: abaixo de 1 conta como 1, e um valor que não é número dá o padrão. |
| `max_lifetime` | `int` | `0` | A idade, em segundos, a partir da qual uma conexão é fechada no fim de um request. `0` a mantém aberta. | Nada: um valor negativo ou que não é número conta como `0`. |

`sqlite`:

| Chave | Tipo | Padrão | Efeito | Recusados |
| --- | --- | --- | --- | --- |
| `database` | `string` | Obrigatória | O caminho do arquivo, ou `:memory:`. | Vazio, ou um arquivo que não pode ser aberto. |
| `max_lifetime` | `int` | `0` | O mesmo que acima. | Nada, como acima. |

O erro de uma opção ausente ou vazia, `Missing required database connection parameters`, não
diz qual é.

Variáveis convencionais: `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`,
`DB_CHARSET` e `DB_MAX_LIFETIME`.

## `config/franken.php`

| Chave | Tipo | Padrão | Efeito | Recusados |
| --- | --- | --- | --- | --- |
| `worker_mode` | `bool` | Obrigatória | Atende muitos requests com a mesma aplicação ([Modo worker](02-runtime-lifecycle.md#modo-worker-do-frankenphp)). | Nada: um valor que o `FILTER_VALIDATE_BOOL` não aceita como verdadeiro o desliga. |
| `max_requests` | `int` | Obrigatória no modo worker | Quantos requests um worker atende antes de encerrar. `0` significa sem limite. Não é lida fora do modo worker. | Nada: o valor é convertido em inteiro, então um texto que não é número vira `0`. |
| `early_hints` | `array` | `[]` | As opções dos [Early Hints](02-runtime-lifecycle.md#early-hints). | Um valor que não é array, como o booleano da 1.x. |
| `early_hints.enabled` | `bool` | `false` | Envia os hints. | Nada: é lida como `worker_mode`. |
| `early_hints.assets` | `array<string, string>` | `[]` | Os assets que todas as páginas carregam: caminho ou URL => `style`, `script`, `font` ou `module`. | Um caminho que não começa com `/`, `http://` ou `https://` ou que tem caracteres que uma URL precisa codificar, e qualquer outro tipo. Verificada mesmo com `enabled` desligada. |

- Sem `worker_mode`, ou sem `max_requests` no modo worker, a aplicação inicia com um warning do
  PHP, e a chave ausente conta como desligada ou como `0`.
- Não use um `max_requests` negativo: o worker encerra sem atender nenhum request.

Variáveis convencionais: `WORKER_MODE`, `MAX_REQUESTS` e `EARLY_HINTS` (para
`early_hints.enabled`).

## `config/mercure.php`

Todas as chaves são obrigatórias e precisam ter o tipo exato, mesmo com o Mercure desligado.

| Chave | Tipo | Efeito | Recusados |
| --- | --- | --- | --- |
| `enabled` | `bool` | Liga o [Mercure](../enUS/modules/mercure.md). Com ele desligado, usá-lo lança uma exceção. | Qualquer outro tipo. |
| `hub_url` | `string` | O endereço do hub para os navegadores, que pode ser só um caminho. O cookie de autorização tira dele o seu path e é `Secure` quando ele começa com `https`. Sem um esquema, o cookie é `Secure` quando o request é HTTPS. | Qualquer outro tipo. Vazio só falha quando o endereço é usado. |
| `subscribe_jwt_key` | `string` | A chave que assina os tokens dos assinantes. Precisa ser a mesma que o hub verifica. | Qualquer outro tipo. Com o Mercure ligado, uma chave com menos de 32 bytes ou que contém `CHANGE-ME`, em maiúsculas ou minúsculas. |
| `subscribe_jwt_ttl` | `int` | Por quanto tempo um token é válido, em segundos. | Qualquer outro tipo, e menos de 1. |
| `authorization_cookie_domain` | `string` | O `Domain` do cookie de autorização, sem os espaços ao redor. Vazio omite o atributo, então o navegador envia o cookie só ao host que o criou. | Qualquer outro tipo. |

A CLI não verifica o tamanho nem o conteúdo de `subscribe_jwt_key`, porque é o `atria key:generate`
que a cria.

Variáveis convencionais: `MERCURE_ENABLED`, `MERCURE_HUB_URL`, `MERCURE_SUBSCRIBER_JWT_KEY`,
`MERCURE_SUBSCRIBE_JWT_TTL` e `MERCURE_AUTHORIZATION_COOKIE_DOMAIN`.

## `config/routes.php`

Uma lista de nomes de classes, sem chaves. No boot, o Core chama o método estático
`register(Router $router)` de cada uma, definido por `Atria\Http\Contracts\Routes`. A primeira rota
que corresponde a um request vence, então a ordem da lista importa. A lista pode ser vazia.

Recusados: uma classe que não existe ou que não tem um método estático `register()`.

## `config/view.php`

| Chave | Tipo | Padrão | Efeito | Recusados |
| --- | --- | --- | --- | --- |
| `views` | `string` | Obrigatória | O diretório das [views](../enUS/modules/views.md). Uma view fora dele nunca é renderizada. | Qualquer outro tipo, e vazio. Um diretório que não existe só falha quando uma view é renderizada. |

## `config/auth.php`

Liga o [módulo Auth](../enUS/modules/auth.md). Todas as chaves têm um padrão, então o arquivo pode
retornar um array vazio.

| Chave | Tipo | Padrão | Efeito | Recusados |
| --- | --- | --- | --- | --- |
| `redirect_guest_to` | `string` | `/login` | Para onde o `AuthMiddleware` envia um visitante sem login. | Nada: qualquer outro tipo dá o padrão. |
| `redirect_authenticated_to` | `string` | `/` | Para onde o `GuestMiddleware` envia um usuário que tem um login. | Nada: qualquer outro tipo dá o padrão. |
| `cookies.login` | `string` | `login_token` | O nome do cookie que identifica o login. | Vazio. Qualquer outro tipo dá o padrão. |
| `cookies.secure` | `bool` | `true` | Envia o cookie só por HTTPS. | Nada: o valor é convertido como o PHP faz, então o texto `'false'` é verdadeiro. |
| `cookies.same_site` | `string` | `Lax` | O `SameSite` do cookie: `Lax`, `Strict` ou `None`, em maiúsculas ou minúsculas. | Qualquer outro texto. Qualquer outro tipo dá o padrão. |
| `login.idle_seconds` | `int` | `604800` (7 dias) | Quanto tempo um login dura sem uso, em segundos. | Menos de 600, ou mais que `login.max_seconds`. |
| `login.max_seconds` | `int` | `2592000` (30 dias) | Quanto tempo um login dura no máximo, em segundos. | Menos que `login.idle_seconds`. |
| `password.min_length` | `int` | `12` | O mínimo de caracteres de uma senha nova. | Menos de 1 ou mais de 72. |
| `attempts.per_email` | `int` | `5` | As falhas aceitas para o mesmo e-mail e IP dentro da janela. | Menos de 1. |
| `attempts.per_ip` | `int` | `50` | As falhas aceitas para o mesmo IP dentro da janela. | Menos de 1. |
| `attempts.window` | `int` | `900` (15 minutos) | A janela dos limites, em segundos. | Menos de 1. |

- As chaves de `login`, `password` e `attempts` também recusam qualquer valor que não seja um inteiro,
  inclusive `null` e um número em uma string.
- `cookies`, `login`, `password` e `attempts` precisam ser arrays.
- Para deixar `login.max_seconds` menor que 7 dias, defina também `login.idle_seconds`.
- As opções da 1.x são recusadas: `driver`, `secret`, `tables`, `access_ttl`, `refresh_ttl`,
  `cookies.access` e `cookies.refresh`
  ([Migração para a 2.0: segurança](../enUS/upgrading/2.0-security.md#1-replace-configauthphp)).

Variáveis convencionais: `AUTH_REDIRECT_GUEST_TO`, `AUTH_REDIRECT_AUTHENTICATED_TO`,
`AUTH_LOGIN_COOKIE`, `AUTH_COOKIE_SECURE` e `AUTH_COOKIE_SAME_SITE`.

## `config/vite.php`

Liga o [módulo Vite](../enUS/modules/vite.md). Quando o arquivo existe, todas as suas chaves são
obrigatórias.

| Chave | Tipo | Efeito | Recusados |
| --- | --- | --- | --- |
| `entry_path` | `list<string>` | As entradas que `viteTags()` imprime, como no manifesto. A lista pode ser vazia. | Qualquer outro tipo, e um item vazio. |
| `base_path` | `string` | O começo das URLs, escrito logo antes do caminho de cada arquivo: comece e termine com `/`. | Qualquer outro tipo, e vazio. |
| `build_dir` | `string` | O diretório do build, com o arquivo `hot` ou `.vite/manifest.json`. | Qualquer outro tipo, e vazio. Um manifesto ausente só falha quando as tags são impressas. |

## `config/commands.php`

Uma lista de nomes de classes, sem chaves, adicionadas aos comandos do Core
([CLI](../enUS/modules/cli.md)). Um comando com o nome de um comando do Core o substitui.

Recusados: uma classe que não existe ou que não estende `Atria\Cli\AbstractClasses\Command`. Nenhum
comando do `atria` roda até que isso seja corrigido.
