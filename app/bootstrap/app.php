<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureAdministrator;
use App\Http\Middleware\EnsureHasPermission;
use App\Http\Middleware\InjectTraceContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$isArtisanTest = PHP_SAPI === 'cli' && in_array('test', $_SERVER['argv'] ?? [], true);
if ($isArtisanTest) {
    foreach ([
        'APP_ENV' => 'testing',
        'APP_CONFIG_CACHE' => sys_get_temp_dir().'/intelliconops-phpunit-config.php',
        'APP_MAINTENANCE_DRIVER' => 'file',
        'BCRYPT_ROUNDS' => '4',
        'BROADCAST_CONNECTION' => 'null',
        'CACHE_STORE' => 'array',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'DB_URL' => '',
        'MAIL_MAILER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'SESSION_DRIVER' => 'array',
    ] as $name => $value) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    // Ensure Laravel's runtime directories exist on a fresh checkout where
    // storage/ is not committed (Blade view compilation needs a cache path).
    foreach ([
        'storage/framework/cache',
        'storage/framework/sessions',
        'storage/framework/views',
        'storage/logs',
        'bootstrap/cache',
    ] as $directory) {
        $path = dirname(__DIR__).'/'.$directory;
        if (! is_dir($path)) {
            @mkdir($path, 0777, true);
        }
    }
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->append(InjectTraceContext::class);
        $middleware->append(AddSecurityHeaders::class);
        $middleware->alias([
            'administrator' => EnsureAdministrator::class,
            'active' => EnsureActiveUser::class,
            'permission' => EnsureHasPermission::class,
            'api_token' => AuthenticateApiToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
