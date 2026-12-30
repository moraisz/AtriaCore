# Como contribuir com o Atria Core

## Ambiente local

Use PHP 8.4 ou mais recente. Instale as dependências do Core a partir deste repositório:

```bash
composer install
```

Os testes de unidade e de feature do Core rodam de forma independente. O repositório vizinho `Atria`
não é necessário para rodar esta suíte, mas é necessário para validar que uma mudança do Core funciona
em uma aplicação real.

A aplicação Atria instala do Packagist um Core já lançado. Para experimentar uma mudança ainda não
lançada em uma aplicação, aponte o `composer.json` dela para este checkout com um repositório do
Composer do tipo path. O Composer cria um link para o diretório, então mudanças posteriores aqui
aparecem lá na hora.

## Fluxo de uma mudança

1. Defina a API reutilizável e o seu impacto na configuração ou na compatibilidade.
2. Adicione ou atualize testes focados em `tests/` antes de mudar o comportamento do runtime.
3. Implemente em `src/` a menor mudança que satisfaça o contrato.
4. Atualize esta documentação, nos [dois idiomas](#documentação), quando a arquitetura, o
   ciclo de vida, a configuração ou o comportamento da API pública mudar.
5. Adicione ou atualize o menor exemplo de uso real na aplicação vizinha Atria.
6. Rode as verificações de qualidade nos dois repositórios.

Mantenha o Core independente de `App\`. Se um comportamento só faz sentido para a aplicação
de referência, implemente-o no Atria.

## Testes

Os testes usam Pest. Coloque comportamentos isolados em `tests/Unit/` e interações entre componentes
do runtime em `tests/Feature/`. Reutilize ou adicione fixtures focadas em `tests/Fixtures/`.

`tests/Integration/Database/` roda contra bancos de dados reais. O SQLite sempre roda em memória.
PostgreSQL e MySQL só rodam quando `DB_TEST_PGSQL_HOST` / `DB_TEST_MYSQL_HOST` estão definidas,
junto com as variáveis `_PORT`, `_DATABASE`, `_USERNAME` e `_PASSWORD` correspondentes.
Eles também precisam das extensões `pgsql` e `mysqli`. O CI fornece os dois serviços, e o
`composer ci` (abaixo) os fornece localmente.

Evite exigir Docker ou FrankenPHP quando um runtime falso, um mock ou uma fixture puder verificar o
contrato do Core. Testes de views não precisam de configuração do Vite, a menos que chamem os helpers
do Vite. Esses testes precisam configurar um `ViteManager` e escolher o modo da fixture explicitamente:

- Crie um arquivo `hot` para as tags do modo de desenvolvimento.
- Crie um manifesto válido para as tags do modo de produção.

Rode um teste focado enquanto desenvolve:

```bash
./vendor/bin/pest tests/Unit/Atria/System/ContainerTest.php
```

## Verificações obrigatórias

Toda mudança precisa passar no `composer ci` antes de ser enviada:

```bash
composer ci        # the full CI pipeline, in Docker
composer ci-down   # remove its containers afterwards
```

O `composer ci` roda o `.github/workflows/quality.yml` localmente por meio do `docker-compose.ci.yml`:
PHP 8.4 com `pgsql`, `mysqli`, `sqlite3` e `curl`, PostgreSQL 17 e MySQL 8.4 com
as credenciais do workflow, e as mesmas etapas na mesma ordem:

```bash
composer validate --no-check-publish
composer install --prefer-dist --no-progress --no-interaction
composer audit
composer cs-check
composer phpstan
composer test -- --fail-on-skipped
```

Ele para na primeira etapa que falhar. Os testes rodam com `--fail-on-skipped`: com os
bancos de dados disponíveis, nada pode ser pulado, então uma suíte pulada faz a execução falhar em vez
de passar sem ser testada. O container roda com o seu usuário, então o `vendor/` e os caches gravados
no checkout montado continuam sendo seus. Rodar `composer test` no host serve
durante as iterações, mas ele pula as suítes de banco de dados.

Use `composer cs-fix` para aplicar a formatação. Não imite manualmente a saída do formatador.
O PHPStan roda no seu nível máximo configurado sobre `src/`.

O GitHub Actions roda as mesmas verificações em pushes e pull requests, inclusive o `composer audit`,
que procura vulnerabilidades conhecidas nas dependências.

Para uma mudança que afete o boot, a configuração, as views e o Vite, as migrations,
o FrankenPHP ou o Mercure, rode também as verificações relevantes do repositório vizinho
Atria. Use o ambiente Docker dele quando a integração do runtime não puder ser
coberta pelas fixtures do Core.

## O que se espera da API e da documentação

As APIs públicas do Core são consumidas fora deste repositório. Antes de mover namespaces ou
mudar uma assinatura pública, procure consumidores no Core, no Atria, nos testes e na documentação.

Classes novas seguem [Herança e API interna](01-architecture.md#herança-e-api-interna):
as concretas são `final`, o que não é API pública tem `@internal`, e `AbstractClasses`
só tem classes base para as aplicações.

Toda funcionalidade reutilizável deve incluir:

- Um contrato público ou ponto de extensão claro.
- Cobertura automatizada do comportamento normal e dos casos extremos relevantes.
- Um pequeno uso de integração no Atria.
- Documentação da configuração, das implicações no ciclo de vida e dos limites conhecidos.

Mantenha os pull requests focados. Separe refatorações sem relação das mudanças de comportamento, para
que quem revisa consiga verificar com clareza o contrato e o seu uso na integração.

## Documentação

`docs/enUS/` e `docs/ptBR/` são espelhos: os mesmos arquivos com a mesma sequência de
seções. O inglês é a fonte e prevalece quando os dois divergem. Uma mudança em um idioma
exige a mesma mudança no outro, no mesmo pull request. Os blocos de código são idênticos
nos dois, com comentários em inglês. O README existe só em inglês.

### Docblocks

Toda classe, interface, trait e enum de `src/`, e todo método público ou protegido, tem
um docblock em inglês. Ele diz o que o elemento faz e o que a assinatura não mostra:
efeitos, erros, unidades, quando usar.

- Não precisam de um: método que implementa um contrato ou sobrescreve o da classe pai (a
  descrição fica no original), construtor de corpo vazio e classes anônimas.
- Um método privado só tem docblock quando não é óbvio.
- Escreva `@param` e `@return` só para dar um tipo ao PHPStan (`array<string, mixed>`,
  `class-string<T>`) ou para explicar algo. Omita os que repetem a assinatura.
- `@internal` tem uma linha que diz quem usa o elemento. Essa linha não substitui a
  descrição, que vem antes de qualquer tag.

### Testes de arquitetura

Três testes em `tests/Unit/Atria/Architecture/` verificam essas regras no CI:

| Teste | O que exige |
| --- | --- |
| `DocumentationMirrorTest` | Os dois idiomas têm os mesmos arquivos e, em cada par, a mesma sequência de níveis de título |
| `DocumentationLinksTest` | Todo link relativo de `docs/` e do README aponta para um arquivo existente dentro do repositório, e toda âncora para um título existente |
| `DocblocksTest` | Todo elemento que precisa de docblock tem uma descrição antes da primeira tag |

Eles não comparam o texto dos dois idiomas nem julgam o que uma descrição diz: verifique
os dois na revisão. Rode-os enquanto escreve:

```bash
./vendor/bin/pest tests/Unit/Atria/Architecture
```

## Releases

Os releases são gerenciados pelo workflow `Release Please` do GitHub Actions quando commits
entram na `main` por merge. Ele cria ou atualiza um pull request de release com a próxima versão
e o changelog gerado. O merge desse pull request de release cria a tag do Git e o
GitHub Release.

Use Conventional Commits em toda mudança que deva aparecer em um release:

```text
fix(router): preserve query parameters
feat(auth): add token revocation endpoint
feat!: replace the route registration contract
```

A política de versionamento é:

- `fix:` cria um release PATCH (`0.1.0` para `0.1.1`).
- `feat:` cria um release MINOR (`0.1.0` para `0.2.0`).
- `feat!:` ou um rodapé `BREAKING CHANGE:` indica uma mudança pública incompatível.
- Antes da `1.0.0`, mudanças incompatíveis criam o próximo release MINOR (`0.1.0` para
  `0.2.0`). A partir da `1.0.0`, elas criam o próximo release MAJOR.
- `docs:`, `test:`, `refactor:`, `style:` e `chore:` não criam um release, a menos que
  acompanhem uma mudança que cria um.

O Composer obtém a versão do pacote instalado a partir das tags do Git; não adicione um campo
`version` ao `composer.json`.

### Packagist

Depois de registrar `moraisz/atria-core` no Packagist, conecte no Packagist o service hook do GitHub
ou a integração por GitHub App do pacote. Cada tag criada pelo workflow de release será então
importada automaticamente. Essa autorização é configurada na conta do Packagist e, de propósito,
não fica guardada neste repositório.
