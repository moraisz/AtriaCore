# Vite (opcional)

O módulo Vite só fica ativo quando a aplicação tem um `config/vite.php`, com as entradas,
a base das URLs e o diretório do build
([Configuração](../05-configuration.md#configvitephp)).

As views então imprimem as tags com `$this->viteTags()` (todas as entradas) ou
`$this->viteTagsFor('path/to/entry.js')`. Sem `config/vite.php`, os dois lançam
`ViteNotConfiguredException` em vez de renderizar uma página sem o seu CSS e JS.

O pacote inclui o plugin do Vite correspondente. Importe-o no
`vite.config.js` da aplicação:

```js
import { defineConfig } from "vite";
import atriaPhp from "./vendor/moraisz/atria-core/resources/vite/atriaPhpPlugin.js";

export default defineConfig({
  plugins: [
    atriaPhp({ input: ["app/Views/static/main.js", "app/Views/static/style.css"] }),
  ],
});
```

Enquanto o servidor de desenvolvimento do Vite roda, o plugin mantém um arquivo `hot` no diretório do
build. O `ViteManager` só escolhe o modo de desenvolvimento quando esse arquivo existe. Caso contrário,
exige o manifesto gerado por `vite build`. Os testes que renderizam as tags do Vite precisam criar
explicitamente um arquivo `hot` ou uma fixture de manifesto válida.
