# Migração para a 2.0

Como levar uma aplicação da 1.x para a 2.0. Siga os passos nesta ordem, até o passo 9, antes que a
versão nova responda a qualquer request: entre um e outro, a aplicação pode não iniciar. Só o
último passo altera o banco de dados de produção.

Dois guias têm as partes maiores, e os passos abaixo dizem quando seguir cada passo deles:

- [Segurança](2.0-security.md): auth, o token CSRF, as chaves do Mercure, o servidor e o deploy.
- [Classes e pontos de extensão](2.0-classes.md): nomes novos, classes fechadas e o container.

## 1. Atualize o pacote e os nomes

```bash
composer require moraisz/atria-core:^2.0
```

Depois, [atualize os nomes](2.0-classes.md#1-atualize-os-nomes). Faça isso primeiro: enquanto um
arquivo de `config/` usar `EnvHelper`, nenhum comando do `atria` roda.

## 2. Troque as extensões do PHP e a imagem

O PDO não é mais usado. Instale a extensão do seu driver na imagem e em toda máquina que roda o
`atria` ou os testes:

| Driver | 1.x | 2.0 |
| --- | --- | --- |
| `pgsql` | `pdo_pgsql` | `pgsql` |
| `mysql`, `mariadb` | `pdo_mysql` | `mysqli` |
| `sqlite` | `pdo_sqlite` | `sqlite3` |

`php -m` lista as que estão instaladas. O erro de uma extensão ausente só aparece quando a
aplicação usa o banco de dados pela primeira vez. Mantenha as `pdo_*` só se o seu próprio código
usa PDO.

O pacote não tem mais o diretório `extensions/`, e a função `repeat_this()` não existe mais. Em um
`Dockerfile` que copia esse diretório, remova o stage que compila o FrankenPHP com ele e as linhas
que copiam esse binário: a imagem oficial `dunglas/frankenphp` basta.

## 3. Atualize as classes e o container

Siga os passos [2](2.0-classes.md#2-deixe-de-estender-classes-fechadas),
[3](2.0-classes.md#3-revise-configcontainerphp) e
[4](2.0-classes.md#4-deixe-de-usar-a-api-interna) do guia de classes. O terceiro vem antes da auth
porque um serviço que não pode ser registrado em `config/container.php` também impede o `atria` de
rodar.

Algumas classes que as aplicações estendem têm métodos novos. Renomeie um método seu que use um
destes nomes para outra finalidade:

- `getHeaders()` em uma classe que estende `HttpException` ou `AuthenticationException`.
- `checkUp()` e `checkDown()` em uma migration. Eles rodam
  [antes das migrations](../../enUS/modules/database.md#database-and-migrations).

## 4. Atualize a auth, o CSRF e o Mercure

Siga os passos 1 a 5 do guia de segurança, a partir de
[Substitua `config/auth.php`](2.0-security.md#1-substitua-configauthphp).

## 5. Atualize `config/franken.php`

`early_hints` não é mais um booleano, e o formato antigo interrompe o boot HTTP, mesmo com o
recurso desligado. Sem assets para enviar, isto basta:

```php
'early_hints' => ['enabled' => false],
```

Os outros formatos e os métodos removidos estão em
[Early Hints](../02-runtime-lifecycle.md#early-hints).

## 6. Atualize o código que usa o banco de dados, os erros e a sessão

- **Banco de dados.** Siga [a lista do módulo](../../enUS/modules/database.md#upgrading-to-20):
  resultados, exceções, conexões e a entrada `options`. Três mudanças não causam nenhum erro:
  - A entrada `options` de uma conexão é ignorada.
  - No PostgreSQL, uma coluna `bytea` era um stream e agora é uma string como `\x4142`. Leia-a
    com `pg_unescape_bytea()` em vez de `stream_get_contents()`.
  - No SQLite, uma escrita espera por outra até 5 segundos, não 60, e depois falha.
- **Queries, erros e sessões.** Siga
  [o passo 6 do guia de segurança](2.0-security.md#6-revise-queries-erros-e-sessões).
- **Sessão.** Ela não começa mais em todo request. Sem `Atria\Http\Session`, o que o código grava
  em `$_SESSION` se perde sem nenhum erro, e o que ele lê está vazio. Antes de uma função do PHP
  que precisa de uma sessão aberta, como `session_regenerate_id()` ou `session_destroy()`, chame
  `$session->start()`. Veja [Sessões](../02-runtime-lifecycle.md#sessões).

Este comando encontra os lugares a revisar:

```bash
grep -rnE --include='*.php' --exclude-dir=vendor '\$_SESSION|session_[a-z_]+\(|PDO|fetchAll|rowCount|stream_get_contents' .
```

## 7. Atualize os comandos

Troque os nomes nos scripts de deploy, nas imagens, no CI e nas tarefas agendadas:

| 1.x | 2.0 |
| --- | --- |
| `migrate run` | `migrate:run` |
| `migrate rollback` | `migrate:rollback` |
| `migrate rollback 2` | `migrate:rollback --steps=2` |
| `migrate rollback 0` | `migrate:rollback --all` |
| `app_key generate` | `key:generate`, que imprime só a chave |

- Um nome antigo termina com o código de saída 2 e não altera nada.
- `vendor/bin/atria` encontra a aplicação pelo diretório `config/` e pelo `composer.json` dela,
  então uma imagem precisa ter os dois.
- As mensagens dos comandos mudaram. Um script deve verificar o código de saída, não o texto.

Os comandos e as opções novos estão em [CLI](../../enUS/modules/cli.md).

## 8. Prepare o servidor

Siga [o passo 7 do guia de segurança](2.0-security.md#7-prepare-o-servidor): o endereço do cliente,
os headers encaminhados, os headers de segurança e o `php.ini`.

## 9. Verifique antes do deploy

Siga [o passo 5 do guia de classes](2.0-classes.md#5-verifique) e rode os testes da aplicação, na
imagem nova e com uma cópia do banco de dados.

## 10. Faça o deploy

Siga os passos [8](2.0-security.md#8-faça-o-deploy) e [9](2.0-security.md#9-verifique) do guia de
segurança. A aplicação fica parada durante as migrations, e todos os usuários precisam entrar de
novo. O mesmo guia diz como [voltar para a 1.x](2.0-security.md#voltar-para-a-1x).
