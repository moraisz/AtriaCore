# Documentação para quem desenvolve o Atria Core

Esta documentação explica como o Atria Core é estruturado, como o seu runtime funciona e
como contribuir com mudanças de forma segura.

Ela também está disponível em [inglês](../enUS/00-index.md).

| Documento | Conteúdo |
| --- | --- |
| [01. Arquitetura](01-architecture.md) | Limites dos pacotes, organização do código, dependências e pontos de extensão. |
| [02. Ciclo de vida do runtime](02-runtime-lifecycle.md) | Boot da aplicação, tratamento dos requests, tempos de vida no container e modo worker. |
| [03. Decisões](03-decisions.md) | O que foi decidido no Core, por quê e o que foi rejeitado. |
| [04. Como contribuir](04-contributing.md) | Ambiente local, testes, verificações de qualidade e o que se espera de uma contribuição. |
| [05. Configuração](05-configuration.md) | Cada chave dos arquivos de `config/`: tipo, padrão, efeito e valores recusados. |

## Módulos

| Módulo | Conteúdo |
| --- | --- |
| [HTTP](../enUS/modules/http.md) | Requests, upload de arquivos, o que o servidor precisa fornecer, o cliente HTTP e a verificação de CSRF. |
| [Banco de dados e migrations](../enUS/modules/database.md) | Drivers, queries, migrations, o pool de conexões e queries concorrentes. |
| [Async](../enUS/modules/async.md) | O event loop, tarefas concorrentes e o que acontece quando uma falha. |
| [Autenticação](../enUS/modules/auth.md) | Logins, senhas e limites de tentativas. |
| [Views](../enUS/modules/views.md) | Templates PHP e o front end padrão. |
| [Vite](../enUS/modules/vite.md) | A integração opcional com o Vite. |
| [Mercure](../enUS/modules/mercure.md) | Chaves e autorização do hub Mercure. |
| [CLI](../enUS/modules/cli.md) | Os comandos do `atria` e como uma aplicação adiciona os seus. |
| [FrankenPHP](../enUS/modules/frankenphp.md) | O que a aplicação fornece para rodar no FrankenPHP. |

## Migração

| Guia | Conteúdo |
| --- | --- |
| [Migração para a 2.0](../enUS/upgrading/00-index.md) | Comece aqui: todos os passos da 1.x para a 2.0, em ordem, com o deploy no final. |
| [Migração para a 2.0: segurança](../enUS/upgrading/2.0-security.md) | Passos para levar a auth, o CSRF e a configuração de uma aplicação da 1.x para a 2.0. |
| [Migração para a 2.0: classes e pontos de extensão](../enUS/upgrading/2.0-classes.md) | Nomes novos, classes fechadas e a regra do container para o código de uma aplicação da 1.x. |

## Escopo

`moraisz/atria-core` é o pacote reutilizável de runtime. Ele expõe o namespace `Atria\`
e não pode depender de classes específicas de uma aplicação.

O repositório [`Atria`](https://github.com/moraisz/Atria) é a aplicação de referência e o lugar onde
o Core é integrado. Ele contém o código da aplicação, a configuração do Docker no nível do projeto e
os exemplos, sob o namespace `App\`.

Para instalar e usar uma aplicação, comece pelo projeto Atria. Estes documentos são
voltados, de propósito, a quem mantém o framework e contribui com ele.
