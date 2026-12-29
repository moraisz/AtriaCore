# Decisões

Por que o Core é como é: para cada escolha, o que foi decidido, os motivos e o que foi
rejeitado. Como cada parte funciona está no guia indicado no fim da sua seção.

As medições vêm do trabalho em cada decisão, e os benchmarks não estão neste repositório.
Leia-as como comparações entre duas opções, não como o que uma aplicação vai
alcançar.

## O Vite é opcional

**Decisão.** O front end padrão não tem etapa de build: templates PHP, CSS puro e módulos ES
nativos. O Vite é um módulo do Core que só fica ativo quando a aplicação tem um
`config/vite.php`.

**Por quê.** O Vite era exigido até para iniciar uma aplicação. Abrimos mão, por padrão, do
bundling e do hot module replacement, em troca de uma aplicação que roda sem Node
e sem nenhum build.

**Rejeitado.**

- Remover o Vite do Core, ou movê-lo para outro pacote. Ele continua como um módulo
  opcional.
- Renderizar a página sem as tags quando o Vite não está configurado. Em vez disso, `viteTags()`
  lança uma exceção, porque a página ficaria sem CSS ou JS.

Guias: [Views](../enUS/modules/views.md) e [Vite](../enUS/modules/vite.md).

## Sem imagem base

**Decisão.** O Core não publica nenhuma imagem de container. A aplicação parte da imagem oficial
do FrankenPHP, no seu próprio `Dockerfile`, e só recompila o servidor quando usa outros
módulos Caddy.

**Por quê.** Uma imagem base só se justificava para distribuir as extensões Go do Core, que
foram removidas. Sem elas, seria mais uma imagem para publicar e manter a cada
release. Se o Core voltar a ter extensões Go, esta decisão precisa ser revista.

**Rejeitado.**

- Uma imagem base publicada pelo Core: duas arquiteturas, com variantes de desenvolvimento e
  produção, e nada próprio para distribuir.
- Um conjunto fixo de módulos Caddy pré-compilados: as aplicações não poderiam usar nenhum outro.

Guia: [FrankenPHP](../enUS/modules/frankenphp.md).

## O login usa um token opaco, não um JWT

**Decisão.** Um único cookie guarda um token aleatório, e a tabela `logins` armazena só o hash dele.
Todo request autenticado busca o login por um índice único.

**Por quê.** A versão 1.x usava um par de JWTs, de access e refresh. A mesma aplicação emite e
valida o token, então tudo o que o JWT poupava era essa busca. Em troca, ele trazia revogação
atrasada, uma corrida entre requests paralelos que renovam o token e um segredo capaz de forjar
qualquer login. Com a tabela, um login encerrado deixa de funcionar no request seguinte, e não
há segredo para proteger. O Core ainda usa JWT no Mercure, que o exige.

**O custo.** As rotas que exigem um login, ou que redirecionam quem já tem um, pagam uma query
por request; as outras não pagam nada. No PostgreSQL com 100.000 logins, uma rota autenticada
que não faz mais nada atende de 45% a 49% menos requests por segundo que a mesma rota pública.
Sem a query de login preparada uma vez por conexão, o que o Core só faz no PostgreSQL,
eram de 54% a 59%. A primeira estimativa, de cerca de 20%, estava errada; a decisão foi mantida
porque a revogação é imediata.

**Rejeitado.**

- Corrigir o JWT com refresh: exige uma janela de tolerância para requests paralelos e detecção
  de tokens reutilizados, e uma revogação ainda esperaria o access token expirar.
- A sessão nativa do PHP: os seus arquivos são locais, o que não serve a vários servidores, e
  não permitem listar nem revogar os logins de um usuário.

Guia: [Autenticação](../enUS/modules/auth.md).

## O CSRF é verificado por header

**Decisão.** O router verifica todo request que altera estado (qualquer método exceto GET, HEAD
e OPTIONS) pelo header `Sec-Fetch-Site` ou, sem ele, comparando o `Origin` com o
host. Uma rota só fica de fora quando pede isso, com `csrf: false`.

**Por quê.** Cada rota precisava listar um middleware, e esquecê-lo deixava a rota desprotegida
sem nenhum aviso.

**O custo.** Sem os dois headers, o request é aceito: ele não vem de um navegador atual,
e o CSRF depende de um navegador que envie os cookies da vítima. Atrás de um proxy que
termina o HTTPS, os navegadores que não enviam `Sec-Fetch-Site` recebem um 403, a menos que a
aplicação receba o `Host` público e saiba que a conexão era HTTPS.

**Rejeitado.**

- Um token na sessão, ativo por padrão: precisa da sessão e do lock dela em todo POST
  (17,7 µs contra 0,03 µs dos headers) e de um campo em todo formulário.
- Um middleware por rota: ainda poderia ser esquecido.

Guia: [CSRF](../enUS/modules/http.md#csrf).

## As classes concretas são finais

**Decisão.** Toda classe concreta é `final`, exceto `HttpException` e
`AuthenticationException`, que existem para ser especializadas. Uma aplicação estende o framework
herdando de uma classe base de `AbstractClasses` ou implementando um contrato registrado
no container.

**Por quê.** Cerca de 30 classes concretas estavam abertas, quase todas só com membros `private`,
então herdar delas não mudava nada de útil. Fechá-las depois da 2.0.0 seria uma mudança
incompatível, enquanto abrir uma classe final não quebra ninguém.

**O custo.** Trocar um serviço exige um contrato, e eles são quatro: `ExceptionHandler`,
`PasswordHasher`, `DatabaseConnection` e `QueryBuilder`. Registrar qualquer coisa por cima de outro
serviço do Core é um erro quando a aplicação inicia. Os testes de uma aplicação não conseguem
substituir um serviço final, como `HttpClient`, por uma subclasse; se isso virar um problema, a
resposta é um contrato novo, não remover o `final`.

**Rejeitado.**

- Classes abertas com membros `protected`, como no Laravel: qualquer mudança interna poderia
  quebrar as subclasses de uma aplicação.
- `final` só no que é interno: `Request`, `Container` e `Router` continuariam abertas e não
  ofereceriam nada a quem herda delas.
- Um namespace `Internal`: separaria classes que trabalham juntas. Em vez disso, elas são
  marcadas com `@internal`.
- Drivers de banco de dados registrados pela aplicação, por enquanto: os membros `protected` das
  bases de conexão, query builder e schema virariam API estável.

Guias: [Herança e API interna](01-architecture.md#herança-e-api-interna) e
[Pontos de extensão](01-architecture.md#pontos-de-extensão).

## Drivers nativos de banco de dados, não PDO

**Decisão.** Cada driver usa a extensão nativa do seu banco de dados: `pgsql`, `mysqli` ou
`sqlite3`. O Core não usa PDO.

**Por quê.** Com `pgsql` e `mysqli`, uma tarefa que espera o servidor é suspensa em vez de
bloquear a thread, então queries independentes de um request podem rodar ao mesmo tempo. No
PostgreSQL, três queries independentes em `Task::concurrently()` têm latência mediana 60% menor
e atendem três vezes mais requests por segundo. Queries em sequência têm o mesmo desempenho que
com PDO. O SQLite não tem API assíncrona, então as suas queries não se sobrepõem.

**O custo.** É uma mudança incompatível da 2.0.0: `DatabaseConnection::execute()` retorna um
`Result`, e os erros são uma `QueryException` em vez de uma `PDOException`.

**Rejeitado.**

- Um driver escrito como extensão Go, sobre o pool de conexões do pgx: a vazão foi a
  mesma que com PDO. Ele só reduziu o número de conexões à metade, e o efeito no percentil 99
  da latência foi inconclusivo.

Guia: [Banco de dados e migrations](../enUS/modules/database.md), com os passos para
[deixar o PDO](../enUS/modules/database.md#upgrading-to-20).

## Um event loop próprio, com Fibers

**Decisão.** `Atria\Async` tem o seu próprio event loop, feito de Fibers e `stream_select()`, sem
nenhuma dependência externa. As aplicações o usam por meio de `Task`.

**Por quê.** Ele reduz a latência de I/O independente dentro de um request. Além das queries
acima, o cliente HTTP o usa: um request que faz três chamadas de 20 ms foi de 64 para 174
requests por segundo, e a sua latência mediana, de 130 para 57 ms. O código fora de uma tarefa
continua bloqueando como código síncrono, então o código existente não muda.

**O limite.** Fibers não aumentam a vazão entre requests. Ela depende do
número de threads: rotas que esperam I/O atenderam quatro vezes mais requests por segundo com
quatro vezes mais workers.

**Rejeitado.**

- Um método paralelo do cliente HTTP, como `Http::parallel`: `Task::concurrently()`
  já sobrepõe as suas chamadas.

Guias: [Async](../enUS/modules/async.md) e
[Threads e concorrência](02-runtime-lifecycle.md#threads-e-concorrência).
