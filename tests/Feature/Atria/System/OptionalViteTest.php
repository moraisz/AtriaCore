<?php

declare(strict_types=1);

use Atria\Http\Router;
use Atria\Modules\View\ViewManager;
use Atria\Modules\Vite\Exceptions\ViteNotConfiguredException;
use Atria\Modules\Vite\ViteConfig;
use Atria\Modules\Vite\ViteManager;
use Atria\System\Config;
use Atria\System\Container;

/** Configures a container through the HTTP or the CLI entry point, as App does. */
function configuredContainer(string $configPath, string $entryPoint): Container
{
    $container = new Container();
    $config = new Config($configPath);

    if ($entryPoint === 'cli') {
        $config->configureCli($container);
    } else {
        $config->configureApp($container, new Router($container));
    }

    return $container;
}

beforeEach(function () {
    putenv('AUTH_DRIVER=off');
    putenv('DB_CONNECTION=pgsql');
    putenv('MERCURE_ENABLED=0');

    // The shared fixture config, copied so each test chooses its own vite.php.
    $this->root = sys_get_temp_dir() . '/atria-core_optional_vite_' . bin2hex(random_bytes(4));
    mkdir($this->root . '/config', 0o777, true);
    mkdir($this->root . '/views');
    mkdir($this->root . '/build');

    foreach (glob(dirname(__DIR__, 3) . '/Fixtures/config/*.php') ?: [] as $file) {
        if (basename($file) !== 'vite.php') {
            copy($file, $this->root . '/config/' . basename($file));
        }
    }

    file_put_contents($this->root . '/views/plain.php', '<p>plain</p>');
    file_put_contents($this->root . '/views/vite.php', '<?= $this->viteTags() ?>');
});

afterEach(function () {
    putenv('AUTH_DRIVER');
    putenv('DB_CONNECTION');
    putenv('MERCURE_ENABLED');

    foreach (['config', 'views', 'build'] as $dir) {
        array_map('unlink', glob($this->root . "/{$dir}/*") ?: []);
        rmdir($this->root . '/' . $dir);
    }
    rmdir($this->root);
});

test('an application without config/vite.php boots and renders views', function (string $entryPoint) {
    $container = configuredContainer($this->root . '/config', $entryPoint);
    $view = $container->make(ViewManager::class);

    expect($container->has(ViteConfig::class))->toBeFalse()
        ->and($container->has(ViteManager::class))->toBeFalse()
        ->and($view->render('plain'))->toBe('<p>plain</p>')
        ->and(fn() => $view->render('vite'))->toThrow(ViteNotConfiguredException::class);
})->with(['http', 'cli']);

test('an application with config/vite.php renders Vite tags', function (string $entryPoint) {
    file_put_contents($this->root . '/config/vite.php', <<<'PHP'
        <?php

        return [
            'entry_path' => ['app/main.js'],
            'base_path' => '/build/',
            'build_dir' => __DIR__ . '/../build',
        ];
        PHP);
    file_put_contents($this->root . '/build/hot', 'http://localhost:5173');

    $container = configuredContainer($this->root . '/config', $entryPoint);

    expect($container->has(ViteManager::class))->toBeTrue()
        ->and($container->make(ViewManager::class)->render('vite'))
        ->toContain('http://localhost:5173/build/@vite/client')
        ->toContain('http://localhost:5173/build/app/main.js');
})->with(['http', 'cli']);
