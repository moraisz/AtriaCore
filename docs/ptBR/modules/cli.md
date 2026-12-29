# CLI

`bin/atria` executa comandos por meio de `Atria\Cli\CommandRunner`. O Composer o instala como
`vendor/bin/atria` em toda aplicação:

```bash
vendor/bin/atria list                         # from the app root or any subdirectory
frankenphp php-cli vendor/bin/atria list      # FrankenPHP's embedded PHP
```

Ele carrega o autoloader do Composer da aplicação e sobe a partir do diretório atual
até o primeiro que contém `config/` e `composer.json`, que considera a
raiz da aplicação. Fora de uma aplicação, encerra com o código 1 e avisa. As aplicações
também podem ter o seu próprio script curto, como o `./atria` do Atria, que faz o require de
`vendor/autoload.php` e chama `App::handleCommand()`.

| Comando | Finalidade |
| --- | --- |
| `list` (padrão) | Os comandos agrupados por prefixo |
| `migrate:run` | Executa as migrations pendentes; Ctrl+C para depois da atual |
| `migrate:rollback [--steps=N] [--all]` | Reverte os últimos lotes, sem confirmação; apaga as tabelas e os dados deles, exceto `users` |
| `migrate:status` | Tabela com as migrations, os lotes e Ran/Pending |
| `migrate:fresh [--force]` | Apaga todas as tabelas do banco de dados, também as que nenhuma migration criou, e migra de novo; pede confirmação e, sem um terminal (ou com `-n`), só roda com `--force` |
| `key:generate` | Imprime uma chave aleatória nova, como as do Mercure (só a chave vai para o stdout) |
| `tls:trust [--address=URL]` | Salva o certificado raiz da CA local do Caddy e imprime como confiar nele |

Todo comando aceita `-h/--help`, `-v/--verbose` (stack traces), `-n/--no-interaction`,
`--ansi` e `--no-ansi`. Os códigos de saída são 0 (sucesso), 1 (falha), 2 (uso inválido ou
comando desconhecido, com uma sugestão "Did you mean") e 130 (interrompido por Ctrl+C).
Os erros de configuração aparecem como uma mensagem em vez de um erro fatal do PHP.

`tls:trust` pede à API de administração do Caddy (`http://127.0.0.1:2019` por padrão) a CA local
que assina o certificado HTTPS de `localhost`, salva-a em `storage/tls/local-ca.crt` na
aplicação e imprime os comandos para Linux, macOS e Windows. Ele nunca os executa
nem altera o sistema. Ele falha, e mantém qualquer arquivo salvo antes, quando a API não
responde ou a resposta não é um certificado. As aplicações devem manter `storage/` fora do Git
e da sua imagem. Como todo comando, ele carrega a configuração da aplicação, então execute-o
onde o ambiente está definido, em geral o container:

```bash
docker compose exec app ./atria tls:trust
```

As aplicações adicionam comandos listando as suas classes em
[`config/commands.php`](../05-configuration.md#configcommandsphp):

```php
use Atria\Cli\AbstractClasses\Command;

final class ReportCommand extends Command
{
    public function __construct(private readonly Mailer $mailer) {}   // resolved by the container

    public static function name(): string { return 'report:send'; }
    public static function description(): string { return 'Email the daily report'; }

    public static function definition(): Definition
    {
        return new Definition(
            [new Argument('date', 'Report day', default: 'today')],
            [new Option('dry-run', 'Only print the report')],
        );
    }

    public function handle(Input $input, Output $output): int
    {
        if ($input->hasOption('dry-run') || $this->prompt->confirm('Send it?', true)) {
            $output->success('Report sent.');
        }

        return self::SUCCESS;
    }
}
```

Nome, descrição e definição são estáticos, então `list` e `--help` nunca criam o
comando nem as suas dependências (nenhuma conexão com o banco só para imprimir a ajuda). `Output`
escreve linhas com estilo (`info`, `success`, `warning`, e `error` no stderr) e tabelas; `Prompt` faz
perguntas; `Signals` informa o Ctrl+C por `$this->signals->interrupted()`, para que comandos
longos possam parar entre etapas.

A CLI só usa estas extensões do PHP quando estão presentes, e funciona sem elas:

| Extensão | Usada para |
| --- | --- |
| `readline` | Edição de linha e histórico nas perguntas (sem ela, lê o STDIN) |
| `pcntl` | Tratamento do Ctrl+C: o primeiro pede ao comando que pare, o segundo encerra com 130 |
| `mbstring` | Largura de exibição de caracteres acentuados e largos ao alinhar tabelas |
| `openssl` | Verificação completa do certificado em `tls:trust` (sem ela, verifica só a estrutura) |

As cores só são usadas quando o stdout é um terminal (`stream_isatty()`) e `NO_COLOR` não está
definida; as perguntas são puladas (com os valores padrão) quando o STDIN não é um terminal.

Reverter uma migration que cria uma tabela apaga a tabela com as suas linhas, mesmo que ela já
existisse antes: `create()` não faz nada quando a tabela existe, mas a migration é registrada mesmo assim.
As migrations do Auth são a exceção: elas nunca apagam `users`, então uma coluna que a aplicação
adicionou também fica, a menos que a migration da própria aplicação a remova. Confira os lotes em
`migrate:status` e faça um backup antes. Para começar de um banco de dados vazio, use `migrate:fresh`.

As migrations por trás dos comandos: `Migrator::run()` e `rollback()` aceitam um callback de
progresso e uma verificação de parada e retornam as migrations que processaram; `status()` lista todas
as migrations com o seu lote; `fresh()` apaga todas as tabelas com `Schema::dropAllTables()`
(PostgreSQL com `DROP ... CASCADE`, MySQL com `FOREIGN_KEY_CHECKS` desligado, SQLite com as chaves
estrangeiras desligadas) e migra de novo. O próprio `Migrator` não imprime mais nada.

## Migração para a 2.0

Os nomes antigos, separados por espaço (`migrate run`, `migrate rollback 2`,
`app_key generate`), viraram `migrate:run`, `migrate:rollback --steps=2` e
`key:generate`; digitar um nome antigo sugere o novo.
