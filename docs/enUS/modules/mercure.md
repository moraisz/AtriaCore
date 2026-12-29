# Mercure

`MercureConfig`, `MercureManager`, and `MercurePublisher` are registered from
`config/mercure.php`. `Response` can receive the manager from the router to support
Mercure response behavior. Transport failures use the module's dedicated exception.

When Mercure is enabled, `subscribe_jwt_key` must have at least 32 bytes and must not contain
`CHANGE-ME`; otherwise the HTTP application does not start. `atria key:generate` prints a valid
key, and the CLI runs without one. The hub's publisher key never reaches the Core: the
application that configures the hub must check it.

`$response->mercureAuthorization($topics)` gives the browser a cookie with a token for the hub, valid
for `subscribe_jwt_ttl` seconds. The hub checks only that token, not the login. When the user leaves,
call `$response->clearMercureAuthorization()`, because `AuthManager::logout()` knows nothing of
Mercure. This removes the cookie from that browser, but a token already issued cannot be revoked:
a copy of it, or a device whose login was ended by a password change, `logoutOthers()` or
`logoutEverywhere()`, can receive the messages of its topics until the token expires. A shorter
`subscribe_jwt_ttl` reduces that time, and pages must then renew the cookie more often.
