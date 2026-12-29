# Autenticação

O módulo Auth só fica ativo quando a aplicação tem um `config/auth.php`. O Core então
registra `AuthConfig`, `AuthManager` e `PasswordHasher` como serviços e adiciona as migrations do
Auth. Todas as opções têm um padrão, então o arquivo pode retornar um array vazio; não há
segredo. As opções estão em [Configuração](../05-configuration.md#configauthphp).

Sem o arquivo, uma rota com `AuthMiddleware` ou `GuestMiddleware` lança
`AuthNotConfiguredException`.

Um login é uma linha na tabela `logins`, identificada por um token aleatório em um único cookie. O
banco de dados guarda só o hash do token, e apagar a linha encerra o login a partir do
próximo request. Um login expira depois de `login.idle_seconds` sem uso e, no máximo, depois de
`login.max_seconds`. O último uso é registrado no máximo a cada 5 minutos, o que limita o quanto
o tempo sem uso pode ser curto. Um `idle_seconds` novo também vale para os logins existentes; um
`max_seconds` novo, só para os novos. Todas as suas datas estão em UTC, seja qual for o fuso horário do PHP ou do banco.

| Método do `AuthManager` | Finalidade |
| --- | --- |
| `attempt($request, $response, $email, $password)` | Verifica as credenciais e cria um login; lança `InvalidCredentialsException` ou `TooManyAttemptsException`. |
| `register($name, $email, $password)` | Cria um usuário, sem login, e retorna o seu principal; lança uma `HttpException` 422 com uma mensagem para o visitante. |
| `login($principal, $request, $response)` | Cria um login para um usuário que a aplicação já verificou, como depois de um cadastro. |
| `authenticate($request)` | Retorna o `AuthenticatedPrincipal` do request, ou `null`. |
| `logout($request, $response)` | Encerra o login do request e remove o seu cookie. |
| `changePassword($request, $current, $new)` | Troca a senha do usuário do request, mantém o login do request e encerra os outros. |
| `logoutOthers($request)` | Encerra os outros logins do usuário do request. |
| `logoutEverywhere($userId)` | Encerra todos os logins de um usuário. |

`changePassword()` troca a senha e encerra os outros logins em uma só transação, então
ou as duas coisas acontecem ou nenhuma. Ele lança `InvalidPasswordException` (422) quando a senha nova
não atende à regra abaixo, `InvalidCredentialsException` quando a atual está errada
e `TooManyAttemptsException` acima do limite, que é o mesmo de `attempt()`. De duas
trocas ao mesmo tempo, a segunda é recusada com `InvalidCredentialsException`, porque
a sua senha atual já não é a atual, e o seu login é encerrado, se for outro.
Da mesma forma, quem entra com a senha antiga durante uma troca ou é recusado
ou tem o login encerrado por ela. `changePassword()` e `logoutOthers()` lançam uma
`AuthenticationException` (401) quando o request não tem um login válido.

Uma senha nova precisa de pelo menos `password.min_length` caracteres e de no máximo 72 bytes, porque o bcrypt ignora o resto; não há regra sobre a sua composição.
Sem `mbstring`, o mínimo conta bytes. `PasswordRule::check()` aplica os mesmos limites
em outros lugares. As senhas que já existem não são verificadas pela regra.

Um e-mail que já tem conta é reconhecido pelo índice único de `users`, então
cadastros simultâneos são seguros. `register()` preenche só as colunas do módulo: as que
uma aplicação adiciona precisam aceitar null ou ter um padrão, e a violação de outro índice único
também é informada como e-mail repetido.

O `AuthMiddleware` coloca o usuário nos atributos `auth_user`, `auth_user_id` e `auth_email` do
request. Sem um login válido, ele redireciona os clientes que aceitam HTML e responde 401 em
JSON aos outros, sem remover o cookie: uma resposta atrasada a um token antigo apagaria
o cookie de um login mais novo. O `GuestMiddleware` redireciona os usuários que já têm um login. Só as
rotas com um destes middleware consultam o login no banco de dados.

As verificações de senha são limitadas, por padrão, a 5 falhas por e-mail e IP e a 50 por IP em 15 minutos.
Acima disso, a senha não é verificada: `TooManyAttemptsException` responde 429 com
`Retry-After`, e um formulário volta à sua página com uma mensagem que diz quanto tempo esperar.
Entrar zera as falhas do e-mail e IP. As
[opções de `attempts`](../05-configuration.md#configauthphp) mudam os limites.

Todas as grafias de um e-mail que o banco de dados associa à mesma conta, como uma sem
acentos no MySQL, dividem um só limite. Um cliente IPv6 é contado pelo seu prefixo /64, porque
em geral todos esses endereços são dele; um endereço IPv6 que mapeia um IPv4 conta como esse IPv4.
`Request::getClientIp()` continua retornando o endereço completo.

A tabela `login_attempts` guarda o SHA-256 do e-mail com o IP (ou prefixo), e o do
IP sozinho, e as tentativas seguintes apagam as linhas expiradas. Os hashes não são anônimos: quem
tem a tabela pode descobrir um endereço IPv4 testando todos. Não chame `attempt()` nem
`changePassword()` dentro de uma transação: as tentativas paralelas não a veriam, e um rollback
a esqueceria. Atrás de um proxy, os limites dependem
[do que o servidor fornece](http.md#o-que-o-servidor-precisa-fornecer). Para mostrar a mensagem em outro
idioma, capture a exceção e lance uma nova com o mesmo `retryAfter`; `minutes()` tem
a espera arredondada para cima.

Uma senha errada custa o mesmo trabalho para um e-mail desconhecido e para uma conta com um hash bcrypt
do custo atual ou de um menor, então o tempo de resposta não revela se a conta existe.
Isso não cobre os hashes bcrypt de custo maior nem os Argon2, que contas importadas de
outro sistema podem ter: uma senha errada leva um tempo diferente com eles, o que revela que a
conta existe. A primeira entrada de cada conta substitui qualquer hash que não tenha o algoritmo
e o custo atuais, então isso dura até o seu próximo login.

As senhas passam pelo serviço `Atria\Modules\Auth\Contracts\PasswordHasher`, que gera os hashes. Ele é o
`NativePasswordHasher` (`password_hash()` com `PASSWORD_DEFAULT`), a menos que a aplicação
registre o seu em `config/container.php`:

```php
'singletons' => [
    PasswordHasher::class => Argon2PasswordHasher::class,
],
```

| Método do `PasswordHasher` | O que ele precisa fazer |
| --- | --- |
| `hash($password)` | Retornar o hash a guardar, com no máximo 255 caracteres. |
| `verify($password, $hash)` | Dizer se a senha corresponde. Uma recusa precisa levar o mesmo tempo com todo hash que ele aceita e com `unknownUserHash()`, ou o tempo de resposta revela se um e-mail tem conta. O padrão tem o limite descrito acima. |
| `needsRehash($hash)` | Dizer se a próxima entrada precisa substituir o hash. |
| `unknownUserHash()` | Retornar um hash ao qual nenhuma senha conhecida corresponde, verificado quando o e-mail não tem conta. Ele precisa estar pronto, não ser criado na hora. |

As contas que já existem mantêm os seus hashes, então o novo hasher também precisa aceitar os do
anterior, recusá-los no mesmo tempo e responder `true` para eles em `needsRehash()`.

As tabelas são sempre `users`, `logins` e `login_attempts`. As migrations usam uma tabela `users` que
já existe se ela tem `id`, `name`, `email` e `password_hash`, e nunca a apagam: um rollback
a deixa com as contas. Elas param antes de qualquer mudança quando falta uma dessas colunas, ou
quando outra tabela com o nome de `logins`, de `login_attempts` ou da `refresh_tokens` da 1.x não
é delas. Uma aplicação adiciona colunas a `users` com as suas próprias migrations. Execute as migrations antes
do primeiro login: sem `login_attempts`, toda verificação de senha é um 500.

Para vir da 1.x, siga [Migração para a 2.0: segurança](../../enUS/upgrading/2.0-security.md).
