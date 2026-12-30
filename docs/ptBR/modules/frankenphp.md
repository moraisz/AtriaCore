# Runtime do FrankenPHP e módulos Caddy

O Core não inclui imagem de container, binário do servidor nem código Go. O `Dockerfile` é da
aplicação e parte da imagem oficial do FrankenPHP, e `resources/` só fornece stubs de
PHP e assets do Vite. Valide as mudanças que dependem do servidor no runtime Docker da
aplicação, além da suíte de testes do Core.

O modo worker e os Early Hints são definidos em
[`config/franken.php`](../05-configuration.md#configfrankenphp).

Os módulos Caddy também ficam a cargo da aplicação. A aplicação Atria os lista em
`config/modules.php` e os compila no servidor durante o build da sua imagem; veja "Caddy
modules" no `README.md` dela.
