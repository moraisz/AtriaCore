# Views

`ViewManager` renders PHP views, layouts, sections, and components. It is scoped because
rendering state is request-specific. It also exposes a helper for escaping. The directory of the
views is set in [`config/view.php`](../05-configuration.md#configviewphp).

The default front end is PHP templates, plain CSS, and native ES modules, with no build
step and no Node. Put the files in the application's `public/assets/` and link them from
the layout:

```php
<link rel="stylesheet" href="/assets/style.css">
<script type="module" src="/assets/main.js"></script>
```
