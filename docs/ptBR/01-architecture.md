# Arquitetura

## Limites dos pacotes

O Atria é dividido em dois pacotes do Composer:

- **Atria Core** (`moraisz/atria-core`) é a biblioteca reutilizável de runtime. O seu
  namespace PHP público é `Atria\`, e o código fica em `src/`.
- **Atria** (`moraisz/atria`) é a aplicação de referência e o projeto de integração.
  O código da aplicação usa o namespace `App\`.

O código do Core nunca pode importar classes de `App\` nem depender de arquivos da aplicação. Uma
funcionalidade só pertence ao Core quando é reutilizável, tem uma API clara e pode ser testada sem
comportamento específico de uma aplicação. A montagem da aplicação, as rotas de exemplo, a
configuração do Docker e as receitas para usuários pertencem ao Atria.

## Organização do repositório

```text
AtriaCore/
├── bin/          Composer CLI entry point
├── docs/         Contributor documentation (enUS/, ptBR/) and its images (assets/)
├── resources/    Package resources and stubs
├── src/          Atria\ runtime source code
└── tests/        Pest unit and feature tests
```

Os principais namespaces de `src/` são:

| Namespace | Responsabilidade |
| --- | --- |
| `Atria\System` | Boot da aplicação, configuração, container de serviços e runtime dos workers. |
| `Atria\Http` | Requests, responses, sessões, rotas, controllers, middleware, verificação de CSRF, tratamento de exceções e o cliente HTTP de saída (`Atria\Http\Client`). |
| `Atria\Cli` | A linha de comando `atria`: comandos, leitura de argumentos, saída com estilo, perguntas ao usuário e tratamento do Ctrl+C. |
| `Atria\Async` | Event loop de Fibers, `Task::run()` e `Task::concurrently()` para I/O dentro de um request. |
| `Atria\Database` | Contratos de banco de dados, drivers PostgreSQL/MySQL (com pool, não bloqueantes) e SQLite sobre as extensões nativas, models, query builders, schema builder e migrations. |
| `Atria\Modules` | Serviços opcionais do framework, como Auth, Mercure, View e Vite. |
| `Atria\Helpers` | Pequenos utilitários compartilhados. |

Dentro de um subsistema, `Contracts` contém interfaces. As públicas são os contratos que
uma aplicação pode implementar ([Pontos de extensão](#pontos-de-extensão)). As outras, como
`ConnectionLink` e `WorkerRuntime`, têm `@internal`, e só o framework as implementa.
`AbstractClasses` contém somente as classes base que as aplicações estendem: `Controller` e `Middleware` em `Atria\Http`,
`Model` e `Migration` em `Atria\Database`, e `Command` em `Atria\Cli`. Uma classe abstrata
que só o framework estende fica ao lado das suas subclasses, como `PooledConnection` em
`Atria\Database\Connections` e `SqlQueryBuilder` em `Atria\Database\QueryBuilders`. Mantenha
essa distinção ao adicionar novas APIs.

## Herança e API interna

Toda classe concreta de `src/` é `final`. As aplicações estendem o framework herdando
de uma classe base de `AbstractClasses` ou implementando um contrato público. As exceções são
`Atria\Http\Exceptions\HttpException` e
`Atria\Modules\Auth\Exceptions\AuthenticationException`, que existem para ser especializadas. Uma
classe pode ser aberta depois sem quebrar ninguém, mas fechar uma é uma mudança incompatível.

O que é acessível mas não é API pública tem `@internal` e uma linha que diz quem o usa,
na classe ou no método. Pode mudar em qualquer versão. Em uma classe base, os métodos
públicos que só o framework chama, como `Controller::setRequest()`, também são `final`.

`tests/Unit/Atria/Architecture/FinalClassesTest.php` falha quando uma classe concreta de
`src/` não é `final`, exceto as duas acima.

## Direção das dependências

O runtime é montado de fora para dentro:

```text
Application config
        |
        v
System\App -> System\Config -> System\Container
        |                         |
        v                         v
HTTP router ----------------> Modules and database services
```

`App` cria o `Container`, o `Router` e o `Config`. O `Config` lê os arquivos de configuração
que pertencem à aplicação e registra os serviços do framework. O router resolve controllers e
middleware pelo container no momento do dispatch.

Os módulos do framework podem depender de abstrações de nível mais baixo de System, HTTP ou
Database. A camada System não pode depender de uma aplicação. Evite dependências circulares
entre módulos; em vez disso, injete um contrato ou um serviço com um propósito específico.

## Pontos de extensão

As aplicações estendem o Core herdando de uma classe base, trocando a implementação de um contrato e
por meio da configuração.

| Classe base | Estenda para escrever |
| --- | --- |
| `Atria\Http\AbstractClasses\Controller` | Os controllers das rotas. |
| `Atria\Http\AbstractClasses\Middleware` | Código que roda em volta de uma rota. |
| `Atria\Database\AbstractClasses\Model` | Classes que consultam o banco de dados. |
| `Atria\Database\AbstractClasses\Migration` | Migrations. |
| `Atria\Cli\AbstractClasses\Command` | Comandos do `atria`, listados em `config/commands.php`. |

Só estes quatro serviços do Core podem ser trocados, registrando uma implementação do
contrato em `config/container.php`
([Trocar serviços do Core](02-runtime-lifecycle.md#trocar-serviços-do-core)):

| Contrato | Implemente para mudar |
| --- | --- |
| `Atria\Http\Contracts\ExceptionHandler` | As respostas de erro e o que vai para o log. |
| `Atria\Modules\Auth\Contracts\PasswordHasher` | Como é gerado o hash das senhas. |
| `Atria\Database\Contracts\DatabaseConnection` | Como o SQL chega ao banco de dados. |
| `Atria\Database\Contracts\QueryBuilder` | Como models, Auth e migrations montam as queries. |

As aplicações também:

- Registram os seus próprios bindings, singletons e serviços com escopo de request em
  `config/container.php`.
- Registram as classes de rotas em `config/routes.php`.
- Dependem dos contratos de banco de dados, como `DatabaseConnection` e `QueryBuilder`, em vez
  de um driver concreto, quando a abstração é suficiente.
- Implementam `Atria\System\Contracts\Resettable` em serviços de vida longa que guardam
  estado específico de um request.

Quando um novo ponto de extensão for necessário, defina o contrato no Core, cubra-o com testes
e demonstre o seu uso no Atria. Não adicione ao runtime reutilizável uma API de conveniência
específica de uma aplicação.

## Mudanças na API pública

Mudanças em classes de `src/` podem afetar as aplicações que usam o Core. Antes de mudar um
construtor público, um método, uma chave de configuração ou um namespace, identifique todos os
consumidores no Core, no Atria, nos testes e na documentação. Prefira mudanças aditivas quando
possível. Mudanças incompatíveis exigem um guia de migração explícito e uma versão de release
apropriada.
