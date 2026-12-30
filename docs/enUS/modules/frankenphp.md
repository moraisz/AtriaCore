# FrankenPHP Runtime and Caddy Modules

The Core ships no container image, server binary, or Go code. The application owns its
`Dockerfile`, built on the official FrankenPHP image, and `resources/` only provides PHP
stubs and Vite assets. Validate changes that depend on the server through the
application's Docker runtime in addition to the Core test suite.

Worker mode and Early Hints are set in
[`config/franken.php`](../05-configuration.md#configfrankenphp).

Caddy modules are also up to the application. The Atria application lists them in
`config/modules.php` and compiles them into the server while its image is built; see "Caddy
modules" in its `README.md`.
