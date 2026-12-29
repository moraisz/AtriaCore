# HTTP

`Atria\Http` provides `Request`, `Response`, `Router`, controller and middleware base
classes, and exception handling. Routes are registered through classes listed in
[`config/routes.php`](../05-configuration.md#configroutesphp).
The router obtains controllers and middleware from the container, which allows their constructor dependencies to be resolved consistently.

`Request` exposes query-string helpers (`queryString()`, `queryOptionalString()`,
`queryBool()`, `queryInt()`, and `queryStringList()`) alongside `getQuery()`.

For `multipart/form-data`, use `file()` for one file and `files()` or `allFiles()`
for repeated or nested fields. Each `UploadedFile` exposes client metadata, its upload
error and size, plus `isValid()`, `moveTo()` and `openStream()`. The framework never
selects a storage location: the application must validate the file and choose a safe,
generated destination name before calling `moveTo()`.

## What the Server Must Provide

The Core reads two facts about the connection as the server gives them, and cannot tell
when they are wrong:

- **The client address.** `Request::getClientIp()` returns `REMOTE_ADDR` and never reads
  `X-Forwarded-For`. Behind a proxy, the server must put the visitor's address there, and
  accept it only from trusted proxies. Otherwise all the visitors have the proxy's address
  and share the [limits of password checks](auth.md).
- **HTTPS.** `Request::isSecure()` believes `X-Forwarded-Proto`, whoever sent it. The server
  must remove `X-Forwarded-*` from every client that is not a trusted proxy.

The security headers of the pages, such as `Content-Security-Policy`, also come from the server.
There is a Caddyfile that does all this in
[Upgrading to 2.0: Security](../upgrading/2.0-security.md#7-prepare-the-server).

## HTTP Client

`Atria\Http\Client\HttpClient` calls other services over HTTP through `ext-curl`. It is a
singleton, so each worker keeps its connections (keep-alive, TLS sessions) and DNS
results across requests. Inject it where needed:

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

Options are `headers`, `query`, `json`, `form`, `body`, `timeout` (seconds, default 30),
`connect_timeout` (default 10) and `follow_redirects` (default `false`, at most five).
Error statuses (4xx/5xx) are regular responses; only transport failures (DNS,
connection, TLS, timeout) raise `Atria\Http\Client\Exceptions\HttpClientException`,
whose code is the curl error. Only `http` and `https` URLs are accepted, on redirects
too, and header values containing line breaks are rejected.

Outside `Task::run()` tasks a request blocks like any synchronous call. Inside
`Task::concurrently()` requests overlap, so independent calls take as long as the
slowest one:

```php
[$user, $repos] = Task::concurrently(
    fn() => $http->get("https://api.example.com/users/{$id}")->json(),
    fn() => $http->get("https://api.example.com/users/{$id}/repos")->json(),
);
```

## CSRF

The router refuses requests that change state (any method except GET, HEAD and OPTIONS)
when they come from another site. Routes and forms need no configuration, and there is no
token. After the route matches and before its middleware:

1. With `Sec-Fetch-Site`, only `same-origin` and `none` are accepted. Another subdomain of
   the same site is refused too.
2. Otherwise, with `Origin`, its host and port must be those of the request. Behind a proxy,
   the application must receive the public `Host` and know whether the connection was HTTPS
   (`X-Forwarded-Proto`), or this check refuses its own forms.
3. Without both headers, the request is accepted: it does not come from a current browser.

A refusal is a JSON 403. It runs no middleware or controller, starts no session and does
not redirect.

A route that other sites must call, such as a webhook, opts out with `csrf: false` in
`post()`, `put()` or `delete()`. It must not trust the visitor's cookies:

```php
$router->post('/webhooks/payment', [WebhookController::class, 'payment'], csrf: false);
```

`GET` routes are never checked, so they must not change state.
