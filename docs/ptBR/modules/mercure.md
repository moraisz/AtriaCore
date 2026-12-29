# Mercure

`MercureConfig`, `MercureManager` e `MercurePublisher` são registrados a partir de
`config/mercure.php` ([Configuração](../05-configuration.md#configmercurephp)).
`Response` pode receber o manager do router para oferecer os recursos do Mercure na resposta. As falhas de transporte usam a exceção própria do módulo.

Com o Mercure ligado, a aplicação HTTP não inicia com uma `subscribe_jwt_key` fraca,
porque quem conhece a chave pode assinar tokens para qualquer tópico. `atria key:generate` imprime uma
chave válida, e a CLI roda sem uma. A chave de publicação do hub nunca chega ao Core: a
aplicação que configura o hub precisa verificá-la.

`$response->mercureAuthorization($topics)` dá ao navegador um cookie com um token para o hub, válido
por `subscribe_jwt_ttl` segundos. O hub verifica só esse token, não o login. Quando o usuário sair,
chame `$response->clearMercureAuthorization()`, porque `AuthManager::logout()` não sabe nada do
Mercure. Isso remove o cookie daquele navegador, mas um token já emitido não pode ser revogado:
uma cópia dele, ou um dispositivo cujo login foi encerrado por uma troca de senha, por `logoutOthers()` ou
por `logoutEverywhere()`, pode receber as mensagens dos seus tópicos até o token expirar. Um
`subscribe_jwt_ttl` menor reduz esse tempo, e as páginas então precisam renovar o cookie com mais frequência.
