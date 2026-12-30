# Views

O `ViewManager` renderiza views, layouts, seções e componentes em PHP. Ele é scoped porque
o estado da renderização pertence a cada request. Também oferece um helper para escape. O diretório das
views é definido em [`config/view.php`](../05-configuration.md#configviewphp).

O front end padrão são templates PHP, CSS puro e módulos ES nativos, sem etapa de
build e sem Node. Coloque os arquivos no `public/assets/` da aplicação e crie os links para eles
no layout:

```php
<link rel="stylesheet" href="/assets/style.css">
<script type="module" src="/assets/main.js"></script>
```
