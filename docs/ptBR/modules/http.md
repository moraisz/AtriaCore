# HTTP

`Atria\Http` oferece `Request`, `Response`, `Router`, as classes base de controller e middleware
e o tratamento de exceções. As rotas são registradas por classes listadas em
[`config/routes.php`](../05-configuration.md#configroutesphp).
O router obtém os controllers e os middleware do container, então as dependências dos construtores deles são sempre resolvidas da mesma forma.

`Request` oferece helpers para a query string (`queryString()`, `queryOptionalString()`,
`queryBool()`, `queryInt()` e `queryStringList()`), além de `getQuery()`.

Para `multipart/form-data`, use `file()` para um arquivo e `files()` ou `allFiles()`
para campos repetidos ou aninhados. Cada `UploadedFile` expõe os metadados enviados pelo cliente, o
erro do upload e o tamanho, além de `isValid()`, `moveTo()` e `openStream()`. O framework nunca
escolhe onde guardar o arquivo: a aplicação precisa validá-lo e escolher um nome de destino seguro,
gerado por ela, antes de chamar `moveTo()`.

## O que o servidor precisa fornecer

O Core lê dois fatos sobre a conexão como o servidor os informa, e não tem como saber
quando estão errados:

- **O endereço do cliente.** `Request::getClientIp()` retorna `REMOTE_ADDR` e nunca lê
  `X-Forwarded-For`. Atrás de um proxy, o servidor precisa colocar ali o endereço do visitante, e
  aceitá-lo só de proxies confiáveis. Caso contrário, todos os visitantes têm o endereço do proxy
  e dividem os mesmos [limites de verificação de senha](auth.md).
- **HTTPS.** `Request::isSecure()` acredita no `X-Forwarded-Proto`, seja quem for que o enviou. O
  servidor precisa remover `X-Forwarded-*` de todo cliente que não é um proxy confiável.

Os headers de segurança das páginas, como `Content-Security-Policy`, também vêm do servidor.
Há um Caddyfile que faz tudo isso em
[Migração para a 2.0: segurança](../../enUS/upgrading/2.0-security.md#7-prepare-the-server).

## Cliente HTTP

`Atria\Http\Client\HttpClient` chama outros serviços por HTTP com a `ext-curl`. Ele é um
singleton, então cada worker mantém as suas conexões (keep-alive, sessões TLS) e os resultados
de DNS entre requests. Injete-o onde for necessário:

```php
$response = $http->post('https://api.example.com/orders', [
    'json' => ['sku' => 'A1'],
    'headers' => ['Authorization' => "Bearer {$token}"],
    'timeout' => 5,
]);

if (!$response->ok()) {
    // $response->status, $response->body, $response->header('Retry-After')
}

$order = $response->json();
```

As opções são `headers`, `query`, `json`, `form`, `body`, `timeout` (em segundos, padrão 30),
`connect_timeout` (padrão 10) e `follow_redirects` (padrão `false`, no máximo cinco).
Os status de erro (4xx/5xx) são respostas normais; só as falhas de transporte (DNS,
conexão, TLS, timeout) lançam `Atria\Http\Client\Exceptions\HttpClientException`,
cujo código é o erro do curl. Só URLs `http` e `https` são aceitas, inclusive nos
redirecionamentos, e valores de header com quebras de linha são recusados.

Fora das tarefas de `Task::run()`, um request bloqueia como qualquer chamada síncrona. Dentro de
`Task::concurrently()`, os requests se sobrepõem, então chamadas independentes levam o tempo da
mais lenta:

```php
[$user, $repos] = Task::concurrently(
    fn() => $http->get("https://api.example.com/users/{$id}")->json(),
    fn() => $http->get("https://api.example.com/users/{$id}/repos")->json(),
);
```

## CSRF

O router recusa os requests que alteram estado (qualquer método exceto GET, HEAD e OPTIONS)
quando eles vêm de outro site. Rotas e formulários não precisam de configuração, e não há
token. Depois que a rota é encontrada e antes dos middleware dela:

1. Com `Sec-Fetch-Site`, só `same-origin` e `none` são aceitos. Outro subdomínio do
   mesmo site também é recusado.
2. Sem ele, mas com `Origin`, o host e a porta deste precisam ser os do request. Atrás de um proxy,
   a aplicação precisa receber o `Host` público e saber se a conexão era HTTPS
   (`X-Forwarded-Proto`), ou esta verificação recusa os formulários da própria aplicação.
3. Sem os dois headers, o request é aceito: ele não vem de um navegador atual.

Uma recusa é um 403 em JSON. Ela não executa nenhum middleware nem controller, não inicia uma sessão
e não redireciona.

Uma rota que outros sites precisam chamar, como um webhook, fica de fora com `csrf: false` em
`post()`, `put()` ou `delete()`. Ela não pode confiar nos cookies do visitante:

```php
$router->post('/webhooks/payment', [WebhookController::class, 'payment'], csrf: false);
```

As rotas `GET` nunca são verificadas, então não podem alterar estado.
